<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Serving;

use App\Branding\StylesheetUrl;
use App\Readers\Grants\GrantKeys;
use App\Seo\PublicProjectIndex;

/**
 * 🛑 The single three-way public check (§9.3.2).
 *
 * §9.3.2: "An architecture test MUST forbid any code path setting a public CDN
 * cache directive outside the single three-way public check (project public ∧
 * version public ∧ rule publicly cacheable)."
 *
 * So this is that check, and it is the only thing in the codebase that may
 * construct a publicly cacheable response. The architecture test asserts the
 * sole call site; this class's job is to make that assertion meaningful by
 * being small enough to read in one sitting.
 *
 * **Why a conjunction and not a precedence.** Each of the three can only
 * narrow. A public project with a private version is private; a public version
 * under a reader-policy rule that is not publicly cacheable is private. Writing
 * it as `&&` rather than as a chain of overrides means there is no order in
 * which the answers are considered, and therefore no ordering bug — the
 * failure mode in an override chain is that the last writer wins and somebody
 * adds a fourth input at the wrong end.
 */
final class CachePolicy
{
    /**
     * How long a browser may keep a public document.
     *
     * Short, because the browser cache cannot be purged. §8.9.10's epoch-in-the
     * -key makes a failed CDN purge degrade to stale public HTML for this long
     * and never to wrong routing, so this number is the worst case a reader
     * sees after a publish — not the worst case for correctness.
     */
    private const BROWSER_MAX_AGE = 60;

    /**
     * How long a published contract may be kept anywhere: it carries no
     * tenant's content and its URL carries its version.
     */
    private const CDN_MAX_AGE = 86_400;

    /**
     * 🛑 How long a CDN may keep a public document: the browser's 60 seconds
     * unless the operator raises it (RM-526, §9.3.2).
     *
     * It was a day, on the reasoning that the edge can be purged. DocUp sends
     * `Cache-Tag` and calls no purge (§11.5 leaves the integration to the
     * scale profile), so a project made private, or a page found to hold a
     * secret, stayed public at a CDN that honours `CDN-Cache-Control` for up
     * to 24 hours after DocUp refused it. An operator who purges by tag may
     * raise it, up to a day.
     */
    public static function cdnMaxAge(): int
    {
        $configured = config('docup.cache.cdn_max_age');

        if (! is_numeric($configured)) {
            return self::BROWSER_MAX_AGE;
        }

        return max(self::BROWSER_MAX_AGE, min(self::CDN_MAX_AGE, (int) $configured));
    }

    /**
     * 🛑 How long a reader's **own** browser may keep §8.15.1's chrome loader.
     *
     * An hour, and the number is a trade rather than a default. The script sits
     * at a fixed path (§8.15.1 forbids hashing it), so this is also the longest
     * a reader can go on running the previous release's chrome after an upgrade.
     * Shorter would put a conditional request on a hot path for no correctness
     * gain; much longer would let an upgrade that fixed a chrome defect take a
     * day to reach the readers who hit it.
     */
    private const CHROME_LOADER_MAX_AGE = 3_600;

    /**
     * Decide the cache directives for one response.
     *
     * @param  bool  $projectIsPublic  `projects.visibility === 'public'` (§8.2.10)
     * @param  bool  $versionIsPublic  `project_versions.visibility === 'public'`
     * @param  bool  $rulePubliclyCacheable  §12's reader policy; true when no
     *                                       rule restricts the response
     * @param  list<string>  $cacheTags  §9.3.3's scopes: mount, project,
     *                                   version, build, theme
     * @param  bool  $versionIsPreview  🛑 §8.20.1's `no-store`; a preview is
     *                                  never publicly cached whatever the
     *                                  other three inputs say
     */
    public static function decide(
        bool $projectIsPublic,
        bool $versionIsPublic,
        bool $rulePubliclyCacheable,
        array $cacheTags = [],
        bool $versionIsPreview = false,
    ): CacheDirectives {
        /*
         * 🛑 The whole check, in one expression. Anything that is not all three
         * is private, and private is the default rather than the exception —
         * so a fourth input added later that somebody forgets to wire in makes
         * responses private, not public.
         *
         * §8.20.1's preview joins that expression rather than sitting in its
         * own branch above it, and the defaults are why: `$versionIsPreview`
         * defaults to false, so a call site that has not been told about
         * previews behaves exactly as before — while a preview reaching a call
         * site that *has* been told can only ever narrow the answer. The
         * requirement asks for `no-store`, which is what
         * {@see CacheDirectives::private()} already emits on both axes.
         */
        if ($versionIsPreview || ! ($projectIsPublic && $versionIsPublic && $rulePubliclyCacheable)) {
            return CacheDirectives::private();
        }

        return CacheDirectives::publiclyCacheable(
            maxAge: self::BROWSER_MAX_AGE,
            cdnMaxAge: self::cdnMaxAge(),
            cacheTags: $cacheTags,
        );
    }

