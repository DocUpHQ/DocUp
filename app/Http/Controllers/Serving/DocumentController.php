<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Serving;

use App\Access\AccessDecision;
use App\Access\AccessSurface;
use App\Access\ComponentCeiling;
use App\Access\ReaderContext;
use App\Access\ReaderGate;
use App\Analytics\AnalyticsRecorder;
use App\Analytics\AnalyticsTarget;
use App\Artifacts\ArtifactIngestor;
use App\Artifacts\ContentTypes;
use App\Auth\AccessLevel;
use App\Auth\Providers\DegradedResponse;
use App\Domains\Domains;
use App\Http\Middleware\RejectNonCanonicalPath;
use App\Metrics\Sli;
use App\Metrics\Stopwatch;
use App\Metrics\SwallowedErrors;
use App\Metrics\SwallowSite;
use App\Projects\ApiReferenceSettings;
use App\Readers\EstablishedReader;
use App\Readers\ReaderResolver;
use App\Redirects\RedirectEngine;
use App\Redirects\Redirects;
use App\Redirects\RedirectSet;
use App\Redirects\RedirectTarget;
use App\Serving\ApiReferencePages;
use App\Serving\ArtifactHandoff;
use App\Serving\CacheDirectives;
use App\Serving\CachePolicy;
use App\Serving\CanonicalLocations;
use App\Serving\DocumentationPolicy;
use App\Serving\FileKind;
use App\Serving\FileOutcome;
use App\Serving\Hreflang;
use App\Serving\ManifestReader;
use App\Serving\MountMatch;
use App\Serving\Negotiation;
use App\Serving\NotFoundChain;
use App\Serving\PublicExistence;
use App\Serving\ReaderPages;
use App\Serving\RejectionReason;
use App\Serving\Resolver;
use App\Serving\RouteKind;
use App\Serving\RouteOutcome;
use App\Serving\RoutingSnapshot;
use App\Serving\RoutingSnapshotLoader;
use App\Serving\SnapshotMount;
use App\Serving\SnapshotVersion;
use App\Serving\TranslationNotice;
use App\Serving\Translations;
use App\Serving\TransportSecurity;
use App\Serving\VersionUrl;
use App\Support\HeaderValue;
use App\Support\Uuid;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;

/**
 * The document proxy: authorise, then hand the bytes to the edge (§8.9).
 *
 * 🛑 This class never reads a documentation byte. §8.9.8: "Documentation bytes
 * MUST NOT be read by application code. The application authorises and then
 * hands off by internal redirect." An architecture test forbids every file
 * function in `App\Serving`, and the only thing this controller sends is a
 * header naming a path.
 *
 * The sequence, and why it is this order:
 *
 * 1. The §8.9.6 path check has already run, in middleware, before anything
 *    else. Its position is the whole of its value.
 * 2. Resolve the host to a routing snapshot — one query, by host alone (§8.9.4).
 * 3. Resolve the path against it, purely (§8.9.1).
 * 4. 🛑 Authorise, through the one `EffectiveAccess` function (§12.3), at
 *    §8.11.1's position: after version resolution and **before** the forced
 *    redirect pass. A forced rule is a redirect to somewhere else on the site,
 *    and emitting one for a reader who may not read this version would disclose
 *    that the version exists.
 * 5. Read the version manifest and the matched build's file manifest, both
 *    immutable and both cached (§8.8.3, §8.7.18).
 * 6. Answer `304` from the manifest digest **before any handoff** (§8.9.9).
 * 7. Decide cacheability through the single three-way check (§9.3.2), with the
 *    authorisation decision supplying its third input.
 * 8. 🛑 Re-check §8.7.7's component ceiling after the mount has matched, and
 *    hand off.
 *
 * Step 6 before step 8 is the one that saves the most work: a repeat reader
 * gets a 304 without the edge touching storage at all.
 *
 * 🛑 Step 4 runs for a **public** project too. §8.12.14: "There MUST be no
 * public fast path that bypasses an authorisation decision on a cached
 * `is_public` flag." The decision is pure and the policy is one cached query,
 * so the public path and the private path are the same path.
 *
 * 🛑 **One 404 for everything whose existence is not public** (S2-08,
 * §8.2.2, §8.2.7, §8.12.23). An unknown host, an unknown version or language
 * slug, and a refusal of a private project or version are the same response
 * — status, every header, cache class and body — built in one place,
 * {@see self::conceal()}. Otherwise each would say what it was: the
 * resolver its rule, the gate its conjunct, and the two would take
 * different cache classes, so `curl -I` would enumerate every tenant's
 * private hostnames and unreleased version slugs. The resolver's implicit
 * redirects are authorised
 * before they are emitted for the same reason (§8.11.1 puts them after the
 * decision): a `Location` naming a private version is that version's
 * existence, disclosed. Reasons survive where an operator can use them — in
 * §20.3's decision log, in §8.12.25's simulator and in the server log — and
 * a 404 about a page missing from a public version keeps its reason and
 * §8.11.8's edge-cacheable class, because there the refusal it could be
 * confused with is a 401 challenge rather than a 404.
 */
final class DocumentController
{
    /**
     * Where §8.6.13's banner is carried.
     *
     * 🛑 The `X-DocUp-` prefix is the family §7.4 strips from every inbound
     * request before Laravel sees it, so a reader cannot send this header and
     * nothing downstream can mistake theirs for ours. §8.15's addons runtime
     * reads it, and it is what makes the refusal visible from outside, which is
     * the only way §8.6.13 can be checked in production.
     */
    public const NOTICE_HEADER = 'X-DocUp-Notice';

    /**
     * @param  RoutingSnapshotLoader  $snapshots  the host's routing snapshot, the serving path's
     *                                            one database read (§8.9.1)
     * @param  Resolver  $resolver  the one mount matcher (§4.3/7)
     * @param  ManifestReader  $manifests  a version's manifest, and the files it lists
     * @param  ArtifactHandoff  $handoff  hands a file's bytes to the edge, never through PHP
     *                                    (§8.9.8)
     * @param  Translations  $translations  where a page exists across its translation group
     *                                      (§8.6.12)
     * @param  CanonicalLocations  $canonical  a project's canonical mount (§8.10.3)
     * @param  Redirects  $redirects  the one write path for redirect rules
     * @param  RedirectEngine  $engine  evaluates redirect rules (§8.11.2)
     * @param  ReaderGate  $gate  §8.12.21's gate: load the policy, decide, record
     * @param  ReaderResolver  $readers  the reader a request presents
     * @param  AnalyticsRecorder  $analytics  the one write path for analytics (§8.17)
     * @param  Stopwatch  $stopwatch  the serving latencies, flushed after the response (§9.2)
     */
    public function __construct(
        private readonly RoutingSnapshotLoader $snapshots,
        private readonly Resolver $resolver,
        private readonly ManifestReader $manifests,
        private readonly ArtifactHandoff $handoff,
        private readonly Translations $translations,
        private readonly CanonicalLocations $canonical,
        private readonly Redirects $redirects,
        private readonly RedirectEngine $engine,
        private readonly ReaderGate $gate,
        private readonly ReaderResolver $readers,
        private readonly AnalyticsRecorder $analytics,
        private readonly Stopwatch $stopwatch,
    ) {}

    /**
     * Serve a documentation path: resolve it, authorise it, then hand the bytes to the edge (§8.9).
     */
    public function __invoke(Request $request): Response
    {
        /*
         * §15.1's resolution SLI, measured over §9.2's span: the
         * snapshot load and the grammar walk, which together are what that
         * budget allows 15 ms for. Accumulated in memory and flushed after the
         * response by {@see RecordServingMetrics} — see {@see Stopwatch} for
         * why the Valkey write is not charged to the budget it measures.
         */
        $began = hrtime(true);
        $snapshot = $this->snapshots->load((string) $request->getHost());

        // §8.10.19's HSTS on every response from this host (RM-205): {@see TransportSecurity}.
        return TransportSecurity::apply($request, $snapshot, $this->serve($request, $snapshot, $began));
    }

