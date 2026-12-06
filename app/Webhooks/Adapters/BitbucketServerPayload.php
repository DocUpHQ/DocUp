<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Webhooks\Adapters;

use App\Source\Provider;
use App\Versions\RefKind;
use App\Webhooks\DeliveryHeaders;
use App\Webhooks\PayloadParser;
use App\Webhooks\ProviderProfile;
use App\Webhooks\PullRequestAction;
use App\Webhooks\PullRequestEvent;
use App\Webhooks\PushEvent;
use App\Webhooks\Untrusted;

/**
 * Bitbucket Data Center / Server's `repo:refs_changed`.
 *
 * A different payload from Cloud's under a different event key, which is
 * ADR 0009's whole point: one `bitbucket` provider would have needed a
 * parser that branched on the shape of the body it received, and a parser
 * that guesses which product sent it is a parser that can be made to guess
 * wrong.
 *
 * 🛑 Like Cloud, it carries **no changed-file arrays** — §8.5.4's case (c) —
 * so every push is "everything changed" and no path rule applies.
 */
final readonly class BitbucketServerPayload implements PayloadParser
{
    /**
     * @param  array<array-key, mixed>  $payload
     * @return list<PushEvent>
     */
    public function parse(array $payload, ?string $event, DeliveryHeaders $headers): array
    {
        /*
         * The header is authoritative, but Server also puts `eventKey` in
         * the body and some reverse proxies drop the header. Accepting
         * either is safe: the body was signed, so a body claiming to be a
         * push IS one as far as authenticity goes.
         */
        $key = $event ?? Untrusted::string($payload, 'eventKey');

        if ($key !== 'repo:refs_changed') {
            return [];
        }

        $profile = ProviderProfile::for(Provider::BitbucketServer);
        $deliveryId = $profile->deliveryId($headers);
        $identifier = Untrusted::string($payload, 'repository.id');

        $events = [];

        foreach (Untrusted::objects($payload, 'changes') as $index => $change) {
            $ref = Untrusted::splitRef(Untrusted::string($change, 'ref.id'));

            if ($ref === null) {
                continue;
            }

            [$kind, $name] = $ref;

            /*
             * Server states the ref type separately from the ref path, and
             * they must agree. A `BRANCH` typed change whose id is under
             * `refs/tags/` is a payload nobody should act on — see the same
             * refusal in {@see GitLabPayload}.
             */
            $declared = Untrusted::string($change, 'ref.type');

            if ($declared === 'BRANCH' && $kind !== RefKind::Branch) {
                continue;
            }

            if ($declared === 'TAG' && $kind !== RefKind::Tag) {
                continue;
            }

            $toHash = Untrusted::string($change, 'toHash') ?? '';

            $events[] = new PushEvent(
                // Suffixed per change for the reason {@see BitbucketCloudPayload}
                // gives: one delivery, several refs, and §8.5.4's first layer
                // is a uniqueness constraint on the delivery id.
                deliveryId: $deliveryId === null ? null : $deliveryId.'#'.$index,
                event: $key,
                repositoryIdentifier: $identifier,
                refName: $name,
                refKind: $kind,
                commitSha: $toHash,
                changedPaths: [],
                commitMessages: [],
                payloadTruncated: true,
                refDeleted: Untrusted::string($change, 'type') === 'DELETE' || Untrusted::isNullSha($toHash),
            );
        }

        return $events;
    }

    /**
     * Bitbucket Server's and Data Center's `pr:*` events (§8.20.5).
     *
     * 🛑 **`pr:from_ref_updated`, not `pr:modified`**, is the synchronise.
     * Verified against the Data Center event-payload documentation
     * (2026-12-04): `pr:modified` fires for a changed title, description or
     * **target** branch and carries `previousTitle` / `previousDescription` /
     * `previousTarget`; the source branch moving has its own event key,
     * `pr:from_ref_updated`, with `previousFromHash`. Mapping `pr:modified`
     * to Synchronised would rebuild on every retitle, and — far worse —
     * mapping only `pr:modified` would never rebuild on a push, because
     * Bitbucket Server never sends `pr:modified` for one.
     *
     * 🛑 **There is no top-level `repository` on a `pr:*` payload.** Unlike
     * every other provider here, the repository arrives nested twice, under
     * `pullRequest.fromRef.repository` and `pullRequest.toRef.repository`.
     * Reading the first by habit would key previews on the contributor's
     * fork; `toRef` is the destination and the one {@see self::parse()}'s
     * `repository.id` agrees with.
     *
     * @param  array<array-key, mixed>  $payload
     */
    public function parsePullRequest(array $payload, ?string $event, DeliveryHeaders $headers): ?PullRequestEvent
    {
        /* The same fallback as {@see self::parse()}: the body carries the key too. */
        $key = $event ?? Untrusted::string($payload, 'eventKey');

        $action = match ($key) {
            'pr:opened' => PullRequestAction::Opened,
            'pr:from_ref_updated' => PullRequestAction::Synchronised,
            'pr:merged', 'pr:declined', 'pr:deleted' => PullRequestAction::Closed,
            default => null,
        };

        if ($action === null) {
            return null;
        }

        $baseRepositoryId = Untrusted::string($payload, 'pullRequest.toRef.repository.id')
            ?? Untrusted::string($payload, 'repository.id');

        $headRepositoryId = Untrusted::string($payload, 'pullRequest.fromRef.repository.id');

        /*
         * 🛑 §8.20.2. Bitbucket Server does have `forkable` on a repository,
         * which says whether forks are *permitted* and nothing about where
         * this pull request came from — reading it would be a plausible and
         * complete inversion of the question. The two repository ids are the
         * signal.
         */
        $fromFork = $headRepositoryId === null
            || $baseRepositoryId === null
            || $headRepositoryId !== $baseRepositoryId;

        /*
         * 🛑 Assembled from `project.key` and `slug`, because Bitbucket
         * Server has no `full_name`. This is only ever shown to a human or
         * handed back to the provider's own API — never matched against
         * anything — which is why {@see \App\Previews\PreviewRequest}
         * travels with a resolved repository id instead.
         */
        $projectKey = Untrusted::string($payload, 'pullRequest.toRef.repository.project.key');
        $slug = Untrusted::string($payload, 'pullRequest.toRef.repository.slug');

        $fullName = ($projectKey === null || $slug === null) ? '' : $projectKey.'/'.$slug;

        return new PullRequestEvent(
            deliveryId: ProviderProfile::for(Provider::BitbucketServer)->deliveryId($headers),
            repositoryIdentifier: $baseRepositoryId,
            repositoryFullName: $fullName,
            number: Untrusted::int($payload, 'pullRequest.id') ?? 0,
            action: $action,
            /* `displayId` is the short name; `id` is the full `refs/heads/...`. */
            headRef: Untrusted::string($payload, 'pullRequest.fromRef.displayId') ?? '',
            headSha: Untrusted::string($payload, 'pullRequest.fromRef.latestCommit') ?? '',
            fromFork: $fromFork,
            baseRef: Untrusted::string($payload, 'pullRequest.toRef.displayId'),
            title: Untrusted::string($payload, 'pullRequest.title'),
        );
    }
}
