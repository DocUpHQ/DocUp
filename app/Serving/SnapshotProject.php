<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Serving;

use App\Readers\Grants\Grant;

/**
 * One project, as the routing snapshot carries it.
 *
 * Holds its versions, because §7.3's version step has to resolve without a
 * query: §8.9.1 requires the resolver to take "a pre-loaded routing snapshot,
 * with no database queries". A project with a thousand versions makes a large
 * snapshot, which is a real cost and the right one to pay — the alternative is
 * a query on the hottest path in the product, and §9.2's budgets do not have
 * room for one.
 */
final class SnapshotProject
{
    /**
     * @param  string  $id  raw 16 bytes
     * @param  list<SnapshotVersion>  $versions
     * @param  int  $routingEpoch  §8.9.10; part of the resolution cache key
     * @param  array<string, string>  $formerSlugs  §8.6.6's 301 table, keyed
     *                                              `<language>:<old slug>` =>
     *                                              the version's id
     * @param  string|null  $organisationId  raw 16 bytes, for the decision log
     * @param  int  $authzEpoch  §10.8; the policy cache's key, so a policy edit
     *                           takes effect on the next request with no purge
     * @param  int  $policyGeneration  §8.12.21; compared against the search
     *                                 generation, which fails closed
     * @param  int  $identityEpoch  §10.8; bumped by a session revoke or a
     *                              reader deprovision. 🛑 Carried beside
     *                              `authzEpoch` because §8.12.11's grant
     *                              claim is the **sum** of the epochs
     *                              ({@see Grant::combinedEpoch()}),
     *                              and a grant verified against one of them
     *                              would survive a revoke
     * @param  int  $permissionEpoch  §10.8; bumped by a dashboard role change
     *                                that reaches this project (RM-79).
     *                                🛑 The third term of the same sum,
     *                                for the same reason: the grant carries the
     *                                reader's `members` level, and a role
     *                                revoked mid-session must refuse it on the
     *                                next request
     * @param  int  $denyStatus  §8.12.23's per-project 404 or 403. 🛑 The
     *                           anonymous-never half of that requirement is not
     *                           here and cannot be: it depends on the request,
     *                           and it lives in `EffectiveAccess`
     * @param  string  $frameAncestors  🛑 §8.14.16's per-project token, already
     *                                  **resolved** through §8.14.1's cascade
     *                                  and stored on the project — see
     *                                  App\Branding\ResolvedFrameAncestors
     *                                  for why it is a column rather than a
     *                                  resolution on this path. Carried here
     *                                  because §8.14.15's documentation CSP
     *                                  goes on every document response and
     *                                  §8.9.1 forbids a query to build one
     * @param  bool  $analyticsEnabled  §8.17.1's per-project switch, **off by
     *                                  default**. 🛑 Carried here for the same
     *                                  reason `frameAncestors` is: the beacon
     *                                  and the 404 path both have to decide
     *                                  whether to record without a query, and
     *                                  §9.3.5 names 404 bursts as an abuse
     *                                  class — a `Project` load per refused 404
     *                                  would be a query an unauthenticated
     *                                  flood controls.
     *
     *                                  It is safe to carry here precisely
     *                                  because the snapshot is loaded per
     *                                  request (§8.9.10 as amended in Phase
     *                                  43, RM-116 B-25) and is never
     *                                  epoch-keyed ({@see RoutingSnapshotLoader::cacheKey()}),
     *                                  so toggling analytics needs no new
     *                                  §10.8 epoch and no purge — which is the
     *                                  trap an eleventh uncoordinated counter
     *                                  would have been
     * @param  bool  $brokenLinkReportsEnabled  §8.17.7's separate switch, also
     *                                          off by default. Separate because
     *                                          `broken_links` holds no
     *                                          identifier at all
     * @param  bool  $tdmReservation  §8.24.17: the project refuses AI
     *                                training, so its responses carry
     *                                `tdm-reservation: 1` (W3C TDMRep).
     *                                Carried for `frameAncestors`' reason: it
     *                                goes on every document response, and
     *                                §8.9.1 forbids a query to build one
     */
    public function __construct(
        public readonly string $id,
        public readonly string $slug,
        public readonly ?string $urlPrefix,
        public readonly string $versioningScheme,
        public readonly int $routingEpoch,
        public readonly string $visibility,
        public readonly string $chromeMode,
        public readonly ?string $defaultVersionId,
        public readonly array $versions = [],
        public readonly array $formerSlugs = [],
        public readonly ?string $organisationId = null,
        public readonly int $authzEpoch = 0,
        public readonly int $policyGeneration = 0,
        public readonly int $identityEpoch = 0,
        public readonly int $permissionEpoch = 0,
        public readonly int $denyStatus = 404,
        public readonly string $frameAncestors = "'self'",
        public readonly bool $analyticsEnabled = false,
        public readonly bool $brokenLinkReportsEnabled = false,
        public readonly bool $tdmReservation = false,
    ) {}