    /** The response for one documentation request, before the host's HSTS. */
    private function serve(Request $request, RoutingSnapshot $snapshot, int $began): Response
    {
        $path = RejectNonCanonicalPath::rawPath($request);

        $route = $this->resolver->resolveRoute($snapshot, $path);
        $this->stopwatch->record(Sli::Resolution, (hrtime(true) - $began) / 1_000_000_000);

        if ($route->kind === RouteKind::Redirect) {
            return $this->implicitRedirect($request, $snapshot, $route);
        }

        if ($route->kind === RouteKind::Rejected && $route->matchedRule === 'mount.redirect_mode') {
            $canonicalised = $this->hostRedirect($request, $snapshot, $path);

            if ($canonicalised !== null) {
                return $canonicalised;
            }
        }

        if ($route->kind === RouteKind::Rejected) {
            $reason = $route->reason ?? RejectionReason::HostNotFound;

            /*
             * 🛑 S2-08: every resolution failure that is a 404 is the one
             * concealed refusal, whatever it failed on. Each of these names
             * something a private resource hides behind — `host.no_mounts`
             * beside a private project's host, `version.no_match` beside a
             * private version's slug, `version.not_servable` beside an
             * unpublished one, `path.reserved` on a host that exists — and
             * the resolver runs before anything knows whether the reader may
             * learn which.
             *
             * That includes a language the project does not publish. It used
             * to answer with §8.6.13's banner listing the project's language
             * roots, and the list was every servable version's, private ones
             * included: a guessed `/de/` on a private project returned its
             * name, its languages and its versions' URLs. §8.6.13 asks for a
             * banner on a page missing from a language that *exists*, which
             * {@see self::untranslatedNotice()} still gives once the reader
             * has been authorised.
             *
             * A 400 is left alone: it is about the request's syntax, decided
             * before anything that exists was consulted (§8.9.6).
             */
            if ($reason->status() === 404) {
                return $this->conceal($request, $route->matchedRule.':'.$reason->value);
            }

            return $this->refuse($request, $reason, $route->matchedRule);
        }

        $version = $route->version;
        $mount = $route->mount;

        if ($version === null || $mount === null || $version->publishedManifestId === null) {
            // resolveRoute() guarantees all three on a Resolved outcome. Kept
            // as a narrowing rather than an assumption: a 404 is the safe
            // answer if that guarantee is ever weakened, and a type error on
            // the serving path is not.
            return $this->conceal($request, 'version.not_servable:'.RejectionReason::NothingPublished->value);
        }

        $relative = VersionUrl::within($mount, $path);

        /*
         * 🛑 §12.3's one decision, at §8.11.1's position in the order: after
         * version resolution, before the forced redirect pass.
         *
         * The component ceiling is **not** supplied yet — §8.7.7 requires it to
         * be "re-evaluated on every request after mount matching", and the
         * mount has not matched. It is re-checked below, once it has, and that
         * second call is the requirement rather than a belt-and-braces repeat.
         *
         * 🛑 **`$route->remainder`, not `$relative`**, and the two are
         * different coordinate spaces rather than the same one spelled twice.
         * `$relative` is version-**rooted** — `/en/latest/guide.html` — which
         * is what §8.11.2's redirect patterns are written against, as the
         * twelve documented URL cases show. §12.3 makes an access rule's
         * `path_patterns` "expressed **relative to a component mount**", and
         * `remainder` is exactly that space: the path the resolver matches
         * mount prefixes against. Handing the policy the version-rooted form
         * would make an operator's `/internal` rule match nothing at all —
         * silently, with the section they meant to protect governed by
         * whatever rule comes next.
         */
        /*
         * 🛑 The reader is **established before** the decision, and the decision
         * is unchanged.
         *
         * {@see ReaderContext} is filled from `docs_sessions` and a verified
         * grant, and that shape is what keeps this step two lines rather than a
         * rewrite: `EffectiveAccess` gains no parameter, no branch and no
         * knowledge that sessions exist.
         *
         * 🛑 §8.12.14 still holds. A reader arriving with a valid grant skips
         * the *session lookup*, never the decision: flip this project to private
         * and the next request's grant still verifies and is still refused,
         * because the epoch it carries no longer matches.
         */
        $reader = $this->readers->establish(
            $request,
            $snapshot->domainId,
            $mount->project,
            AccessSurface::Proxy,
        );

        /*
         * 🛑 §8.12.19's branded 503, **before** the decision and not instead of
         * it being made.
         *
         * "A degraded binding MUST deny with a branded 503 naming the binding …
         * never fall back to another provider, never to public." The reader was
         * established as anonymous by the resolver precisely so that nothing
         * downstream can mistake a degraded provider for an absent one — and
         * returning here is what stops a `members` project with a broken IdP
         * answering a 404 that reads as "no such page".
         *
         * 🛑 This is not a path that bypasses §12.3. The refusal has already
         * been reached: {@see \App\Auth\Providers\ProviderOutcome::merge()}
         * short-circuits on `degraded` and establishes no leaves, so §12.3
         * would refuse this reader too. What the 503 changes is the
         * **representation** — §8.12.24's own division between an outcome and
         * how it is rendered.
         */
        if ($reader->isDegraded()) {
            return DegradedResponse::for((string) $reader->degradedBinding, $route->language);
        }

        /*
         * 🛑 §8.7.7's component ceiling is §12.3's fifth conjunct, and it is
         * supplied **here**, to the one gate call, rather than to a second
         * call further down.
         *
         * The requirement is that the ceiling is "re-evaluated on every request
         * **after mount matching**", and that is satisfied by
         * {@see ManifestReader::ceilingForPath()} doing the matching itself —
         * through the one {@see Resolver} (§4.3/7), against the same
         * `$route->remainder` the match below uses, so the two cannot disagree
         * about which component owns the path. "After mount matching" is a
         * statement about what the value depends on, not about where in this
         * method the call goes.
         *
         * 🛑 **And there must be exactly one call, which is the other half of
         * why it is here.** Two calls — the four version-level inputs, then the
         * ceiling behind `if ($ceiling !== null)` — fail both ways. A guard that
         * never enters leaves §12.3's fifth conjunct dead, and a `restricted`
         * component inside a version later declassified to public is served to
         * anonymous readers (§18.23). Two live calls
         * record **two** decisions for one reader request, which §20.3 forbids
         * ("aggregated allows — one row per session, version and hour", and a
         * trail that counts one page view twice is a trail nobody can reason
         * about). One call with five inputs is both requirements at once.
         *
         * The cost is that a refused request now reads the composition entry
         * before it is refused. That is one keyed cache read of an immutable
         * document, it emits nothing, and §8.9.6's "reject before any cache
         * lookup" is about byte-canonical paths in
         * {@see RejectNonCanonicalPath}, which has already run.
         */
        $decision = $this->gate->authorise(
            mount: $mount,
            version: $version,
            language: $route->language,
            path: $route->remainder,
            surface: AccessSurface::Proxy,
            componentCeiling: $this->manifests->ceilingForPath(
                $version->publishedManifestId,
                $route->remainder,
            ),
            reader: $reader->context,
        );

        if (! $decision->allowed) {
            return $this->refuseAccess($request, $decision, $mount, $version, $route->language);
        }

        /*
         * 🛑 §8.11.1's **forced** user rules, which come after authorisation
         * and before everything that looks at what exists.
         *
         * "Forced" is the whole distinction: this pass wins over a file
         * that is still in the build output, which is how an operator
         * retires a page they cannot remove from the generator. The
         * unforced pass runs after the existence probe, further down, and
         * only catches paths that name nothing.
         */
        $rules = $this->redirects->setFor((string) $mount->project->id, $mount->project->routingEpoch);
        $redirect = $this->forcedRedirect($rules, $mount, $version, $route->language, $relative);

        if ($redirect !== null) {
            return $redirect;
        }

        /*
         * 🛑 §8.7.15's generated redirects, consulted BEFORE the mount is
         * matched, and §8.11.1's fixed order is why: "implicit redirects"
         * come before the "existence probe". A shadowed path is one the
         * deeper mount does not serve — the planner only records those —
         * so this can never shadow a real page, and consulting it after the
         * file lookup would turn a redirect into a 404 for every reader
         * whose bookmark the override was meant to protect.
         */
        $shadow = $this->manifests->shadowRedirects($version->publishedManifestId)[$route->remainder] ?? null;

        if (is_string($shadow)) {
            return $this->redirect(
                substr($path, 0, strlen($path) - strlen($route->remainder)).$shadow,
                'composition.shadowed_path',
            );
        }

        $began = hrtime(true);
        $mounts = $this->manifests->mounts($version->publishedManifestId);
        $match = $this->resolver->resolveMount($mounts, $route->remainder);
        $this->stopwatch->record(Sli::Resolution, (hrtime(true) - $began) / 1_000_000_000);

        if ($match === null || $match->buildId === null) {
            return $this->unforcedOrRefuse(
                $request,
                $rules,
                $mount,
                $relative,
                $route->language,
                $version,
                $decision,
                RejectionReason::MountNotFound,
                'component.no_match',
                fn (): ?string => $this->buildNotFoundPage($mount, $mounts, $match),
            );
        }

        /*
         * §8.7.7's ceiling was asked about at the gate call above, which is
         * the only one — see the note there for why it is one call and not
         * two, and why "after mount matching" is satisfied by
         * {@see ManifestReader::ceilingForPath()} matching the mount itself.
         * The snapshot in the manifest is what it consults, rather than the
         * component's current value, so loosening a ceiling cannot
         * retroactively expose what was mounted under the old one; §8.7.7
         * makes that loosening "a separate audited action that re-validates
         * every existing mount".
         */
        $began = hrtime(true);
        $buildId = $match->buildId;
        $file = $this->resolver->resolveFile($this->manifests->files($buildId), $match);
        $this->stopwatch->record(Sli::Resolution, (hrtime(true) - $began) / 1_000_000_000);

        /*
         * 🛑 §8.8.6's soft landing (RM-44 B-21): for five minutes
         * after a flip, a path the new build does not have resolves against
         * the previous one, so a page loaded a second before the publish can
         * still fetch the renamed assets it links to. Consulted only on a
         * miss, so the new build always wins, and before the unforced rules
         * and the 404 chain, because it is part of §8.11.1's existence probe.
         */
        $softLanding = false;

        if ($file->kind === FileKind::Rejected) {
            $landed = $this->softLanding($version, $route->remainder);

            if ($landed !== null) {
                [$match, $file, $buildId] = $landed;
                $softLanding = true;
            }
        }

        if ($file->kind === FileKind::Directory) {
            // §8.9.7's slash form, rebuilt as an absolute path so the redirect
            // keeps every prefix the request carried.
            return $this->redirect(
                rtrim($path, '/').'/',
                'file.directory_redirect',
            );
        }

        if ($file->kind === FileKind::Rejected) {
            /*
             * 🛑 §8.6.13's second case, and the one the requirement is
             * actually about: the language exists, this page is not in it.
             * "never a silent fallback to another language" — so the answer
             * is still a 404 and the only thing that changes is that the
             * reader is told where the page does live.
             */
            $notice = $this->untranslatedNotice($mount, $version, $route->remainder, $reader->context);

            if ($notice !== null) {
                return $this->refuseUntranslated($notice, 'file.no_match');
            }

            /*
             * 🛑 §8.11.1's last step: "**unforced** user rules by position",
             * after the existence probe has shown the path names nothing.
             * This is the ordinary case — an inbound link to a page that was
             * removed — and running it here rather than earlier is what
             * stops a widened pattern from shadowing a live page.
             */
            return $this->unforcedOrRefuse(
                $request,
                $rules,
                $mount,
                $relative,
                $route->language,
                $version,
                $decision,
                $file->reason ?? RejectionReason::FileNotFound,
                'file.no_match',
                fn (): ?string => $this->buildNotFoundPage($mount, $mounts, $match),
            );
        }

        return $this->deliver($request, $snapshot, $route, $mount, $version, $reader, $decision, $file, $buildId, $softLanding);
    }