    /**
     * How long the edge may keep a 404 (§8.11.8).
     *
     * 🛑 Short, and much shorter than content. A 404 is a claim about
     * **absence**, and absence is the one answer a publish makes wrong:
     * the page that did not exist a minute ago is the page somebody just
     * added. Sixty seconds at the edge absorbs a flood of one URL and
     * bounds how long a newly published page can be denied.
     */
    private const NOT_FOUND_CDN_MAX_AGE = 60;

    /** And the browser keeps it for less, because a browser cache cannot be purged. */
    private const NOT_FOUND_BROWSER_MAX_AGE = 15;

    /**
     * 🛑 §8.11.8's edge-cacheable 404 — for an absence inside a scope whose
     * existence is already public, and for nothing else.
     *
     * > "404 responses MUST be edge-cacheable with a short TTL, and a
     * > progressive per-source penalty-box limiter MUST apply to 404 bursts
     * > and search. Read the Docs' June 2026 DDoS targeted exactly these
     * > paths."
     *
     * **The distinction this method exists to enforce** is between a 404
     * that means "there is nothing here" and a 404 that means "there is
     * something here and you may not see it". §12 answers the second with
     * a 404 on purpose, and caching *that* publicly would serve one
     * reader's refusal to a member who should have been let in — and would
     * confirm, to anyone watching the cache, which paths are the
     * interesting ones.
     *
     * 🛑 **And the first kind is only safe to cache where the second kind
     * cannot occur** (S2-08, §8.2.2, §8.2.7). This method used to make a
     * rejection that fired before any project was identified — an unknown
     * hostname, an unknown version slug — publicly cacheable, on the ground
     * that "there was no tenant for it to be about". Per request that is
     * true; per *name* it is the whole leak. A private project's host and a
     * private version's slug answer with a refusal, which is private, so an
     * unknown host or slug answering `public, max-age=15` told anybody with
     * `curl -I` which names were taken. A cache class is a header like any
     * other, and §8.2.7 wants a private project's absence "indistinguishable
     * from non-existence".
     *
     * So `null` — nothing identified — now counts as **not public**, exactly
     * as a partly identified scope always did, and the only absence the edge
     * may keep is one inside a public version of a public project, where the
     * refusal it could be confused with is a 401 challenge (§8.12.23's case
     * (b)) rather than a 404. {@see self::forConcealment()} names the class
     * every other 404 on the documentation origin shares.
     *
     * @param  bool|null  $projectIsPublic  null when no project was reached,
     *                                      which counts as not public
     * @param  bool|null  $versionIsPublic  null when no version was reached,
     *                                      which counts as not public
     * @param  bool  $rulePubliclyCacheable  §9.3.2's third input: false under
     *                                       a reader-policy rule that is not
     *                                       publicly cacheable
     */
    public static function forAbsence(
        ?bool $projectIsPublic = null,
        ?bool $versionIsPublic = null,
        bool $rulePubliclyCacheable = true,
    ): CacheDirectives {
        /*
         * 🛑 The three-way check, with `null` counted as **not public**. A
         * project reached without a version is a 404 about a project, and if
         * that project is private the 404 is an access decision wearing an
         * absence's clothes; a 404 about no project at all is the same
         * answer, because it is the one a private project's refusal must be
         * indistinguishable from.
         */
        if ($projectIsPublic !== true || $versionIsPublic !== true || ! $rulePubliclyCacheable) {
            return CacheDirectives::private();
        }

        return self::absence();
    }

