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
 * Gitea's and Forgejo's `push`, `create` and `delete`.
 *
 * One parser for both because Forgejo is a Gitea fork and its hook structs
 * are literally Gitea's: `PushPayload`, `CreatePayload`, `DeletePayload`,
 * field for field. Writing it twice would mean two places to fix when one of
 * them diverges, and nothing to tell a reader that they had not.
 *
 * 🛑 **Tags arrive as `create`, not as `push`.** Gitea sends `push` for
 * branch updates and a separate `create` event carrying `ref` and `ref_type`
 * for a new tag — so a parser that only handled `push` would never create a
 * version for a release tag, which is the single most important thing
 * §8.6.1 asks for. Found by reading the hook structs rather than by
 * assuming the payloads matched GitHub's.
 */
final readonly class GiteaPayload implements PayloadParser
{
    /**
     * @param  array<array-key, mixed>  $payload
     * @return list<PushEvent>
     */
    public function parse(array $payload, ?string $event, DeliveryHeaders $headers): array
    {
        return match ($event) {
            'push' => $this->parsePush($payload, $headers),
            'create' => $this->parseRefLifecycle($payload, $headers, deleted: false),
            'delete' => $this->parseRefLifecycle($payload, $headers, deleted: true),
            default => [],
        };
    }

    /**
     * @param  array<array-key, mixed>  $payload
     * @return list<PushEvent>
     */
    private function parsePush(array $payload, DeliveryHeaders $headers): array
    {
        $ref = Untrusted::splitRef(Untrusted::string($payload, 'ref'));

        if ($ref === null) {
            return [];
        }

        [$kind, $name] = $ref;

        $after = Untrusted::string($payload, 'after') ?? '';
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

        $profile = $this->profile($headers);

        /*
         * §8.5.4 case (a) where the instance sends `total_commits`, case (b)
         * otherwise. Gitea's cap is its own `webhook.PAGING_NUM`, which an
         * operator may raise — which is precisely why §8.5.4 insists the
         * ceiling be configuration here too.
         */
        $total = Untrusted::int($payload, 'total_commits');
        $truncated = $total !== null && $total > count($commits);

        if (! $truncated) {
            $ceiling = $profile->commitCeiling();
            $truncated = $ceiling !== null && count($commits) >= $ceiling;
        }

        return [new PushEvent(
            deliveryId: $profile->deliveryId($headers),
            event: 'push',
            repositoryIdentifier: Untrusted::string($payload, 'repository.id'),
            refName: $name,
            refKind: $kind,
            commitSha: $after,
            // As strings: PHP makes the key `404` an int, which no path filter can take (RM-793, B16-13).
            changedPaths: array_map(strval(...), array_keys($paths)),
            commitMessages: $messages,
            payloadTruncated: $truncated,
            refDeleted: Untrusted::isNullSha($after),
        )];
    }

    /**
     * Gitea's `create` and `delete`, which is how tags arrive.
     *
     * 🛑 `ref` here is the SHORT name (`v2.0.0`), not a full ref path, and
     * `ref_type` says which namespace it is in. Running it through
     * {@see Untrusted::splitRef()} would reject every one of them.
     *
     * @param  array<array-key, mixed>  $payload
     * @return list<PushEvent>
     */
    private function parseRefLifecycle(array $payload, DeliveryHeaders $headers, bool $deleted): array
    {
        $name = Untrusted::string($payload, 'ref');
        $type = Untrusted::string($payload, 'ref_type');

        if ($name === null || $name === '' || ($type !== 'branch' && $type !== 'tag')) {
            return [];
        }

        $profile = $this->profile($headers);

        return [new PushEvent(
            deliveryId: $profile->deliveryId($headers),
            event: $deleted ? 'delete' : 'create',
            repositoryIdentifier: Untrusted::string($payload, 'repository.id'),
            refName: $name,
            refKind: $type === 'tag' ? RefKind::Tag : RefKind::Branch,

            /*
             * `create` carries `sha` on newer Gitea and nothing on older; a
             * missing SHA is fine because §8.5.1 re-pins every ref with
             * `ls-remote` before a build anyway. What matters is that a
             * version gets created for the tag.
             */
            commitSha: Untrusted::string($payload, 'sha') ?? '',
            changedPaths: [],
            commitMessages: [],
            payloadTruncated: true,
            refDeleted: $deleted,
        )];
    }

    /**
     * Which of the two providers sent this, by the headers it used.
     *
     * The payloads are identical so the body cannot say; the header spelling
     * can, and it decides which delivery-id header is read.
     */
    private function profile(DeliveryHeaders $headers): ProviderProfile
    {
        return ProviderProfile::for(
            $headers->has('X-Forgejo-Event') || $headers->has('X-Forgejo-Signature')
                ? Provider::Forgejo
                : Provider::Gitea
        );
    }

    /**
     * Gitea's and Forgejo's `pull_request` event (§8.20.5).
     *
     * 🛑 **Both spellings of the synchronise action are accepted**, and that
     * is a decision rather than laziness. Gitea's `HookIssueSynchronized`
     * serialises as `synchronized`, with the `d`, where GitHub's is
     * `synchronize`; Forgejo inherited Gitea's. The cost of accepting the
     * other spelling is nil — no provider sends both — and the cost of
     * picking wrong is that every push to an open pull request is silently
     * ignored while opening and closing still work, which looks like a
     * caching problem rather than a parsing one.
     *
     * 🛑 The dozen issue-ish actions Gitea shares between issues and pull
     * requests — `label_updated`, `assigned`, `milestoned`, `reviewed` and
     * the rest — are not here, for the same reason as GitHub's.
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
            'synchronized', 'synchronize' => PullRequestAction::Synchronised,
            'reopened' => PullRequestAction::Reopened,
            'closed' => PullRequestAction::Closed,

            /*
             * 🛑 Gitea alone can delete a pull request, and it reports it on
             * this event rather than a separate one. `PullRequestPayload`
             * types its `action` as `HookIssueAction`, whose cases include
             * `HookIssueDeleted = "deleted"`, and `notifyIssueDelete` sends
             * `HookEventPullRequest` with that action when the issue is a
             * pull request (verified against go-gitea v1.25.0,
             * `modules/structs/hook.go` and `services/webhook/notifier.go`,
             * 2026-12-06).
             *
             * Terminal, so it closes the preview. Left unmapped it returned
             * null, and a deleted pull request would never close its own
             * preview nor start §8.20.4's seven-day retention — the preview
             * would stand until the project was deleted, because no further
             * event can ever arrive for a pull request that no longer
             * exists.
             */
            'deleted' => PullRequestAction::Closed,

            default => null,
        };

        if ($action === null) {
            return null;
        }

        $baseRepositoryId = Untrusted::string($payload, 'repository.id');
        $headRepositoryId = Untrusted::string($payload, 'pull_request.head.repo.id');

        /*
         * 🛑 §8.20.2, by id comparison only.
         *
         * Gitea's `PRBranchInfo` carries the head repository but no `fork`
         * flag, so unlike GitHub there is one signal rather than two. A
         * missing head repository therefore means fork, per
         * {@see PullRequestEvent}'s rule: Gitea omits it when the fork has
         * been deleted, and that is exactly the delivery that must not get
         * credentials.
         */
        $fromFork = $headRepositoryId === null
            || $baseRepositoryId === null
            || $headRepositoryId !== $baseRepositoryId;

        return new PullRequestEvent(
            deliveryId: $this->profile($headers)->deliveryId($headers),
            repositoryIdentifier: $baseRepositoryId,
            repositoryFullName: Untrusted::string($payload, 'repository.full_name') ?? '',
            number: Untrusted::int($payload, 'number')
                ?? Untrusted::int($payload, 'pull_request.number')
                ?? 0,
            action: $action,
            headRef: Untrusted::string($payload, 'pull_request.head.ref') ?? '',
            headSha: Untrusted::string($payload, 'pull_request.head.sha') ?? '',
            fromFork: $fromFork,
            baseRef: Untrusted::string($payload, 'pull_request.base.ref'),
            title: Untrusted::string($payload, 'pull_request.title'),
        );
    }
}