    /**
     * The redirect a forced rule answers this path with, or null when no
     * forced rule matches it.
     *
     * @param  string  $language  the language the route resolved, empty when the project has none
     * @param  string  $relative  the path within the version, which is what the rules match
     */
    private function forcedRedirect(
        RedirectSet $rules,
        SnapshotMount $mount,
        SnapshotVersion $version,
        string $language,
        string $relative,
    ): ?Response {
        $forced = $this->engine->follow(
            $rules,
            $relative,
            $language,
            $version->slug,
            forced: true,
            scheme: $mount->versioningScheme(),
        );

        if ($forced === null) {
            return null;
        }

        return $this->redirect(
            $this->absoluteTarget($mount, $forced->to),
            'redirect.'.$forced->rule,
            $forced->status,
        );
    }

    /**
     * Answer with a file the reader may see: the encoding negotiated, its
     * validator, the cache directives, the reader's grant and the edge
     * handoff.
     *
     * @param  SnapshotMount  $mount  the mount the route resolved
     * @param  SnapshotVersion  $version  the version the route resolved, published
     * @param  string  $buildId  the build that holds the file
     * @param  bool  $softLanding  the file came from the previous build's window, so no cache may keep it
     */
    private function deliver(
        Request $request,
        RoutingSnapshot $snapshot,
        RouteOutcome $route,
        SnapshotMount $mount,
        SnapshotVersion $version,
        EstablishedReader $reader,
        AccessDecision $decision,
        FileOutcome $file,
        string $buildId,
        bool $softLanding,
    ): Response {
        $entry = $file->entry;

        if ($file->key === null || $file->etag() === null || $entry === null) {
            return $this->conceal($request, 'file.no_storage_key:'.RejectionReason::FileNotFound->value);
        }

        /*
         * §8.9.13: serve a pre-compressed sidecar where one exists. The chosen
         * key may therefore differ from the resolved one — and when it does, the
         * ETag comes from the SIDECAR's manifest entry, because §8.9.12 derives
         * the validator from the digest of what is served. A shared validator
         * would let a cache answer a client that never asked for gzip.
         */
        $files = $this->manifests->files($buildId);

        [$servedKey, $encoding] = Negotiation::choose(
            $files,
            $file->key,
            $request->headers->get('Accept-Encoding'),
        );

        $servedEntry = $files[$servedKey] ?? $entry;

        // §8.8.1's prefix is built by the artifact store and nowhere else; the
        // manifest path is the rest of the key.
        $storageKey = $this->manifests->storageKeyFor($buildId, $servedKey);

        /*
         * 🛑 §8.9.9: "`304` MUST be answerable from the manifest digest before
         * any handoff." Answered here, so a repeat reader costs one manifest
         * lookup and no storage access at all — which is the difference between
         * a cheap revalidation and the edge opening a file to compute an ETag it
         * was about to be told.
         */
        /*
         * A soft-landing response is never stored. The window closes within
         * minutes, and a cached copy of the old build's file would outlive it
         * and later shadow whatever the new build puts at that path.
         */
        $directives = $softLanding ? CacheDirectives::private() : CachePolicy::decide(
            projectIsPublic: $mount->project->visibility === 'public',
            versionIsPublic: $version->visibility === 'public',
            /*
             * 🛑 §9.3.2's third input, supplied by the decision rather than assumed.
             *
             * It can only narrow. A rule may declare itself publicly cacheable
             * only when its requirement is literally the public terminal
             * (refused at write time otherwise), so an allow that needed a
             * credential arrives here as `false` and the response is private —
             * which is the direction §9.3.2 cares about.
             */
            rulePubliclyCacheable: $decision->rulePubliclyCacheable,
            /*
             * 🛑 §8.20.1: "with `no-store` and `noindex`". Taken from the
             * version rather than from the host, so there is no route that
             * serves a preview cacheably — SnapshotVersion::$kind records why
             * the host is the wrong place to decide it.
             */
            versionIsPreview: $version->isPreview(),
            cacheTags: CachePolicy::tagsFor(
                mountId: Uuid::toText($mount->id),
                projectId: Uuid::toText($mount->project->id),
                versionId: Uuid::toText($version->id),
                buildId: $buildId,
            ),
        );

        /*
         * The validator describes the bytes that will be sent, so it is taken
         * after negotiation. §8.9.12: "an `ETag` derived from the manifest
         * digest" — of the served object.
         */
        $etag = '"'.$servedEntry['sha256'].'"';

        /*
         * 🛑 §8.12.11's grant, minted once per TTL and **after** the allow.
         *
         * Attached to the 304 as well as the 200, because a conditional request
         * is a request: a reader whose grant expired while their browser held a
         * fresh `If-None-Match` would otherwise get a 304 with no new grant,
         * and every subsequent asset would re-read the session. One place,
         * both exits.
         */
        $issued = $snapshot->domainId === null ? [] : $this->readers->issue(
            decision: $decision,
            reader: $reader,
            project: $mount->project,
            domainId: $snapshot->domainId,
            versionId: $version->id,
            versionSlug: $version->slug,
            surface: AccessSurface::Proxy,
        );

        if ($this->matchesEtag($request, $etag)) {
            return self::withCookies(
                response('', 304, $directives->headers() + ReaderGate::headers($decision) + [
                    'ETag' => $etag,
                    RejectNonCanonicalPath::RESOLVER_HEADER => 'file.not_modified',
                ]),
                $issued,
            );
        }

        $headers = $directives->headers() + ReaderGate::headers($decision) + $this->contentHeaders(
            // The RESOLVED path, not the served one: the content type and the
            // inline/attachment disposition describe the document a reader
            // asked for, not the container it arrived in. A gzip sidecar of an
            // HTML page is still `text/html`.
            path: $file->key,
            contentType: $entry['content_type'],
            etag: $etag,
            /*
             * 🛑 §8.20.1's `noindex`, and §8.11.6 already says it in the
             * other direction: "serving aliases and preview hosts MUST emit
             * `Disallow: /` and `X-Robots-Tag: noindex`". A preview version
             * is never indexable whatever its mount's `mode` column says.
             *
             * Usually that column already says so: `is_indexable` is derived
             * from `mode = 'canonical'` and `domain_mounts_canonical_unique`
             * allows one canonical mount per project, so a preview mount is
             * a serving mount. This is the case it catches anyway — a project
             * whose *first* mount is a preview takes canonical and would be
             * indexable, which is one ordering away from being true.
             */
            indexable: $mount->isIndexable && ! $version->isPreview(),
            frameAncestors: $mount->project->frameAncestors,
            policy: $this->apiReferencePolicy($file->key, $buildId, $mount),
        ) + [
            RejectNonCanonicalPath::RESOLVER_HEADER => $route->matchedRule,
        ];

        if ($encoding !== null) {
            $headers['Content-Encoding'] = $encoding;
        }

        /*
         * 🛑 §8.11.9's `rel=canonical` and §8.11.6's `hreflang`, in one
         * `Link` header because RFC 8288 makes it one field.
         *
         * Both are headers rather than DOM edits for the same reason:
         * nothing rewrites documentation on the serving path (§4.3/6,
         * §8.9.8). And both exist to answer the same question for a crawler
         * — §8.10.2 makes **every** verified domain answer 200 rather than
         * redirect, which is what makes G6 real, and the only thing then
         * keeping N hostnames from looking like N copies of a site is this
         * header.
         */
        $links = array_filter([
            $this->canonicalLink($mount, $version, $route->remainder, $file->key),
            /*
             * 🛑 RM-242: the alternates are named to whoever this response
             * reaches. A publicly cacheable page reaches everybody, so it may
             * name only what an anonymous reader may open.
             */
            Hreflang::header($this->alternatesFor(
                $mount,
                $version,
                $route->remainder,
                $file->key,
                $directives->public ? null : $reader->context,
            )),
        ], is_string(...));

        if ($links !== []) {
            $headers['Link'] = implode(', ', $links);
        }

        return self::withCookies($this->handoff->respond($storageKey, $headers), $issued);
    }

