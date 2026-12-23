<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Serving;

use App\Branding\ThemeDelivery;
use App\Branding\ThemeTarget;
use Illuminate\Support\Facades\Cache;

/**
 * 🛑 §8.11.5's 404 chain, and ADR 0003's measurement.
 *
 * > "The 404 chain MUST be: `{path}/index.html` (302 to slash form) →
 * > ordered redirects → the matched mount's `404.html` → the primary
 * > mount's → the default version's → the branded built-in."
 *
 * Five fallbacks, and the fourth link is the one with a trap in it:
 *
 * > "🛑 A generator-supplied `404.html` is **inherently root-anchored** — a
 * > 404 page is served from arbitrary URL depth, so it cannot use relative
 * > asset paths, and MkDocs Material's measured output puts all 8 of its
 * > root-absolute references in that one file. The ingestor MUST therefore
 * > record whether a `404.html` contains root-absolute references, and the
 * > chain MUST **skip** one so flagged whenever the project is served at a
 * > non-root `path_prefix` or under a component-mount prefix, falling
 * > through to the branded built-in rather than serving a stylesheet-less
 * > page."
 *
 * **Why a generator cannot win this.** Every other page in a build knows
 * its own depth, so a generator can emit `../../css/main.css` and be right.
 * A 404 page is served for a URL that does not exist, at a depth nobody
 * chose — so relative paths are impossible and the generator has no option
 * but `/css/main.css`. That is correct when the project is at the root of
 * its host and wrong the moment it is at `/docs/`, where `/css/main.css`
 * belongs to whatever is at the root instead.
 *
 * So the choice at a prefix is between a 404 page with no styling — which
 * looks like a broken site rather than a missing page — and DocUp's own.
 * The requirement picks DocUp's, and this class is where that happens.
 */
final readonly class NotFoundChain
{
    /**
     * Which link in the chain answered, as the resolver header reports it.
     */
    public const string HEADER_RULE = 'notfound';

    /**
     * Whether a mount may serve its build's own `404.html`.
     *
     * @param  string  $pathPrefix  where the version's pages are served from:
     *                              {@see VersionUrl::root()}, with the
     *                              language and version in it (RM-534), not
     *                              only the domain's path prefix
     * @param  bool|null  $rootAbsolute  what the ingestor recorded; **null is
     *                                   treated as true**, because a build
     *                                   that predates the check has no answer
     *                                   and "unknown" must not read as "safe"
     */
    public static function mayServeBuildPage(string $pathPrefix, string $mountPath, ?bool $rootAbsolute): bool
    {
        if ($rootAbsolute === false) {
            /*
             * The generator emitted no root-absolute references, so the
             * page works at any depth. Nothing to skip.
             */
            return true;
        }

        return self::atOriginRoot($pathPrefix, $mountPath);
    }

    /**
     * Whether this mount's content is served from the origin's root.
     *
     * 🛑 **Both** prefixes, because either one breaks a root-absolute
     * reference identically. §8.10.1's `path_prefix` puts a whole project
     * under `/docs/`; §8.7.16's component mount puts part of one under
     * `/reference/`. A check that looked at only the first would serve a
     * stylesheet-less page to every composed project, which is the shape
     * §8.7's whole stage is about.
     */
    public static function atOriginRoot(string $pathPrefix, string $mountPath): bool
    {
        return self::isRoot($pathPrefix) && self::isRoot($mountPath);
    }

    private static function isRoot(string $prefix): bool
    {
        $trimmed = trim($prefix, '/');

        return $trimmed === '';
    }

    /**
     * The branded built-in, as bytes.
     *
     * 🛑 Static, tiny and self-contained: no stylesheet, no script, no font
     * and no image, so it cannot itself depend on a path. §8.11.8 makes
     * 404s edge-cacheable and §9.3.5 names "404 bursts" as a rate-limited
     * class, which together mean this is the response a flood receives —
     * so it has to be the cheapest thing the application can produce that
     * still tells a human what happened.
     *
     * Inline styles rather than a stylesheet for exactly that reason: a
     * `<link>` here would turn one cheap 404 into two requests, the second
     * of which is a real file lookup.
     *
     * @param  array{heading: string, body: string}|null  $custom  §8.14.7's tenant text, from {@see self::tenantContent()}
     */
    public static function builtIn(?string $language = null, ?array $custom = null): string
    {
        /*
         * One template for every reader-facing page DocUp renders, in the
         * documentation's language (§9.5.3, RM-20 D1-06). With no
         * language it is the English page.
         */
        return ReaderPages::notFound($language, $custom);
    }

    /**
     * 🛑 §8.14.7's tenant 404 content for a project and version, cached
     * (RM-57 D1-05).
     *
     * Cached for five minutes, and that bound is the whole design: this page
     * is what a 404 flood receives (§9.3.5), so resolving a theme per miss
     * would put a cascade of queries behind every request of an abuse class;
     * once per project and version every five minutes is a cost a flood
     * cannot multiply. A published change to the 404 text therefore reaches
     * readers within five minutes rather than at once, which is recorded on
     * the theme screen's behaviour rather than hidden.
     *
     * Null when the theme sets none, or when it cannot be read: a reader who
     * hit a missing page gets DocUp's page, never a 500.
     *
     * @return array{heading: string, body: string}|null
     */
    public static function tenantContent(?string $organisationId, string $projectId, ?string $versionId): ?array
    {
        // Hashed so the key is the same shape whichever form the ids arrive in.
        $key = 'docup:notfound-content:'.hash('xxh128', $projectId.'|'.($versionId ?? '-'));

        /** @var array{heading: string, body: string}|false $cached */
        $cached = Cache::remember($key, 300, static function () use ($organisationId, $projectId, $versionId): array|false {
            try {
                return ThemeDelivery::make(organisationId: $organisationId, projectId: $projectId)
                    ->notFoundContent(new ThemeTarget(
                        organisationId: $organisationId,
                        projectId: $projectId,
                        versionId: $versionId,
                    )) ?? false;
            } catch (\Throwable) {
                return false;
            }
        });

        return $cached === false ? null : $cached;
    }
}
