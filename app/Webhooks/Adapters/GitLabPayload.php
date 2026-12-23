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
 * GitLab's `push` and `tag_push` events.
 *
 * 🛑 GitLab is the one provider that supplies §8.5.4's **case (a)**, a
 * genuine truncation signal: `total_commits_count` carries the real number
 * while `commits` is capped at twenty. Comparing the two is exact where a
 * ceiling comparison is only a heuristic, so it is checked first and the
 * configured ceiling is the fallback — which is the order §8.5.4 states.
 */
final readonly class GitLabPayload implements PayloadParser
{
    /**
     * @param  array<array-key, mixed>  $payload
     * @return list<PushEvent>
     */
    public function parse(array $payload, ?string $event, DeliveryHeaders $headers): array
    {
        $kind = Untrusted::string($payload, 'object_kind');

        if ($kind !== 'push' && $kind !== 'tag_push') {
            return [];
        }

        $ref = Untrusted::splitRef(Untrusted::string($payload, 'ref'));

        if ($ref === null) {
            return [];
        }

        [$refKind, $name] = $ref;

        /*
         * 🛑 A `tag_push` whose ref parses as a branch, or the reverse, is
         * refused rather than reconciled. The two fields disagreeing means
         * either a provider bug or a forged body that passed verification
         * because somebody shared a secret, and guessing which the sender
         * meant is how a tag becomes a branch version with a moving target.
         */
        $expected = $kind === 'tag_push' ? RefKind::Tag : RefKind::Branch;

        if ($refKind !== $expected) {
            return [];
        }

        /*
         * `checkout_sha` is null for a deletion and is the authoritative
         * value otherwise; `after` is the raw ref target. Preferring
         * `checkout_sha` matters for an annotated tag, where `after` is the
         * tag object's own SHA and `checkout_sha` is the commit it points
         * at — and §8.5.1 pins a commit, not a tag object.
         */
        $after = Untrusted::string($payload, 'after') ?? '';
        $checkout = Untrusted::string($payload, 'checkout_sha');
        $deleted = $checkout === null || Untrusted::isNullSha($after);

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

        $profile = ProviderProfile::for(Provider::GitLab);

        // §8.5.4 case (a), the one provider that gives us one.
        $total = Untrusted::int($payload, 'total_commits_count');
        $truncated = $total !== null && $total > count($commits);

        if (! $truncated) {
            $ceiling = $profile->commitCeiling();
            $truncated = $ceiling !== null && count($commits) >= $ceiling;
        }

        /*
         * 🛑 §10.2's identifier is the project id, and GitLab sends it in
         * two places that do not always both appear: `project_id` at the top
         * level of a push, and `project.id` in the nested object. Reading
         * only one is how a payload from a slightly different GitLab version
         * resolves to no repository and silently does nothing.
         */
        $identifier = Untrusted::string($payload, 'project_id')
            ?? Untrusted::string($payload, 'project.id');

        return [new PushEvent(
            deliveryId: $profile->deliveryId($headers),
            event: $kind,
            repositoryIdentifier: $identifier,
            refName: $name,
            refKind: $refKind,
            commitSha: $checkout ?? $after,
            // As strings: PHP makes the key `404` an int, which no path filter can take (RM-793, B16-13).
            changedPaths: array_map(strval(...), array_keys($paths)),
            commitMessages: $messages,
            payloadTruncated: $truncated,
            refDeleted: $deleted,
        )];
    }

    /**
     * GitLab's `merge_request` hook (§8.20.5).
     *
     * 🛑 **`update` is not a synchronise, and this is the divergence that
     * costs the most to get wrong.** GitLab's documented action list is
     * `open`, `close`, `reopen`, `update`, `approval`, `approved`,
     * `unapproval`, `unapproved`, `merge` — and `update` covers *every*
     * change to a merge request: a label, a title, a reviewer, a draft
     * toggle, setting auto-merge. A push to the source branch is also an
     * `update`, and the only thing distinguishing it is
     * `object_attributes.oldrev`, which GitLab sends "only ... for the
     * update action when there are actual code changes" (verified against
     * the current webhook-events documentation, 2026-12-04).
     *
     * So an adapter that mapped `update` to Synchronised would rebuild a
     * preview every time somebody typed in the description — spending
     * §8.20.3's per-pull-request cap on cosmetic edits — while one that
     * ignored `update` entirely would never rebuild on a push at all.
     * `oldrev` is the discriminator, and it is read nowhere else.
     *
     * 🛑 `iid`, not `id`. `object_attributes.id` is GitLab's global merge
     * request id; `iid` is the per-project number a reader sees as `!41` and
     * the one §8.20.1's `pr-<number>` slug must use. Using `id` would give
     * every project in the installation a different, enormous and unstable
     * preview slug.
     *
     * @param  array<array-key, mixed>  $payload
     */
    public function parsePullRequest(array $payload, ?string $event, DeliveryHeaders $headers): ?PullRequestEvent
    {
        if (Untrusted::string($payload, 'object_kind') !== 'merge_request') {
            return null;
        }

        $raw = Untrusted::string($payload, 'object_attributes.action');
        $movedCode = Untrusted::string($payload, 'object_attributes.oldrev') !== null;

        $action = match ($raw) {
            'open' => PullRequestAction::Opened,
            'reopen' => PullRequestAction::Reopened,
            'close', 'merge' => PullRequestAction::Closed,
            'update' => $movedCode ? PullRequestAction::Synchronised : null,
            default => null,
        };

        if ($action === null) {
            return null;
        }

        /*
         * 🛑 The **target** project, which is also what
         * {@see self::parse()} reads for a push, so one GitLab project
         * yields one identifier whichever hook fires. `source_project_id`
         * belongs to the contributor on a fork merge request.
         */
        $targetProjectId = Untrusted::string($payload, 'object_attributes.target_project_id')
            ?? Untrusted::string($payload, 'project_id')
            ?? Untrusted::string($payload, 'project.id');

        $sourceProjectId = Untrusted::string($payload, 'object_attributes.source_project_id');

        /*
         * 🛑 §8.20.2 by project-id comparison, because GitLab's
         * merge-request hook has no fork flag of any kind — not on
         * `object_attributes`, not on `project`, not on the deprecated
         * `repository`. The two project ids are the whole signal, so a
         * payload missing either is treated as a fork.
         */
        $fromFork = $sourceProjectId === null
            || $targetProjectId === null
            || $sourceProjectId !== $targetProjectId;

        return new PullRequestEvent(
            deliveryId: ProviderProfile::for(Provider::GitLab)->deliveryId($headers),
            repositoryIdentifier: $targetProjectId,
            repositoryFullName: Untrusted::string($payload, 'project.path_with_namespace') ?? '',
            number: Untrusted::int($payload, 'object_attributes.iid') ?? 0,
            action: $action,
            headRef: Untrusted::string($payload, 'object_attributes.source_branch') ?? '',
            headSha: Untrusted::string($payload, 'object_attributes.last_commit.id') ?? '',
            fromFork: $fromFork,
            baseRef: Untrusted::string($payload, 'object_attributes.target_branch'),
            title: Untrusted::string($payload, 'object_attributes.title'),
        );
    }
}