    /**
     * Attach §12.4's cookies to a response.
     *
     * 🛑 A helper rather than two call sites, because the 200 and the 304 must
     * carry the same `Set-Cookie` headers and the one that gets forgotten is
     * always the 304 — it is the exit nobody tests by hand.
     *
     * @param  list<Cookie>  $cookies
     */
    private static function withCookies(Response $response, array $cookies): Response
    {
        foreach ($cookies as $cookie) {
            $response->headers->setCookie($cookie);
        }

        return $response;
    }

    /**
     * 🛑 §8.11.9: "`rel=canonical` MUST be emitted as an HTTP `Link` header …
     * For N domains serving identical content, canonical MUST always point at
     * the project's canonical mount."
     *
     * Emitted on HTML only. A stylesheet has no canonical URL, and annotating
     * one would be noise on every asset of every page.
     *
     * Returns null when the project has no canonical mount or that mount's
     * host cannot serve: §8.10.3 puts exactly one canonical mount behind a
     * unique index, and a canonical link pointing at a host that serves
     * nothing is worse than none — a crawler drops the page that does work in
     * favour of one that does not.
     */
    private function canonicalLink(
        SnapshotMount $mount,
        SnapshotVersion $version,
        string $within,
        string $resolvedKey,
    ): ?string {
        if (! str_ends_with($resolvedKey, '.html')) {
            return null;
        }

        $location = $this->canonical->for($mount->project->id, $mount->project->routingEpoch);

        if ($location === null) {
            return null;
        }

        $url = $location->origin.VersionUrl::document(
            $location->mountFor($mount->project),
            $mount->versioningScheme(),
            $version,
            $within,
        );

        return '<'.$url.'>; rel="canonical"';
    }

    /**
     * §8.11.6's alternate set for the document being served.
     *
     * 🛑 **Gated three ways, and each gate is a cost argument.** Most
     * projects have one language, so the common path must not pay for this
     * at all: a project whose scheme carries no language in the URL has no
     * alternates by construction; a version with no `translation_group_id`
     * is not a translation of anything (§8.6.12); and a stylesheet is not a
     * page. Only past all three does this read a sibling's file manifest —
     * one cached read per language, on an HTML response.
     *
     * @param  ReaderContext|null  $audience  who the response reaches: null
     *                                        for a publicly cacheable one
     * @return list<array{hreflang: string, href: string}>
     */
    private function alternatesFor(
        SnapshotMount $mount,
        SnapshotVersion $version,
        string $within,
        string $resolvedKey,
        ?ReaderContext $audience,
    ): array {
        if ($mount->versioningScheme() !== 'lang_and_version' || $version->translationGroupId === null) {
            return [];
        }

        if (! str_ends_with($resolvedKey, '.html')) {
            return [];
        }

        $location = $this->canonical->for($mount->project->id, $mount->project->routingEpoch);

        if ($location === null) {
            // §8.10.3's canonical mount is gone or cannot serve. An alternate
            // set anchored on a host that serves nothing is worse than none.
            return [];
        }

        return Hreflang::alternates(
            $this->translations->pagesFor(
                $mount->project,
                $version,
                $within,
                $location,
                $this->siblingsReadableBy($mount, $audience),
            ),
            $location->origin,
            $mount->project->defaultVersion()?->language,
        );
    }

    /**
     * 🛑 §8.6.13's banner for a page that exists in another language.
     *
     * Returns null when there is nothing to say — an ungrouped version, a
     * page that exists nowhere, or a project with one language — and the
     * caller then answers with the ordinary cheap 404. The banner is for the
     * case where a fallback would have been *tempting*, which is exactly the
     * case §8.6.13 forbids.
     *
     * 🛑 It offers only the translations this reader may open (RM-242). The
     * response is `private, no-store` ({@see self::refuseUntranslated()}), so
     * the reader is the audience; a translation they may not open is one
     * they are not told exists, and with none left the 404 is the plain one.
     */
    private function untranslatedNotice(
        SnapshotMount $mount,
        SnapshotVersion $version,
        string $within,
        ReaderContext $reader,
    ): ?TranslationNotice {
        if ($mount->versioningScheme() !== 'lang_and_version' || $version->translationGroupId === null) {
            return null;
        }

        $location = $this->canonical->for($mount->project->id, $mount->project->routingEpoch);

        if ($location === null) {
            return null;
        }

        $elsewhere = [];

        foreach ($this->translations->pagesFor(
            $mount->project,
            $version,
            $within,
            $location,
            $this->siblingsReadableBy($mount, $reader),
        ) as $page) {
            if ($page['language'] === $version->language) {
                /*
                 * The page exists in the language being served, yet the file
                 * lookup missed. That is a disagreement between two readings
                 * of one manifest, not a translation gap, and reporting it as
                 * one would hide it — so this falls through to the plain 404.
                 */
                return null;
            }

            $elsewhere[] = ['language' => $page['language'], 'href' => $location->origin.$page['path']];
        }

        return $elsewhere === []
            ? null
            : new TranslationNotice(TranslationNotice::PAGE_UNTRANSLATED, $version->language, $elsewhere);
    }

