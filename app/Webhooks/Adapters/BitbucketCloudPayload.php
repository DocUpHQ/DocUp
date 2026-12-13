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
 * Bitbucket Cloud's `repo:push`.
 *
 * 🛑 **Every Bitbucket push is "everything changed"**, and no configuration
 * can make it otherwise. §8.5.4's case (c) is "absence of the changed-file
 * arrays altogether", and Bitbucket's push payload has none: `push.changes[]`
 * carries commits with hashes and messages, and the file lists are only
 * available by a second API call per commit. A skip rule that filtered on
 * paths against a Bitbucket push would be filtering against an empty list,
 * which matches nothing and would skip every build.
 *
 * It also sends a per-change `truncated` flag — §8.5.4's case (a) — which is
 * read and honoured even though case (c) has already decided the outcome,
 * because a payload that says it was truncated should be recorded as
 * truncated whatever else is true of it.
 *
 * 🛑 One push may carry SEVERAL changes: Bitbucket batches `git push --all`
 * into a single delivery with one entry per ref, which is why
 * {@see PayloadParser::parse()} returns a list rather than one event.
 */
final readonly class BitbucketCloudPayload implements PayloadParser
{
    /**
     * @param  array<array-key, mixed>  $payload
     * @return list<PushEvent>
     */
    public function parse(array $payload, ?string $event, DeliveryHeaders $headers): array
    {
        if ($event !== 'repo:push') {
            return [];
        }

        $profile = ProviderProfile::for(Provider::BitbucketCloud);
        $deliveryId = $profile->deliveryId($headers);
        $identifier = Untrusted::string($payload, 'repository.uuid');

        $events = [];

        foreach (Untrusted::objects($payload, 'push.changes') as $index => $change) {
            $target = is_array($change['new'] ?? null) ? $change['new'] : null;
            $closed = Untrusted::bool($change, 'closed');

            // A closed change has no `new`; the ref it names is in `old`.
            $source = $target ?? (is_array($change['old'] ?? null) ? $change['old'] : null);

            if ($source === null) {
                continue;
            }

            $name = Untrusted::string($source, 'name');
            $type = Untrusted::string($source, 'type');

            if ($name === null || ($type !== 'branch' && $type !== 'tag')) {
                continue;
            }

            $messages = [];

            foreach (Untrusted::objects($change, 'commits') as $commit) {
                $message = Untrusted::string($commit, 'message');

                if ($message !== null) {
                    $messages[] = $message;
                }
            }

            $events[] = new PushEvent(
                /*
                 * 🛑 The delivery id is suffixed per change, because
                 * §8.5.4's first layer is `UNIQUE (integration_id,
                 * delivery_id)` and a `git push --all` of four branches is
                 * four build requests from one delivery. Without the suffix
                 * three of them would collide with the first and be silently
                 * returned as redeliveries.
                 *
                 * The REPLAY ledger still keys on the bare delivery id, so
                 * the weaker guarantee §8.19.3 permits here is unaffected:
                 * one delivery, one ledger row, four requests.
                 */
                deliveryId: $deliveryId === null ? null : $deliveryId.'#'.$index,
                event: $event,
                repositoryIdentifier: $identifier,
                refName: $name,
                refKind: $type === 'tag' ? RefKind::Tag : RefKind::Branch,
                commitSha: Untrusted::string($source, 'target.hash') ?? '',
                changedPaths: [],
                commitMessages: $messages,
                payloadTruncated: true,
                refDeleted: $closed || $target === null,
            );
        }

        return $events;
    }

    /**
     * Bitbucket Cloud's `pullrequest:*` events (§8.20.5).
     *
     * 🛑 **`pullrequest:updated` carries an abbreviated head commit**, and it
     * is the one provider that does. Measured 2026-12-04 against Atlassian's
     * own event-payload page: every `hash` in its `repo:push` examples is 40
     * hex characters and every `hash` in its pull-request entity — `source
     * .commit.hash`, `destination.commit.hash`, `merge_commit.hash` — is
     * **12**. The split is consistent, it is on one page, and it means this
     * adapter cannot return a full object id however much the caller would
     * like one. {@see PullRequestEvent::isActionable()} accepts 7-40 hex
     * because of this payload, and the preview mount pins by commit prefix, which twelve characters satisfy.
     *
     * 🛑 `pullrequest:updated` is also Bitbucket's `update`-shaped event: it
     * fires for a retarget or a title change as well as a push, and unlike
     * GitLab there is no `oldrev` to tell them apart. It is mapped to
     * Synchronised regardless, which is the conservative direction — a
     * redundant re-point is idempotent (`openOrUpdate` finds the same
     * preview row) where a missed one leaves a stale preview URL on the pull
     * request. §8.20.3's cap bounds the cost.
     *
     * @param  array<array-key, mixed>  $payload
     */
    public function parsePullRequest(array $payload, ?string $event, DeliveryHeaders $headers): ?PullRequestEvent
    {
        $action = match ($event) {
            'pullrequest:created' => PullRequestAction::Opened,
            'pullrequest:updated' => PullRequestAction::Synchronised,
            'pullrequest:fulfilled', 'pullrequest:rejected' => PullRequestAction::Closed,
            default => null,
        };

        if ($action === null) {
            return null;
        }

        /*
         * 🛑 The top-level `repository`, which Bitbucket documents as "the
         * repository with the pull request" — the destination. It is the
         * same object, and the same `uuid`, that {@see self::parse()} reads
         * for a push.
         */
        $baseUuid = Untrusted::string($payload, 'repository.uuid');
        $headUuid = Untrusted::string($payload, 'pullrequest.source.repository.uuid');

        /*
         * 🛑 §8.20.2 by repository UUID, because Bitbucket Cloud's pull
         * request has no fork flag either. The two UUIDs differ exactly when
         * the source is another repository, which is what fork means here.
         */
        $fromFork = $headUuid === null
            || $baseUuid === null
            || $headUuid !== $baseUuid;

        return new PullRequestEvent(
            deliveryId: ProviderProfile::for(Provider::BitbucketCloud)->deliveryId($headers),
            repositoryIdentifier: $baseUuid,
            repositoryFullName: Untrusted::string($payload, 'repository.full_name') ?? '',
            number: Untrusted::int($payload, 'pullrequest.id') ?? 0,
            action: $action,
            headRef: Untrusted::string($payload, 'pullrequest.source.branch.name') ?? '',
            headSha: Untrusted::string($payload, 'pullrequest.source.commit.hash') ?? '',
            fromFork: $fromFork,
            baseRef: Untrusted::string($payload, 'pullrequest.destination.branch.name'),
            title: Untrusted::string($payload, 'pullrequest.title'),
        );
    }
}
