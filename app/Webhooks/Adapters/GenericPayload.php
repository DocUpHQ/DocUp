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
 * DocUp's own push shape, for a git host we have no adapter for.
 *
 * 🛑 **Signed.** §8.19.3 forbids an *unsigned* generic endpoint, not a
 * generic one: "Read the Docs ships one and it is a build-trigger oracle."
 * This parser is reached only after `X-DocUp-Signature` has verified against
 * the integration's secret, exactly as GitHub's is, and §8.5.3 lists
 * "generic webhook" among the eight trigger kinds. If you are reading this
 * looking for the unauthenticated path, there isn't one — see
 * `config/webhooks.php`.
 *
 * The contract, which is §8.1.11 public and versioned with the rest:
 *
 * ```json
 * {
 *   "ref":            "refs/heads/main",      // required, full ref path
 *   "commit":         "<40-hex sha>",         // optional; re-pinned anyway
 *   "deleted":        false,                  // optional
 *   "changed_paths":  ["docs/index.md"],      // optional
 *   "commit_message": "Update the guide"      // optional
 * }
 * ```
 *
 * 🛑 `changed_paths` is honoured when present and the payload is **not**
 * marked truncated, which is the one place this differs from Bitbucket: a
 * sender writing against DocUp's own contract can tell us the truth about
 * what changed, and §8.5.4's case (c) only applies when they say nothing.
 * A sender who cannot enumerate reliably sets `"truncated": true` and gets
 * a full rebuild, which is the safe default stated in the contract rather
 * than inferred from an empty array.
 */
final readonly class GenericPayload implements PayloadParser
{
    /**
     * @param  array<array-key, mixed>  $payload
     * @return list<PushEvent>
     */
    public function parse(array $payload, ?string $event, DeliveryHeaders $headers): array
    {
        if ($event !== null && $event !== 'push') {
            return [];
        }

        $ref = Untrusted::splitRef(Untrusted::string($payload, 'ref'));

        if ($ref === null) {
            return [];
        }

        [$kind, $name] = $ref;

        $commit = Untrusted::string($payload, 'commit') ?? '';
        $paths = Untrusted::strings($payload, 'changed_paths');
        $message = Untrusted::string($payload, 'commit_message');

        /*
         * Truncated when the sender says so, or when they sent no paths at
         * all. The second half is §8.5.4's case (c) and is what makes the
         * minimal three-field payload above safe: it rebuilds everything
         * rather than matching a path rule against nothing.
         */
        $truncated = Untrusted::bool($payload, 'truncated') || $paths === [];

        return [new PushEvent(
            deliveryId: ProviderProfile::for(Provider::Generic)->deliveryId($headers),
            event: 'push',

            /*
             * No repository identifier: the integration is already bound to
             * exactly one repository by its own row, and a generic sender
             * has no provider-stable id for us to cross-check against. The
             * binding is the URL plus the secret, which is strictly more
             * than a payload field would add.
             */
            repositoryIdentifier: null,
            refName: $name,
            refKind: $kind === RefKind::Tag ? RefKind::Tag : RefKind::Branch,
            commitSha: $commit,
            changedPaths: $paths,
            commitMessages: $message === null ? [] : [$message],
            payloadTruncated: $truncated,
            refDeleted: Untrusted::bool($payload, 'deleted') || Untrusted::isNullSha($commit),
        )];
    }

    /**
     * DocUp's own pull-request shape (§8.19.3, §8.20.5).
     *
     * ```json
     * {
     *   "event":       "pull_request",       // or the X-DocUp-Event header
     *   "action":      "opened",             // opened|synchronised|reopened|closed
     *   "number":      41,                   // required, > 0
     *   "head_ref":    "feature/login",      // required for the first three
     *   "head_sha":    "<7-40 hex>",         // required for the first three
     *   "base_ref":    "main",               // optional
     *   "title":       "Add the login page", // optional
     *   "full_name":   "acme/platform",      // 🛑 required, non-empty
     *   "from_fork":   false                 // 🛑 see below
     * }
     * ```
     *
     * 🛑 **`from_fork` defaults to `true` and only a literal JSON `false`
     * opts out.** Not `Untrusted::bool()`, which cannot tell an absent key
     * from a false one — and here the difference is §8.20.2's credentials.
     * A sender that forgets the field, spells it wrongly, or sends the
     * *string* `"false"` gets a credential-free build: visibly degraded,
     * and fixable by reading this contract. The alternative default hands
     * the repository's secrets to whoever can reach a signed endpoint with
     * a typo.
     *
     * 🛑 **`full_name` is required**, and it was documented as optional until
     * a review pointed out that the code disagrees with the comment: this
     * adapter returns a null `repositoryIdentifier` by design, because a
     * generic sender has no id this installation would recognise, so the
     * full name is the *only* thing the caller can resolve the repository
     * against. {@see PullRequestEvent::isActionable()} drops a delivery
     * without one — including a `closed`, which would leave a preview
     * standing. Documented as optional, that was a contract promising to
     * accept a delivery the implementation discards in silence.
     *
     * 🛑 `synchronised` with an `s`, because this is DocUp's own contract and
     * the specification is written in British English; `synchronize` and
     * `synchronized` are both accepted so that a sender copying GitHub's or
     * Gitea's vocabulary is not punished for it.
     *
     * @param  array<array-key, mixed>  $payload
     */
    public function parsePullRequest(array $payload, ?string $event, DeliveryHeaders $headers): ?PullRequestEvent
    {
        if ($event !== null && $event !== 'pull_request') {
            return null;
        }

        if ($event === null && Untrusted::string($payload, 'event') !== 'pull_request') {
            return null;
        }

        $action = match (Untrusted::string($payload, 'action')) {
            'opened' => PullRequestAction::Opened,
            'synchronised', 'synchronize', 'synchronized' => PullRequestAction::Synchronised,
            'reopened' => PullRequestAction::Reopened,
            'closed' => PullRequestAction::Closed,
            default => null,
        };

        if ($action === null) {
            return null;
        }

        return new PullRequestEvent(
            deliveryId: ProviderProfile::for(Provider::Generic)->deliveryId($headers),

            /*
             * Null, as for a push: a generic sender has no repository
             * identifier this installation would recognise, so the caller
             * resolves the repository from the integration the signature
             * verified against.
             */
            repositoryIdentifier: null,
            repositoryFullName: Untrusted::string($payload, 'full_name') ?? '',
            number: Untrusted::int($payload, 'number') ?? 0,
            action: $action,
            headRef: Untrusted::string($payload, 'head_ref') ?? '',
            headSha: Untrusted::string($payload, 'head_sha') ?? '',
            fromFork: ($payload['from_fork'] ?? null) !== false,
            baseRef: Untrusted::string($payload, 'base_ref'),
            title: Untrusted::string($payload, 'title'),
        );
    }
}