    /**
     * 🛑 Which of a page's translations a response may name (RM-242, §8.2.2).
     *
     * Each is decided as the request for its URL will be: by the gate, at the
     * same path, with that version's component ceiling. A null audience is
     * the anonymous reader, which is the only honest question for a publicly
     * cacheable response — the same bytes reach every reader and every cache,
     * so a sibling only a member may open is one the public was just told
     * exists. A preview is never named to that audience either, for the
     * reason {@see PublicExistence} gives.
     *
     * @return \Closure(SnapshotVersion, string): bool
     */
    private function siblingsReadableBy(SnapshotMount $mount, ?ReaderContext $audience): \Closure
    {
        return fn (SnapshotVersion $sibling, string $within): bool => ($audience !== null || ! $sibling->isPreview())
            && ($this->gate->mayReadEach(
                mount: $mount,
                version: $sibling,
                language: $sibling->language,
                paths: [$within],
                surface: AccessSurface::Proxy,
                componentCeiling: fn (string $path): ComponentCeiling => $this->manifests->ceilingForPath(
                    $sibling->publishedManifestId,
                    $path,
                ),
                reader: $audience,
            )[$within] ?? false);
    }

    /**
     * 🛑 §8.23.5's own policy when the file is an API reference page, or null
     * for the documentation default.
     *
     * Decided from the build's reference rows (cached, immutable with the
     * build) and the project's settings, never from the bytes: nothing on the
     * serving path reads documentation (§4.3/6). `connect-src` gains exactly
     * the reference's "Try it out" origins, which are server-side state the
     * document cannot set (§8.23.7).
     */
    private function apiReferencePolicy(string $key, string $buildId, SnapshotMount $mount): ?string
    {
        // The resolved manifest path, `html/<path within the build>`.
        if (! str_starts_with($key, 'html/')) {
            return null;
        }

        $pages = app(ApiReferencePages::class);
        $name = $pages->referenceAt($buildId, substr($key, strlen('html/')));

        if ($name === null) {
            return null;
        }

        $settings = app(ApiReferenceSettings::class)->resolve(
            $mount->project->id,
            $pages->forBuild($buildId)['component_id'],
            $name,
        );

        return DocumentationPolicy::forApiReference($mount->project->frameAncestors, $settings['try_it_out_origins']);
    }

    /**
     * §8.9.11's type and disposition, plus the headers that are always on.
     *
     * @return array<string, string>
     */
    private function contentHeaders(
        string $path,
        string $contentType,
        string $etag,
        bool $indexable,
        string $frameAncestors,
        ?string $policy = null,
    ): array {
        $headers = [
            'Content-Type' => $contentType,

            /*
             * 🛑 §8.14.15's documentation CSP, carrying §8.14.16's per-project
             * `frame-ancestors`: the chrome is in the DOM, and §8.15.5's
             * clickjacking argument is what `frame-ancestors` defends.
             *
             * 🛑 On EVERY served file, not only on HTML. An asset reachable in
             * a frame is a reader's session reachable in a frame, and a reader
             * cannot tell which URL an attacker chose to embed. The header is
             * already in {@see \App\Serving\ArtifactHandoff}'s preserved and
             * nginx-re-emitted lists, so both edge drivers carry it.
             *
             * See {@see DocumentationPolicy} for why the default policy is
             * three directives and why `sandbox` is never one of them.
             */
            DocumentationPolicy::HEADER => $policy ?? DocumentationPolicy::for($frameAncestors),

            /*
             * 🛑 §8.9.11: "`X-Content-Type-Options: nosniff` **always**". Not
             * conditional on the type being known, because the risk is the
             * browser disagreeing with a type that IS known — an image served
             * as `image/png` whose bytes begin with `<script>` is the case
             * sniffing was invented for and `nosniff` is what refuses it.
             */
            'X-Content-Type-Options' => 'nosniff',
            'ETag' => $etag,
        ];

        /*
         * §8.9.11: "`Content-Disposition: attachment` for anything unknown."
         * `nosniff` stops a browser guessing a type; `attachment` stops it
         * rendering what it was told is opaque bytes. Either alone leaves a
         * case open, which is why §8.9.11 asks for both.
         */
        $headers['Content-Disposition'] = ContentTypes::isKnownPath($path) ? 'inline' : 'attachment';

        /*
         * §8.10.2: `is_indexable` is derived from `mode = 'canonical'`, so a
         * serving alias is `noindex` and the canonical mount is not. Emitted
         * from the mount's own column rather than recomputed, so the header and
         * the database cannot disagree.
         */
        if (! $indexable) {
            $headers['X-Robots-Tag'] = 'noindex';
        }

        return $headers;
    }

    /**
     * Whether `If-None-Match` matches, per RFC 9110's weak comparison rules.
     *
     * 🛑 Compared against the whole header rather than parsed loosely: a client
     * may send several ETags, and `*` means "any representation". Getting this
     * wrong in the permissive direction serves a 304 for content the reader does
     * not have — a blank page they cannot refresh away.
     */
    private function matchesEtag(Request $request, string $etag): bool
    {
        $header = $request->headers->get('If-None-Match');

        if (! is_string($header) || $header === '') {
            return false;
        }

        if (trim($header) === '*') {
            return true;
        }

        foreach (explode(',', $header) as $candidate) {
            $candidate = trim($candidate);

            // A weak validator is `W/"..."`. Our ETags are strong, so a weak
            // one from a client is compared on its opaque part.
            if (str_starts_with($candidate, 'W/')) {
                $candidate = substr($candidate, 2);
            }

            if ($candidate === $etag) {
                return true;
            }
        }

        return false;
    }

    /** §8.9.7's 302. Never cached: the target depends on a pointer that moves. */
    /**
     * 🛑 §10.5's `mode='redirect'`: §8.11.1's host canonicalisation, a 301 to
     * the project's canonical mount with the path and query kept (RM-120
     * B-81).
     *
     * Before authorisation, because §8.11.1's fixed order puts host
     * canonicalisation third, ahead of resolution and authorisation; and that
     * is safe here for the reason the order is: the answer is the same for
     * every path on the hostname — a page that exists, one that does not and
     * a private one all get the same 301 to the same host — so it says
     * nothing about what is behind it. The target then applies its own
     * access decision.
     *
     * Null, and the concealed 404 the resolver's rejection already means, when
     * the project has no canonical mount any more: a redirect to nowhere is
     * worse than the 404, and {@see Domains::mount()} refuses to
     * create one.
     */
    private function hostRedirect(Request $request, RoutingSnapshot $snapshot, string $path): ?Response
    {
        $match = $snapshot->matchFor($path);

        if ($match === null || $match->mount->mode !== 'redirect') {
            return null;
        }

        $project = $match->mount->project;
        $location = $this->canonical->for($project->id, $project->routingEpoch);

        if ($location === null) {
            return null;
        }

        $prefix = trim($location->pathPrefix, '/');
        $target = $location->origin.'/'.($prefix === '' ? '' : $prefix.'/').ltrim($match->remainder, '/');
        $query = $request->getQueryString();

        return $this->redirect(
            $query === null || $query === '' ? $target : $target.'?'.$query,
            'mount.redirect_mode',
            301,
        );
    }