    /**
     * 🛑 The one cache class of a 404 that conceals whether anything exists
     * (S2-08, §8.2.2, §8.12.23).
     *
     * The documentation origin answers an unknown host, an unknown version
     * or language slug, and a refusal of anything whose existence is private
     * with **one** response, and this is its cache class. It has to be
     * private, because half of what it covers is a refusal and §9.3.2 puts a
     * refusal about something private on `private, no-store` on both axes —
     * so the absences adopt the refusal's class rather than the other way
     * round.
     *
     * The cost is §8.11.8's: these 404s are no longer absorbed by the edge,
     * and a flood of invented hostnames or version slugs reaches the
     * application. The per-source penalty box still applies to every one of
     * them (`PenaltyBoxLimiter` counts each 404 and answers a source past its
     * allowance with a 429 instead), and the 404s a crawler or a stale link
     * actually produces — pages missing from a public version — keep their
     * edge-cacheable class through {@see self::forAbsence()}.
     */
    public static function forConcealment(): CacheDirectives
    {
        return CacheDirectives::private();
    }

    /**
     * 🛑 No cache tags, deliberately.
     *
     * §9.3.3 scopes a tag to mount, project, version, build and theme so a
     * publish can purge exactly what it changed. A 404 belongs to none of
     * those — it is about a path that has no build and no version — so a
     * tag would either be wrong or would purge content that is fine. The
     * short TTL is the invalidation instead, which is why it is short.
     */
    private static function absence(): CacheDirectives
    {
        return CacheDirectives::publiclyCacheable(
            maxAge: self::NOT_FOUND_BROWSER_MAX_AGE,
            cdnMaxAge: self::NOT_FOUND_CDN_MAX_AGE,
            cacheTags: [],
        );
    }

    /**
     * A published, versioned public contract (§8.1.11).
     *
     * 🛑 Here rather than in the controller, and that is the point of the
     * architecture test that sent it here: §9.3.2's invariant is that **one**
     * place decides public cacheability, so a second place that happened to
     * be right today is still the crack a private response eventually goes
     * through. The `.docup.yaml` schema is the first caller.
     *
     * Cacheable for a day, publicly, with no cache tags: the response carries
     * no tenant's anything — the schema describes the shape of a
     * configuration file and names no installation, no project and no host —
     * so there is nothing to scope a purge to. §8.1.11 puts the version in
     * the URL and gives the contract "a two-minor deprecation policy", which
     * means v1 never changes meaning and a v2 is a different URL; a long
     * cache is therefore correct rather than merely tolerable.
     */
    public static function forPublishedContract(): CacheDirectives
    {
        return CacheDirectives::publiclyCacheable(
            maxAge: self::CDN_MAX_AGE,
            cdnMaxAge: self::CDN_MAX_AGE,
            cacheTags: [],
        );
    }

    /**
     * §20.2's JWKS document — the second of §7.3's two `/.well-known/`
     * exceptions to "nothing under it is publicly cacheable".
     *
     * 🛑 Here for the reason {@see self::forPublishedContract()} is here, and
     * the architecture test sent this one the same way: §9.3.2's invariant is
     * that **one** place decides public cacheability. A controller writing
     * `'public, max-age=60'` by hand would be correct today and would be the
     * second place that has to stay correct forever.
     *
     * Public is right, and §8.12.11 is why: "Public-key verification lets the
     * edge verify and never mint." The document holds public keys, is identical
     * for every reader of every project on the installation, and names no
     * tenant — `grant_signing_keys` has no `organisation_id` column at all — so
     * a shared cache holding it crosses no boundary. No cache tags, for the
     * same reason the schema has none: there is nothing to scope a purge to.
     *
     * 🛑 The `max-age` is deliberately **not** this class's own CDN figure. It
     * is {@see GrantKeys::JWKS_CACHE_SECONDS}, which the
     * four-state rotation's `retiring` window is also derived from — one
     * constant, two consumers. A longer cache here without a longer retiring
     * window would strand grants at a rotation, which is exactly the failure
     * the four states exist to prevent.
     */
    public static function forGrantKeys(int $maxAge): CacheDirectives
    {
        return CacheDirectives::publiclyCacheable(
            maxAge: $maxAge,
            cdnMaxAge: $maxAge,
            cacheTags: [],
        );
    }