    /**
     * 🛑 §8.12.11's "combined policy and identity epoch", for this project as
     * the snapshot saw it — with `permission_epoch` as its third term (RM-79).
     *
     * Here rather than at each call site, because a grant minted against one
     * epoch and verified against the other is a revoke that does not take
     * effect — and the two call sites that need it (the minter and the
     * verifier) are in different namespaces. And through
     * {@see Grant::combinedEpoch()} rather than its own addition, so the sum is
     * written once: the first version added two terms here and two there, and
     * a third term added to one of them would have been a grant verified
     * against a different number from the one it was minted with.
     */
    public function combinedEpoch(): int
    {
        return Grant::combinedEpoch($this->authzEpoch, $this->identityEpoch, $this->permissionEpoch);
    }

    /**
     * §8.6.6: "a renamed slug MUST leave a working 301 behind it."
     *
     * 🛑 In the SNAPSHOT rather than queried per request. §8.9.1 requires
     * the resolver to run "with no database queries", and a rename is rare
     * while a 404 is not — looking the history up only on a miss would put
     * a query behind every probe for a path that does not exist, which is
     * precisely what §8.11.8's rate limiter exists because attackers send
     * in volume.
     *
     * Returns the version the old slug now names, or null.
     */
    public function versionByFormerSlug(string $language, string $slug): ?SnapshotVersion
    {
        $id = $this->formerSlugs[$language.':'.$slug] ?? null;

        if ($id === null) {
            return null;
        }

        foreach ($this->versions as $version) {
            if ($version->id === $id) {
                /*
                 * 🛑 Only if it would actually serve. A 301 to a URL that
                 * 404s is worse than the 404: a crawler follows it, caches
                 * the redirect, and returns to the same dead end tomorrow.
                 */
                return $version->isServable() ? $version : null;
            }
        }

        return null;
    }

    /** The version with this language and slug, whether servable or not. */
    public function version(string $language, string $slug): ?SnapshotVersion
    {
        foreach ($this->versions as $version) {
            if ($version->language === $language && $version->slug === $slug) {
                return $version;
            }
        }

        return null;
    }

    /**
     * 🛑 §8.6.12's translation group: the same documentation, other languages.
     *
     * > "Language MUST be a property of a project version with a
     * > `translation_group_id`, **not** a sibling project."
     *
     * 🛑 **The group, never the slug.** `/en/v2/` and `/ja/v2/` are two rows
     * sharing a slug by design (§10.4), and matching on the slug would be
     * close enough right up to the moment a translator slugs the Japanese
     * version `v2-ja` — which is what a translator does when the slug is
     * user-visible. It would also be wrong in the other direction: two
     * versions of one project can share a slug across languages without
     * being translations of each other.
     *
     * Includes the version itself, because hreflang annotations are
     * self-referential (§8.11.6) and a language switcher showing every
     * language but the current one has to filter anyway. Unservable siblings
     * are excluded: an alternate pointing at a version with nothing published
     * is an annotated 404.
     *
     * @return list<SnapshotVersion>
     */
    public function translationsOf(SnapshotVersion $version): array
    {
        if ($version->translationGroupId === null) {
            return $version->isServable() ? [$version] : [];
        }

        $group = [];

        foreach ($this->versions as $candidate) {
            if ($candidate->translationGroupId === $version->translationGroupId && $candidate->isServable()) {
                $group[] = $candidate;
            }
        }

        usort($group, static fn (SnapshotVersion $a, SnapshotVersion $b): int => strcmp($a->language, $b->language));

        return $group;
    }

    /**
     * Whether this project has any version in a language.
     *
     * Used to tell `language.not_found` from `version.not_found`, which matters
     * for §8.11.5's 404 chain: "a missing page in a non-default language MUST
     * return 404 plus a notification banner" (§8.6.13), and a banner cannot say
     * which of the two went wrong unless the resolver distinguishes them.
     */
    public function hasLanguage(string $language): bool
    {
        foreach ($this->versions as $version) {
            if ($version->language === $language) {
                return true;
            }
        }

        return false;
    }

    /**
     * The version §8.9.7's empty-path redirect goes to.
     *
     * 🛑 From the stored pointer, never derived. §8.6.14: the default version
     * "MUST be held as an explicit stored pointer on the project, not as a
     * derived value". A fallback to "the first servable version" would make the
     * redirect target change silently when a branch was created — and a
     * redirect that moves on its own is how an external link rots.
     *
     * Returns null when the pointer is unset or points at something unservable,
     * which §8.9.7 answers with a 404 rather than a guess.
     */
    public function defaultVersion(): ?SnapshotVersion
    {
        if ($this->defaultVersionId === null) {
            return null;
        }

        foreach ($this->versions as $version) {
            if ($version->id === $this->defaultVersionId) {
                return $version->isServable() ? $version : null;
            }
        }

        return null;
    }
}
