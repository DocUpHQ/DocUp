<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Webhooks\Adapters;

use App\Source\Provider;
use App\Webhooks\DeliveryHeaders;
use App\Webhooks\PayloadParser;
use App\Webhooks\ProviderProfile;
use App\Webhooks\PullRequestAction;
use App\Webhooks\PullRequestEvent;
use App\Webhooks\PushEvent;
use App\Webhooks\Untrusted;

/**
 * GitHub's `push` event.
 *
 * 🛑 §8.5.4's truncation detection, all three cases, in the order the
 * requirement gives them:
 *
 *   (a) **No truncation flag exists.** GitHub's push payload has none — it
 *       simply stops at 20 commits and 3,000 files without saying so, which
 *       is the exact failure mode §8.5.4 was written against.
 *   (b) **The ceilings**, from configuration (§8.5.4 forbids hard-coding
 *       them). A push at or above either ceiling is treated as "everything
 *       changed".
 *   (c) **Absent arrays.** A payload with no `commits` at all — which GitHub
 *       sends for a branch deletion — yields no changed paths, and
 *       {@see PushEvent::changedPathsAreTrustworthy()} refuses to apply a
 *       path rule to it.
 */
final readonly class GitHubPayload implements PayloadParser
{
    /**
     * @param  array<array-key, mixed>  $payload
     * @return list<PushEvent>
     */
    public function parse(array $payload, ?string $event, DeliveryHeaders $headers): array
    {
        if ($event !== 'push') {
            return [];
        }

        $ref = Untrusted::splitRef(Untrusted::string($payload, 'ref'));

        if ($ref === null) {
            return [];
        }

        [$kind, $name] = $ref;

        $after = Untrusted::string($payload, 'after') ?? '';
        $deleted = Untrusted::bool($payload, 'deleted') || Untrusted::isNullSha($after);

        $commits = Untrusted::objects($payload, 'commits');

        $paths = [];
        $messages = [];

        foreach ($commits as $commit) {
            foreach (['added', 'removed', 'modified'] as $field) {
                foreach (Untrusted::strings($commit, $field) as $path) {
                    $paths[$path] = true;
                }
            }

            $message = Untrusted::string($commit, 'message');

            if ($message !== null) {
                $messages[] = $message;
            }
        }

        $profile = ProviderProfile::for(Provider::GitHub);
        $commitCeiling = $profile->commitCeiling();
        $fileCeiling = $profile->fileCeiling();

        /*
         * 🛑 A forced push changed everything (RM-589, §8.5.4). Its commits
         * are only the new ones, so a force push that removed a page under
         * docs/ and added a commit under src/ listed src/ alone: no path
         * filter matched, nothing was built, and the removed page stayed
         * published.
         */
        $truncated = ($commitCeiling !== null && count($commits) >= $commitCeiling)
            || ($fileCeiling !== null && count($paths) >= $fileCeiling)
            || Untrusted::bool($payload, 'forced');

        return [new PushEvent(
            deliveryId: $profile->deliveryId($headers),
            event: $event,
            repositoryIdentifier: Untrusted::string($payload, 'repository.id'),
            refName: $name,
            refKind: $kind,
            commitSha: $after,
            // As strings: PHP makes the key `404` an int, which no path filter can take (RM-793, B16-13).
            changedPaths: array_map(strval(...), array_keys($paths)),
            commitMessages: $messages,
            payloadTruncated: $truncated,
            refDeleted: $deleted,
        )];
    }

    /**
     * GitHub's `pull_request` event (§8.20.5).
     *
     * 🛑 `synchronize`, with no `d`. GitHub spells it the American way and
     * Gitea spells it `synchronized`; this adapter accepts only GitHub's
     * spelling because a payload claiming to be GitHub's with Gitea's
     * vocabulary is not a payload worth guessing about.
     *
     * 🛑 The actions deliberately **not** here are the majority: `edited`,
     * `labeled`, `assigned`, `review_requested`, `ready_for_review`,
     * `converted_to_draft` and the rest say nothing about the head commit.
     * Treating any of them as a synchronise would rebuild the preview on
     * every label change and spend §8.20.3's fan-out cap on nothing.
     *
     * @param  array<array-key, mixed>  $payload
     */
    public function parsePullRequest(array $payload, ?string $event, DeliveryHeaders $headers): ?PullRequestEvent
    {
        if ($event !== 'pull_request') {
            return null;
        }

        $action = match (Untrusted::string($payload, 'action')) {
            'opened' => PullRequestAction::Opened,
            'synchronize' => PullRequestAction::Synchronised,
            'reopened' => PullRequestAction::Reopened,
            'closed' => PullRequestAction::Closed,
            default => null,
        };

        if ($action === null) {
            return null;
        }

        $profile = ProviderProfile::for(Provider::GitHub);

        $baseRepositoryId = Untrusted::string($payload, 'repository.id');
        $headRepositoryId = Untrusted::string($payload, 'pull_request.head.repo.id');

        /*
         * 🛑 Two signals, and the stricter wins (§8.20.2).
         *
         * `head.repo.fork` is true for a pull request from any fork, which
         * includes a fork *inside* the same organisation that this
         * installation may well track and trust. The id comparison is the
         * one that answers the actual question — "is the head somewhere
         * other than the repository whose credentials we hold?" — and it is
         * the one that still works when `fork` is absent, which it is when
         * the head repository has been deleted between the push and the
         * delivery. Either saying "outside" is enough.
         */
        $fromFork = Untrusted::bool($payload, 'pull_request.head.repo.fork')
            || $headRepositoryId === null
            || $baseRepositoryId === null
            || $headRepositoryId !== $baseRepositoryId;

        return new PullRequestEvent(
            deliveryId: $profile->deliveryId($headers),
            repositoryIdentifier: $baseRepositoryId,
            repositoryFullName: Untrusted::string($payload, 'repository.full_name') ?? '',
            number: Untrusted::int($payload, 'number') ?? 0,
            action: $action,
            headRef: Untrusted::string($payload, 'pull_request.head.ref') ?? '',
            headSha: Untrusted::string($payload, 'pull_request.head.sha') ?? '',
            fromFork: $fromFork,
            baseRef: Untrusted::string($payload, 'pull_request.base.ref'),
            title: Untrusted::string($payload, 'pull_request.title'),
        );
    }
}