    /**
     * 🛑 §8.14.4's content-addressed branding bytes — a theme stylesheet, a
     * self-hosted font, an uploaded logo.
     *
     * > "Each theme revision MUST publish as an immutable content-addressed
     * > stylesheet with `max-age=31536000, immutable`, so 500 projects cost one
     * > bundle plus 500 small files and a token edit mints a new URL with
     * > nothing to purge."
     *
     * Here for the reason {@see self::forPublishedContract()} and
     * {@see self::forGrantKeys()} are here: §9.3.2's invariant is that **one**
     * place decides public cacheability, and a controller writing
     * `'public, max-age=31536000, immutable'` by hand would be a second place
     * that has to stay correct forever.
     *
     * **Why public is right.** The URL is a SHA-256 of the bytes. There is no
     * reader dimension — two readers of the same theme get the same file, and a
     * reader who has never been authorised for anything cannot construct the
     * URL without having been served a page that names it. §9.3.2's concern is
     * "private **documentation** entering a shared cache", and a design token
     * is not documentation: it is the tenant's choice of colour, which is on
     * public display in every page the theme styles.
     *
     * 🛑 **`immutable` is safe only because of the hash**, and that is the
     * whole argument. `immutable` tells a browser not to revalidate even on a
     * reload, so a mutable URL carrying it would be wrong for a year with no
     * remedy. A content-addressed URL cannot be wrong: different bytes are a
     * different URL. §8.14.4's "nothing to purge" is the same observation.
     *
     * No cache tags. A tag is a purge handle and there is nothing to purge —
     * which is the economy §8.14.4 is describing, not an omission.
     *
     * 🛑 **One divergence from §7.3, recorded rather than quietly taken.** §7.3
     * says "Nothing under `/_/` is publicly cacheable" and lists `/_/theme`
     * and `/_/assets` among its reserved names. The rule's reason — everything
     * else under `/_/` is request-scoped, so a shared entry would serve one
     * reader's answer to another — does not reach a path whose bytes are named
     * by their own hash, and §8.14.4 requires the opposite in terms. §7.3
     * already carries three carve-outs of this shape under `/.well-known/`.
     * {@see StylesheetUrl} states the amendment; the build log
     * records it.
     */
    /**
     * §8.2.7's installation project index, its sitemap and its robots file.
     *
     * 🛑 Here, and not written by hand in the controller, for §9.3.2's
     * invariant: ONE place decides public cacheability. {@see
     * self::forGrantKeys()} says the same thing and gives the same reason — a
     * controller emitting `'public, max-age=60'` itself would be correct today
     * and would be the second place that has to stay correct for ever.
     *
     * Public is right: the page is the same bytes for every visitor, by
     * design. §8.2.7's index is the installation's statement of what exists
     * publicly and {@see PublicProjectIndex} takes no principal, so
     * there is no per-reader variant for a shared cache to leak.
     *
     * 🛑 **Sixty seconds, and no cache tags, and the TTL is the
     * invalidation.** The membership of this list changes on events spread
     * across the whole installation — a project going private, a version being
     * unpublished, a canonical mount being deleted, a project being created —
     * and there is no single generation column to tag it with. A tag that is
     * only purged by some of those events is worse than no tag, because it
     * reads as complete.
     *
     * What a stale minute costs is bounded and worth stating: §8.2.10 requires
     * visibility to be "authoritative at decision time rather than a listing
     * flag", so a project that went private a moment ago is ALREADY refusing
     * requests — the stale page reveals that it exists, not its contents. That
     * is a real disclosure and it is why the figure is sixty seconds rather
     * than this class's day-long CDN default.
     */
    public static function forInstallationIndex(): CacheDirectives
    {
        return CacheDirectives::publiclyCacheable(
            maxAge: self::INSTALLATION_INDEX_MAX_AGE,
            cdnMaxAge: self::INSTALLATION_INDEX_MAX_AGE,
            cacheTags: [],
        );
    }