    private function redirect(string $to, string $rule, int $status = 302): Response
    {
        return response('', $status, [
            'Location' => HeaderValue::of($to),
            RejectNonCanonicalPath::RESOLVER_HEADER => $rule,

            /*
             * 🛑 `no-store`, not a short max-age. The empty-path redirect points
             * at the default version, and §8.6.14 lets an operator or an
             * automation rule re-point it. A cached redirect would send readers
             * to a version that is no longer default for as long as the cache
             * lived — and §9.3's DDoS runbook names the uncached-302 pattern,
             * so this is a deliberate trade recorded in both directions.
             */
            'Cache-Control' => 'private, no-store',
            'CDN-Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * 🛑 The resolver's own redirects — §8.9.7's empty path and slash form,
     * §8.6.6's renamed slug, §8.6.10's `/page/` — authorised before they are
     * emitted (S2-08, §8.11.1).
     *
     * §8.11.1's fixed order puts "implicit redirects" **after**
     * authorisation, and this controller used to emit them before it,
     * straight from the route. A redirect's `Location` names its target, so
     * `GET /` on a private project's host answered `302 /en/<default>/`
     * where an unknown host answered 404 — the project's existence and its
     * default version's slug, given to anybody. A renamed private version's
     * old slug gave away the new one, and `/en/<private>` without its slash
     * confirmed the slug by redirecting to it.
     *
     * So the target goes back through the one {@see Resolver} (§4.3/7) —
     * every target the resolver builds is a path on this host, which is what
     * makes that possible — and through the one gate (§12.3), exactly as a
     * request for the target would. A refusal is the refusal that request
     * would get; an allow is the redirect, unchanged.
     *
     * 🛑 **Not for a target whose existence is already public**, and that is
     * a cost argument rather than a shortcut around §8.12.14: the redirect
     * then discloses nothing the project index and the sitemap do not, the
     * target request is still decided when it arrives, and the empty path of
     * every public project is the hottest uncacheable path there is — the
     * redirect is `no-store` because the default pointer moves — so a
     * decision and a §20.3 row on it would be paid by every visitor for no
     * information withheld.
     */
    private function implicitRedirect(Request $request, RoutingSnapshot $snapshot, RouteOutcome $route): Response
    {
        $to = (string) $route->redirectTo;
        $target = $this->resolver->resolveRoute($snapshot, $to);

        $mount = $target->mount;
        $version = $target->version;

        if ($target->kind !== RouteKind::Resolved || $mount === null || $version === null) {
            /*
             * A redirect to somewhere that does not resolve would end in a 404
             * one request later. Answering it now, concealed, is the same
             * outcome and cannot be the one place a target is named unchecked.
             */
            return $this->conceal($request, $route->matchedRule.':redirect.target_unresolved');
        }

        if (PublicExistence::of($mount, $version)) {
            return $this->redirect($to, $route->matchedRule);
        }

        $reader = $this->readers->establish($request, $snapshot->domainId, $mount->project, AccessSurface::Proxy);

        // §8.12.19, as for a document: see the note in __invoke().
        if ($reader->isDegraded()) {
            return DegradedResponse::for((string) $reader->degradedBinding, $route->language);
        }

        $decision = $this->gate->authorise(
            mount: $mount,
            version: $version,
            language: $target->language,
            path: $target->remainder,
            surface: AccessSurface::Proxy,
            componentCeiling: $this->manifests->ceilingForPath($version->publishedManifestId, $target->remainder),
            reader: $reader->context,
        );

        if (! $decision->allowed) {
            return $this->refuseAccess($request, $decision, $mount, $version, $route->language);
        }

        return $this->redirect($to, $route->matchedRule);
    }

    /**
     * §8.11.1's last step, then §8.11.5's chain.
     *
     * One method because they are one decision: either an unforced rule
     * catches the path, or nothing does and the chain decides what the
     * reader sees instead.
     */
    private function unforcedOrRefuse(
        Request $request,
        RedirectSet $rules,
        SnapshotMount $mount,
        string $relative,
        string $language,
        SnapshotVersion $version,
        AccessDecision $decision,
        RejectionReason $reason,
        string $rule,
        ?\Closure $buildPage = null,
    ): Response {
        $match = $this->engine->follow(
            $rules,
            $relative,
            $language,
            $version->slug,
            forced: false,
            scheme: $mount->versioningScheme(),
        );

        if ($match !== null) {
            return $this->redirect(
                $this->absoluteTarget($mount, $match->to),
                'redirect.'.$match->rule,
                $match->status,
            );
        }

        return $this->refuse($request, $reason, $rule, $mount, $version, $decision->rulePubliclyCacheable, $language, $buildPage);
    }

    /**
     * The previous build's answer for a path, inside §8.8.6's window.
     *
     * 🛑 Only where the previous manifest gives the path the SAME component
     * ceiling as the current one. The gate was asked once, with the current
     * manifest's ceiling, and one request records one decision (§20.3); serving
     * a file the old build placed under a stricter ceiling on that decision
     * would expose it. Where the ceilings differ the asset is not soft-landed
     * and the reader gets the ordinary miss.
     *
     * Only a file, never a directory redirect: a redirect into the old build's
     * layout would outlive the window in a reader's history.
     *
     * @return array{0: MountMatch, 1: FileOutcome, 2: string}|null the match, the file and its build id
     */
    private function softLanding(SnapshotVersion $version, string $remainder): ?array
    {
        $previous = $version->softLandingManifestId(now()->getTimestamp());

        if ($previous === null) {
            return null;
        }

        $current = $this->manifests->ceilingForPath($version->publishedManifestId, $remainder)->level();

        if ($this->manifests->ceilingForPath($previous, $remainder)->level() !== $current) {
            return null;
        }

        $match = $this->resolver->resolveMount($this->manifests->mounts($previous), $remainder);

        if ($match === null || $match->buildId === null) {
            return null;
        }

        $file = $this->resolver->resolveFile($this->manifests->files($match->buildId), $match);

        return $file->kind === FileKind::File ? [$match, $file, $match->buildId] : null;
    }

    /**
     * 🛑 §8.11.5's build-supplied links — "the matched mount's `404.html` →
     * the primary mount's" — as a storage key, or null for DocUp's own page.
     *
     * Each is skipped when {@see NotFoundChain::mayServeBuildPage()} says
     * its root-absolute references would resolve somewhere else, which is
     * ADR 0003's whole point. The default version's page, the chain's next
     * link, is not consulted yet: it needs a second version's manifest on
     * the 404 path, and §9.3.5 makes that the path a flood receives.
     *
     * 🛑 The primary mount's page only when its ceiling is `public`. The
     * gate checked the ceiling of the mount that MATCHED this path (§8.7.7);
     * the primary may be stricter, and its 404 page is its content.
     *
     * Reads only the version manifest already in hand and the build's file
     * manifest, both cached: no query.
     *
     * @param  list<array{mount_path: string, build_id: string|null, is_primary: bool, min_access: string, notfound_root_absolute?: bool|null}>  $mounts
     */
    private function buildNotFoundPage(SnapshotMount $mount, array $mounts, ?MountMatch $match): ?string
    {
        $candidates = [];

        foreach ($mounts as $entry) {
            if ($match !== null && $entry['mount_path'] === $match->mountPath) {
                array_unshift($candidates, $entry);
            } elseif ($entry['is_primary'] && $entry['min_access'] === AccessLevel::Public->value) {
                $candidates[] = $entry;
            }
        }

        foreach ($candidates as $entry) {
            $buildId = $entry['build_id'];

            if ($buildId === null
                || ! NotFoundChain::mayServeBuildPage($mount->pathPrefix, $entry['mount_path'], $entry['notfound_root_absolute'] ?? null)
                || ! isset($this->manifests->files($buildId)[ArtifactIngestor::NOTFOUND_PAGE])) {
                continue;
            }

            return $this->manifests->storageKeyFor($buildId, ArtifactIngestor::NOTFOUND_PAGE);
        }

        return null;
    }

    /**
     * A rule's root-relative target, put back into the mount's URL space.
     *
     * {@see VersionUrl::within()} is what took the prefixes off, so this
     * is its inverse and they move together.
     */
    private function absoluteTarget(SnapshotMount $mount, string $target): string
    {
        if (RedirectTarget::isAbsolute($target)) {
            return $target;
        }

        return VersionUrl::shed($mount).$target;
    }

    /**
     * A refusal, as cheaply as possible — and, since §8.11.8, one the edge
     * may keep.
     *
     * 🛑 **Edge-cacheable where it is safe, and `private, no-store` where it
     * is not.** §8.11.8 wants a 404 the edge can absorb; §9.3.2 forbids a
     * public directive on anything private. Those are not in tension for a
     * genuine absence and are in direct conflict for a 404 that §12 is
     * using to hide something, so the choice is delegated to
     * {@see CachePolicy::forAbsence()} — the one place §9.3.2's
     * architecture test permits a public decision to be made.
     *
     * 🛑 **And a 404 names its reason only inside a scope whose existence is
     * public** (S2-08). Anywhere else the absence is the concealed refusal
     * ({@see self::conceal()}), because the reason would be the one header a
     * refusal of the same name does not carry. The rule's own cacheability
     * is passed in rather than assumed: a page missing from a members-only
     * corner of a public version was edge-cached for every later reader,
     * which answered an anonymous probe there with a 404 where an existing
     * page answers 401.
     *
     * 🛑 Still no body for anything but a document request. §9.3.5 names
     * "404 bursts" as a rate-limited class, so this is the response a flood
     * receives and it has to stay the cheapest thing the application can
     * produce. §8.11.5's branded page is bytes from a constant, which is
     * cheap; a rendered page with a layout and translations would not be.
     *
     * @param  bool  $rulePubliclyCacheable  §9.3.2's third input, from the
     *                                       decision that admitted the reader
     * @param  (\Closure(): ?string)|null  $buildPage  §8.11.5's build-supplied
     *                                                 links, asked only when the
     *                                                 answer is a public 404
     */
    private function refuse(
        Request $request,
        RejectionReason $reason,
        string $rule,
        ?SnapshotMount $mount = null,
        ?SnapshotVersion $version = null,
        bool $rulePubliclyCacheable = false,
        ?string $language = null,
        ?\Closure $buildPage = null,
    ): Response {
        /*
         * 🛑 §8.17.7's "404/`Referer` broken-link reports", recorded here
         * because here is where a 404 actually happens.
         *
         * The browser was the obvious place and it is wrong three times over —
         * `App\Analytics\AnalyticsContract` sets out why. What matters at this
         * call site is the cost: §9.3.5 names 404 bursts as a rate-limited abuse
         * class, so this must add no query. It adds none. The switch rides in
         * the routing snapshot ({@see \App\Serving\SnapshotProject::$brokenLinkReportsEnabled}),
         * and a project with the feature off — which is every project on a
         * fresh install — costs one boolean read and returns before anything
         * touches the database.
         *
         * 🛑 Here and NOT in {@see self::deny()}. A refusal under §12 is not a
         * broken link: the path exists, the reader may not see it, and
         * recording it would fill the operator's broken-link list with their
         * own private pages. The two methods look alike and mean opposite
         * things, which is exactly why this comment is at the one that is
         * correct.
         */
        if ($mount instanceof SnapshotMount && $reason->status() === 404) {
            try {
                $this->analytics->brokenLink(
                    $request,
                    AnalyticsTarget::fromSnapshot($mount->project),
                    RejectNonCanonicalPath::rawPath($request),
                    $request->headers->get('referer'),
                );
            } catch (\Throwable $e) {
                /*
                 * 🛑 Reported, never raised. A 404 that becomes a 500 because
                 * a rollup table was locked, full or mid-migration would be an
                 * observability feature taking away the response it exists to
                 * observe.
                 *
                 * This comment used to call itself "the only place in §8.17
                 * where measurement sits on the path of a reader's answer".
                 * That was false when written: the search path records the
                 * query before returning results too, and it was NOT guarded -
                 * review found it. An invariant asserted in a comment at one
                 * of its two sites is how the second one gets written without
                 * it, so the sites now name each other.
                 *
                 * Reported and not a silent swallow: the failure is counted
                 * on `/metrics` and logged (throttled, so a locked rollup
                 * table does not write a line per 404), so an operator whose
                 * broken-link list stopped filling can find out why (RM-238).
                 * The beacon endpoint deliberately does NOT do this — there a
                 * failure costs a 204 nobody reads, and hiding it would hide
                 * the bug.
                 */
                SwallowedErrors::report(SwallowSite::AnalyticsBrokenLink, $e);
            }
        }

        if ($reason->status() === 404 && ! PublicExistence::of($mount, $version)) {
            return $this->conceal($request, $rule.':'.$reason->value);
        }

        $directives = CachePolicy::forAbsence(
            projectIsPublic: $mount === null ? null : $mount->project->visibility === 'public',
            versionIsPublic: $version === null ? null : $version->visibility === 'public' && ! $version->isPreview(),
            rulePubliclyCacheable: $rulePubliclyCacheable,
        );

        $headers = [
            RejectNonCanonicalPath::RESOLVER_HEADER => $rule.':'.$reason->value,
            'X-Content-Type-Options' => 'nosniff',
            ...$directives->headers(),
        ];

        if ($reason->status() !== 404) {
            return response('', $reason->status(), $headers);
        }

        /*
         * 🛑 §8.11.5's last link, and ADR 0003's reason for skipping the
         * one before it. A build's own `404.html` is served only when the
         * ingestor saw no root-absolute references in it, or when this
         * mount is at the origin root where those references resolve —
         * otherwise the reader gets DocUp's page rather than a
         * stylesheet-less copy of the project's.
         *
         * The build page is handed off like any artifact — its bytes are
         * documentation (§4.3/2) — with the miss's 404 kept by the edge
         * (ADR 0014, RM-49 B-60). Only here, inside a scope whose
         * existence is public: anywhere else the absence was concealed
         * above, and a project's own page would name the project.
         */
        $page = $buildPage instanceof \Closure ? $buildPage() : null;

        if (is_string($page)) {
            return $this->handoff->respondNotFound($page, [
                ...$headers,
                'Content-Type' => 'text/html; charset=utf-8',
            ]);
        }

        /*
         * In the documentation's language (§9.5.3, RM-20 D1-06):
         * the route resolved, so the language is the version's own. With the
         * theme's own 404 heading and body (§8.14.7, RM-57 D1-05),
         * and only here, for the reason the build's page is only here: this
         * scope's existence is public, and a tenant's text names the tenant.
         */
        $custom = $mount instanceof SnapshotMount
            ? NotFoundChain::tenantContent($mount->project->organisationId, $mount->project->id, $version?->id)
            : null;

        return response(NotFoundChain::builtIn($language, $custom), 404, [
            ...$headers,
            'Content-Type' => 'text/html; charset=utf-8',
        ]);
    }

    /**
     * 🛑 §8.12.23's refusal, with the status the decision already chose.
     *
     * > "The denial outcome is decided by the request's **authorisation
     * > state**, never by its `Accept` or `Sec-Fetch-*` headers; those choose
     * > only the *representation* of an already-decided outcome (§8.12.24)."
     *
     * So this method chooses no status. {@see AccessDecision::$status} is
     * already 404, 403, 401 or 503 and this is where that number becomes a
     * response — which is the whole reason the status lives on the decision
     * rather than being computed by each of the four surfaces.
     *
     * 🛑 **Private cache directives, always.** §9.3.2 and the §17 exit
     * criterion both: a refusal about something private "carries private cache
     * directives on both axes with no cache tag".
     * {@see CachePolicy::forAbsence()} already makes that decision from the
     * project and version, and the third argument is the decision's — a 404
     * that §12 used to hide something is never publicly cacheable, however
     * cacheable an ordinary 404 is (§8.11.8).
     *
     * 🛑 **A 404 about something whose existence is private is concealed,
     * for every reader** (S2-08). It is the answer an unknown slug gets, and
     * it has to be that answer exactly — no `access.` rule, no decision
     * header — or the difference is the disclosure. Authenticated readers
     * are included because the project's `deny_status` of 404 is the
     * operator saying "tell them nothing"; an operator who wants refused
     * members told chooses 403 (§8.12.23), and a 403, a 401 challenge or a
     * 503 is rendered below as before. Where existence is public a member's
     * 404 keeps its reason: the version is in the index, and an anonymous
     * reader is offered a challenge there anyway.
     */
    private function refuseAccess(
        Request $request,
        AccessDecision $decision,
        SnapshotMount $mount,
        SnapshotVersion $version,
        ?string $language = null,
    ): Response {
        if ($decision->status === 404 && ! PublicExistence::of($mount, $version)) {
            return $this->conceal($request, 'access.'.$decision->reason->value);
        }

        $directives = CachePolicy::forAbsence(
            projectIsPublic: $mount->project->visibility === 'public',
            /*
             * §8.20.1's `no-store` covers a preview's refusals too, not only
             * its content. An ordinary 404 is edge-cacheable for sixty
             * seconds (§8.11.8), and sixty seconds of cached "no such page"
             * on a preview is a cache telling anyone watching which paths a
             * pull request has not added yet. Cheap to exclude, so excluded.
             */
            versionIsPublic: $version->visibility === 'public' && ! $version->isPreview(),
            rulePubliclyCacheable: $decision->rulePubliclyCacheable,
        );

        $headers = [
            RejectNonCanonicalPath::RESOLVER_HEADER => 'access.'.$decision->reason->value,
            'X-Content-Type-Options' => 'nosniff',
            ...$directives->headers(),
            ...ReaderGate::headers($decision),
        ];

        /*
         * 🛑 An **empty** body for everything that is not a plain 404.
         *
         * §8.12.24: "Where §8.12.23 does **not** permit a challenge, both
         * client classes receive the same `deny_status` and the same empty
         * body." A 401 and a 403 therefore carry nothing — and the branded 404
         * page is served only where the answer is indistinguishable from
         * absence, which is the one case where a page is not a disclosure.
         */
        if ($decision->status === 401) {
            return $this->challenge($request, $headers, $language);
        }

        /*
         * 🛑 AMENDED (2026-12-12, RM-20 D1-06): a 403 carries a
         * page, and it is the **same** page for every client class. §9.5.3
         * requires a reader-facing 403 in the documentation's language, and
         * §8.12.24's "the same `deny_status` and the same empty body" exists
         * so that a refusal cannot be shopped for by header — which a body
         * chosen by nothing but the URL's language still guarantees. The
         * amendment is recorded at §8.12.24.
         */
        if ($decision->status === 403) {
            return response(ReaderPages::forbidden($language), 403, [
                ...$headers,
                'Content-Type' => 'text/html; charset=utf-8',
            ]);
        }

        if ($decision->status !== 404) {
            return response('', $decision->status, $headers);
        }

        return response(NotFoundChain::builtIn($language), 404, [
            ...$headers,
            'Content-Type' => 'text/html; charset=utf-8',
        ]);
    }

    /**
     * 🛑 §8.12.23's 401, in the representation the client can use (RM-25
     * O-04).
     *
     * The status and `WWW-Authenticate` are already decided and identical for
     * every client — `DogfoodServedTest` fails if either varies by header.
     * What varies is only the body, which §8.12.23 allows ("those choose only
     * the *representation*"): an interactive browser gets a page with a link
     * to sign in, and anything else gets §8.12.24's problem document. Before
     * this the body was empty, so a browser reader saw a blank page with no
     * way in.
     *
     * 🛑 A link, not a form. The credential page is on the dashboard host
     * (§8.14.12), reached through `/_/auth/start`, which picks the leg — OIDC,
     * SAML, LDAP, password or the member handoff — from the project's
     * bindings.
     *
     * `Vary` gains `Accept` and `Sec-Fetch-Mode` because the body now depends
     * on them; the response is private on both axes already, so this costs
     * no cache anything.
     *
     * @param  array<string, string>  $headers
     */
    private function challenge(Request $request, array $headers, ?string $language): Response
    {
        $returnPath = RejectNonCanonicalPath::rawPath($request);
        $vary = trim(($headers['Vary'] ?? '').', Accept, Sec-Fetch-Mode', ', ');

        if (ReaderPages::interactive($request->headers->get('Sec-Fetch-Mode'), $request->headers->get('Accept'))) {
            return response(ReaderPages::signIn($language, $returnPath), 401, [
                ...$headers,
                'Vary' => $vary,
                'Content-Type' => 'text/html; charset=utf-8',
            ]);
        }

        return response(ReaderPages::problem(401, $returnPath), 401, [
            ...$headers,
            'Vary' => $vary,
            'Content-Type' => 'application/problem+json',
        ]);
    }

    /**
     * 🛑 The one 404 that says nothing (S2-08, §8.2.2, §8.2.7, §8.12.23).
     *
     * Every refusal of something whose existence is not public ends here —
     * an unknown host, an unknown version or language slug, an unpublished
     * version, a private project or version refused to its reader — and gets
     * the same status, the same headers with the same values, the same cache
     * class and the same bytes. That sameness is the whole requirement, so
     * the response takes **nothing** from its cause: no host, no slug, no
     * rule, no reason, no decision. {@see NotFoundChain::HEADER_RULE} in the
     * resolver header says only that DocUp's chain answered rather than the
     * edge, which is true of all of them.
     *
     * 🛑 **Private on both axes** ({@see CachePolicy::forConcealment()}),
     * because half of what this answers is a refusal and §9.3.2 forbids a
     * refusal about something private a public directive. The absences take
     * the refusal's class, not the other way round.
     *
     * The reason goes to the server log instead, at `debug`: §9.3.5 makes a
     * 404 flood a named abuse class, and a line per 404 at a level production
     * keeps would turn that flood into a disk-filling one. Monolog drops a
     * record below its handlers' level before formatting it, so this costs
     * next to nothing until an operator asks for it; the request id
     * `AssignRequestId` puts on every private response — and so on this one —
     * is what ties a reader's report to the line. §20.3's log and §8.12.25's
     * simulator carry the access reasons regardless of the log level.
     *
     * @param  string  $reason  `<rule>:<reason>`, for the log only
     */
    private function conceal(Request $request, string $reason): Response
    {
        Log::debug('docup.serving.concealed', [
            'host' => $request->getHost(),
            'path' => RejectNonCanonicalPath::rawPath($request),
            'reason' => $reason,
        ]);

        /*
         * 🛑 The language comes from the path the reader typed, never from
         * what was resolved (§9.5.3 without S2-08's leak): a private project
         * and an unknown slug at the same path get the same bytes.
         */
        return response(NotFoundChain::builtIn(ReaderPages::languageOfPath(RejectNonCanonicalPath::rawPath($request))), 404, [
            RejectNonCanonicalPath::RESOLVER_HEADER => NotFoundChain::HEADER_RULE,
            'X-Content-Type-Options' => 'nosniff',
            'Content-Type' => 'text/html; charset=utf-8',
            ...CachePolicy::forConcealment()->headers(),
        ]);
    }

    /**
     * 🛑 §8.6.13: "404 plus a notification banner, never a silent fallback".
     *
     * Still a 404 — the status is the requirement and the banner is the
     * courtesy. The body is the one exception to {@see self::refuse()}'s
     * empty-body rule and it is a few hundred static bytes, because a reader
     * who followed a link into an untranslated page otherwise sees a blank
     * page and has no way to learn that the English one exists.
     *
     * 🛑 **No `Vary: Accept-Language`.** §8.6.13 is explicit that locale
     * negotiation is URL-only, and the header "would destroy edge
     * cacheability" — the language came from the path, so the response does
     * not vary on anything the reader sent.
     */
    private function refuseUntranslated(TranslationNotice $notice, string $rule): Response
    {
        return response($notice->body(), 404, [
            RejectNonCanonicalPath::RESOLVER_HEADER => $rule.':'.RejectionReason::FileNotFound->value,
            self::NOTICE_HEADER => $notice->header(),
            'Content-Type' => 'text/html; charset=utf-8',
            'Cache-Control' => 'private, no-store',
            'CDN-Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