    /** §8.2.7's index: see {@see self::forInstallationIndex()} for why it is this short. */
    private const INSTALLATION_INDEX_MAX_AGE = 60;

    /**
     * Directives for §8.24.17's `/.well-known/tdmrep.json` (W3C TDMRep).
     *
     * Public: the file names a host's public path prefixes and a flag, and is
     * the same for every caller, so a shared cache holding it holds nothing a
     * reader could be refused. Five minutes, no tags: it changes when an
     * administrator refuses or allows AI training, and that should reach
     * crawlers soon, while a crawler reading a stale copy for a few minutes
     * reads a request it may ignore anyway.
     */
    public static function forTdmRep(): CacheDirectives
    {
        return CacheDirectives::publiclyCacheable(
            maxAge: self::TDMREP_MAX_AGE,
            cdnMaxAge: self::TDMREP_MAX_AGE,
            cacheTags: [],
        );
    }

    /** §8.24.17's TDMRep file: see {@see self::forTdmRep()}. */
    private const TDMREP_MAX_AGE = 300;

    /**
     * Directives for a branding asset addressed by its content hash: public for
     * a year, or for `branding.immutable_max_age`. A changed asset has a new
     * URL, so no cached copy is ever stale.
     */
    public static function forImmutableBrandingAsset(): CacheDirectives
    {
        $configured = config('branding.immutable_max_age');
        $maxAge = is_numeric($configured) ? (int) $configured : 31_536_000;

        return CacheDirectives::publiclyCacheable(
            maxAge: $maxAge,
            cdnMaxAge: $maxAge,
            cacheTags: [],
            immutable: true,
        );
    }

    /**
     * §8.23.5's renderer files: public for a year and immutable, like a
     * branding asset, and for the same reason. Each is addressed by its own
     * content hash, so a new release's renderer has a new URL and no cached
     * copy is ever stale. 🛑 The second exception to §7.3's "Nothing under
     * `/_/` is publicly cacheable" that §20.2 records: the bytes are DocUp's
     * own release, identical for every reader and every project, and carry
     * nothing of any documentation.
     */
    public static function forOpenApiRenderer(): CacheDirectives
    {
        return self::forImmutableBrandingAsset();
    }

    /**
     * 🛑 §8.15.2's addons payload: `Vary: Cookie`, never a shared cache entry.
     *
     * §8.15.2 asks for `Vary: Cookie` by name, and §7.3's "Nothing under `/_/`
     * is publicly cacheable" settles the rest — this path is request-scoped in
     * exactly the way §7.3's rule exists for. The payload's flyout is filtered
     * per reader (§8.12.9), so two readers of the same URL get different
     * answers, and a shared entry would serve one reader's version list to
     * another.
     *
     * 🛑 Here rather than in the controller even though nothing about it is
     * public, and §9.3.2's architecture test is why: the invariant is that one
     * place decides cacheability, and a controller writing its own directive is
     * a second place that has to stay correct forever.
     * {@see self::forGrantKeys()} records the same reasoning for the response
     * that went the other way.
     */
    public static function forAddons(): CacheDirectives
    {
        return CacheDirectives::private();
    }

    /**
     * 🛑 §8.16.6's search response, which can never be shared.
     *
     * > §8.16.6: "Visibility filters MUST be applied **server-side only**,
     * > derived from project authorisation, version visibility and each matched
     * > mount's `min_access`."
     *
     * A result set *is* the filter's output, so two readers of the identical
     * query string get different answers by design — §17's own exit criterion
     * for this phase is "anonymous and member queries on the same string return
     * **different** result sets". A shared cache entry would therefore serve one
     * reader's authorised set to another, which is GHSA-7fcx-wwr3-99jv's failure
     * (§14.1) with a query string instead of a path.
     *
     * 🛑 That makes this the one response in the product where a public
     * directive would be a disclosure rather than a performance mistake, and it
     * is also why `Vary: Cookie` is not enough on its own: `private, no-store`
     * is what {@see CacheDirectives::private()} emits, and §7.3's "nothing under
     * `/_/` is publicly cacheable" says the same thing from the other side.
     */
    public static function forSearch(): CacheDirectives
    {
        return CacheDirectives::private();
    }

    /**
     * 🛑 §9.3.2: a serving answer no cache may keep. Chiefly one about what
     * one reader may read, from `/_/composition` and `/_/x/` alike, refusals
     * included; also a redirect whose target moves and a missing asset's 503.
     *
     * The full private set, not `no-store` alone. Behind a CDN rule that
     * overrides the origin's `Cache-Control`, `Vary: Cookie` and
     * `CDN-Cache-Control` are what still keep one member's component list or
     * symbol inventory from the next anonymous caller, and these two
     * endpoints sent neither (RM-807, B21-12).
     */
    public static function forReaderData(): CacheDirectives
    {
        return CacheDirectives::private();
    }

    /**
     * 🛑 §8.11.8's 429, and the one case where the limiter's own response must
     * **not** inherit the cacheability of what it replaced.
     *
     * A penalised 404 would otherwise be answered with `forAbsence()`'s public,
     * short-TTL directive — and a cached 429 is a denial of service the edge
     * performs on the application's behalf, held for every client that shares
     * the entry. The penalty is per source (`PenaltyBox` hashes it), so the
     * response is per source, so it is private.
     *
     * 🛑 And this does not weaken §8.11.8's other half. The requirement is that
     * an ordinary 404 stays edge-cacheable "throughout" a burst, which
     * {@see self::forAbsence()} keeps doing: what changes here is only the
     * response a *penalised* source receives, and `BuildNotFoundPageTest`
     * asserts, through the kernel, that another source's directives are
     * byte-identical before and during a burst.
     */
    public static function forPenalty(): CacheDirectives
    {
        return CacheDirectives::private();
    }

    /**
     * 🛑 §8.15.1's chrome loader, at its stable non-content-hashed path.
     *
     * > "a deferred script at a **stable, non-content-hashed** path […] Hashing
     * > the loader path would orphan chrome on every historical artifact at
     * > each upgrade."
     *
     * So the URL is fixed and the bytes behind it change at every upgrade —
     * which is precisely the shape `immutable` must never be applied to, and
     * the reason this cannot reuse
     * {@see self::forImmutableBrandingAsset()}. The script is identical for
     * every reader and names no tenant, so a *public* entry would cross no
     * boundary; it is **private** anyway, because §7.3's rule is stated without
     * exception for this namespace, and the one divergence this product takes
     * from it is already spent — on a path whose bytes are named by their own
     * hash ({@see self::forImmutableBrandingAsset()}), which this one
     * deliberately is not.
     *
     * The cost of that choice is one conditional request per reader per hour
     * rather than zero, answered by a 304 from a strong ETag over the script's
     * own digest. The benefit is that `/_/` keeps one rule.
     */
    public static function forChromeLoader(): CacheDirectives
    {
        return CacheDirectives::privatelyCacheable(self::CHROME_LOADER_MAX_AGE);
    }

    /**
     * §9.3.3's cache tags: "scoped to mount, project, version, build and theme".
     *
     * 🛑 Every tag is an opaque identifier, never a slug. A tag reaches the CDN,
     * which is a third party for most installations, and a slug there would
     * leak project names to it — and would also strand the tag when a project
     * is renamed, so a purge after a rename would miss exactly the content the
     * rename made wrong.
     *
     * @param  string|null  $themeId  §9.3.3's theme scope; no caller passes
     *                                one, so no response carries a `t-` tag
     * @return list<string>
     */
    public static function tagsFor(
        string $mountId,
        string $projectId,
        string $versionId,
        string $buildId,
        ?string $themeId = null,
    ): array {
        $tags = [
            'm-'.$mountId,
            'p-'.$projectId,
            'v-'.$versionId,
            'b-'.$buildId,
        ];

        if ($themeId !== null) {
            $tags[] = 't-'.$themeId;
        }

        return $tags;
    }
}
