<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

use App\Addons\AddonsContract;
use App\Analytics\AnalyticsContract;
use App\Artifacts\ChromeInjector;
use App\Artifacts\OpenApi\ReferencePages;
use App\Auth\Providers\TestLogins\EdgeTestLogin;
use App\Http\Controllers\Installation\DisallowCrawlingController;
use App\Http\Controllers\Installation\IndexController;
use App\Http\Controllers\Installation\IndexRobotsController;
use App\Http\Controllers\Installation\IndexSitemapController;
use App\Http\Controllers\Installation\SecurityTxtController;
use App\Http\Controllers\Readers\AuthCallbackController;
use App\Http\Controllers\Readers\AuthStartController;
use App\Http\Controllers\Readers\EdgeTestLoginController;
use App\Http\Controllers\Readers\LogoutController;
use App\Http\Controllers\Readers\SharePasswordController;
use App\Http\Controllers\Serving\AddonsController;
use App\Http\Controllers\Serving\AnalyticsBeaconController;
use App\Http\Controllers\Serving\ChromeLoaderController;
use App\Http\Controllers\Serving\CompositionController;
use App\Http\Controllers\Serving\CrossReferenceController;
use App\Http\Controllers\Serving\DocumentController;
use App\Http\Controllers\Serving\DownloadController;
use App\Http\Controllers\Serving\GeneratedFileController;
use App\Http\Controllers\Serving\MarkdownController;
use App\Http\Controllers\Serving\OpenApiLoaderController;
use App\Http\Controllers\Serving\OpenApiRendererController;
use App\Http\Controllers\Serving\ProvenanceController;
use App\Http\Controllers\Serving\SearchController;
use App\Http\Controllers\Serving\TdmRepController;
use App\Http\Middleware\ApplyTransportSecurity;
use App\Http\Middleware\ConvertShareLink;
use App\Http\Middleware\PenaltyBoxLimiter;
use App\Http\Middleware\RecordServingMetrics;
use App\Http\Middleware\RejectNonCanonicalPath;
use App\Http\Middleware\TrustEdgeProxies;
use App\Search\SearchContract;
use App\Serving\OfflineFormat;
use Illuminate\Support\Facades\Route;

/*
|------------------------------------------------------------------------------
| The documentation origin (SPEC 8.9)
|------------------------------------------------------------------------------
| 🛑 A separate route file and a separate middleware group, because SPEC 8.1.4
| puts documentation on its own registrable domain: "Built documentation is
| attacker-controlled HTML and JavaScript; on a shared registrable domain it can
| toss cookies at the dashboard, Clear-Site-Data spans tenants, and Laravel's
| TrustHosts default trusts subdomains of APP_URL."
|
| So nothing from the `web` group applies here. No session, no CSRF token, no
| Inertia, no cookies at all — a reader of public documentation has no identity,
| and a cookie on this origin would be one the documentation's own JavaScript
| could read.
|
| 🛑 RejectNonCanonicalPath is FIRST in every group in this file, the two bare
| apexes' included, and no route middleware may precede it. SPEC 8.9.6: the
| rejection happens "before any cache lookup or resolution", and "its position in
| the pipeline is the whole of its value".
|
| The real order, stated in full because this note once claimed more than the
| groups did. Before the router has matched a route, the global stack runs, and
| no group can reorder it: Inertia's EnsureDeferredCallbacksRun, which its
| provider prepends, DocUp's AssignRequestId, RefuseOversizedWebhook,
| RefuseOversizedMcpRequest and RedirectForwardedPlaintext, then Laravel's
| ValidatePathEncoding, InvokeDeferredCallbacks, TrustProxies, HandleCors,
| PreventRequestsDuringMaintenance, ValidatePostSize, TrimStrings and
| ConvertEmptyStringsToNull, and last Inertia's EnsureGetOnRedirect, which
| turns a redirect after PUT, PATCH or DELETE into a 303. None of them
| resolves anything or reads a cache keyed on the request; the two size checks
| and the redirect read only the request line, its headers and a fixed path.
| ContainmentArchitectureTest pins this list. AssignRequestId is ahead on
| purpose, so the 400 carries
| the identifier an operator searches the log for; the maintenance check reads a
| cache only when APP_MAINTENANCE_DRIVER is `cache`, and then one fixed key that
| no path can choose. Then the group's own list, with this middleware at its head.
|
| 🛑 First in the two document groups, ahead of PenaltyBoxLimiter, which reads
| the cache before its handler on a search, and on the bare apexes too (S2-17).
| Their paths look exact, and the router's match is not: it compares the path
| DECODED and with a trailing slash trimmed, so without this `/robots%2Etxt` is
| served as `/robots.txt` (corpus `path-009`).
| tests/Arch/ContainmentArchitectureTest.php pins every group's list
| in order, and tests/Feature/Serving/CanonicalPathOrderingTest.php counts the
| cache reads and queries a hostile path causes, which must be none.
|
| 🛑 **Scoped by domain, to the documentation and preview apexes only.** Not a
| fallback route, and not an unconstrained catch-all. A catch-all would answer on
| the dashboard host too, where SPEC 8.1.4's whole point is that the two origins
| stay apart; a fallback would let a custom domain reach the dashboard's own `/`
| route before anything checked whether it serves documentation at all.
|
| Custom domains have a group of their own, at the end of this file (SPEC 8.10).
*/

$apexes = array_values(array_filter([
    config('docup.origins.docs'),
    config('docup.origins.preview'),
], static fn (mixed $apex): bool => is_string($apex) && $apex !== ''));

/*
|------------------------------------------------------------------------------
| §8.12.10's per-origin reader session
|------------------------------------------------------------------------------
| 🛑 **One closure, registered into all three groups below**, because these
| four endpoints must answer identically on a default subdomain, a preview host
| and a custom domain — and §8.12.10's whole mechanism is that a session is
| established *per origin*. An endpoint present on two of the three would make
| private documentation unreachable on the third, silently, for exactly the
| hosts an operator configured by hand.
|
| 🛑 They are **before** the catch-all for the reason the provenance route is:
| §7.3 makes `/_/` reserved and unmountable, so the resolver refuses it and a
| route declared after `/{docupPath?}` would never be reached.
|
| 🛑 **No middleware group, and no session.** The documentation origin admits
| none (see the note at the top of this file), which is exactly why §8.12.11
| refuses a framework-encrypted grant: these endpoints read and write raw
| `__Host-` cookies that the edge must be able to read too.
|
| 🛑 **And that is why TrustEdgeProxies is named in each group below.** "No
| middleware group" means nothing from `web` applies here — including
| `TrustEdgeProxies`, which `bootstrap/app.php` prepends to `web` and only to
| `web`. Without it, `$request->ip()` returns the edge container's address
| while §8.12.17's `ip_allowlist` gate reads it as the reader's, and the
| middleware's own docblock sets out the dangerous outcome: an operator
| allowlists the address from their logs and the gate is then satisfied for
| every reader on the internet. Registered on the dashboard group alone —
| where no reader request ever goes — it would leave the gate on THIS origin
| reading the edge. It is one line per group, and it belongs
| here rather than in a global list, because §8.9.4 forbids trusting
| `X-Forwarded-Host` and a global registration would hand the dashboard's host
| resolution the same header this origin must refuse.
|
| It comes straight after RejectNonCanonicalPath in each array, ahead of
| everything that reads the address, which is not cosmetic: `ConvertShareLink`
| and §8.16.10's limiter both read the address, and a middleware ordered before
| the proxy resolution reads the edge's. RejectNonCanonicalPath may precede it
| because it reads the raw request line and nothing else, and its 400 is the
| same whoever sent it.
*/
$readerRoutes = static function (string $suffix, bool $labelled): void {
    $label = '[a-z0-9]([a-z0-9-]*[a-z0-9])?';

    $constrain = static function (mixed $route) use ($labelled, $label): void {
        if ($labelled && $route instanceof Illuminate\Routing\Route) {
            /*
             * Symfony's compiler already defaults a host variable to one label,
             * so this restates the grammar rather than adding a constraint —
             * for the reason the downloads route gives about its own patterns:
             * the pair survives somebody relaxing one of them.
             */
            $route->where('docupHostLabel', $label);
        }
    };

    $constrain(Route::get('/_/auth/start', AuthStartController::class)->name('docs.auth.start'.$suffix));
    $constrain(Route::get('/_/auth/callback', AuthCallbackController::class)->name('docs.auth.callback'.$suffix));
    // §8.12.16 (RM-505): a share link's password, typed once in this browser.
    $constrain(Route::get('/_/auth/share', [SharePasswordController::class, 'create'])->name('docs.auth.share'.$suffix));
    $constrain(Route::post('/_/auth/share', [SharePasswordController::class, 'store'])->name('docs.auth.share.store'.$suffix));
    $constrain(Route::get(EdgeTestLogin::PATH, EdgeTestLoginController::class)->name('docs.auth.test-login'.$suffix));

    /*
     * 🛑 POST. A `GET` logout is triggerable by any `<img>` on any site, and
     * this origin has no CSRF token to fall back on — see
     * App\Http\Controllers\Readers\LogoutController.
     */
    $constrain(Route::post('/_/auth/logout', LogoutController::class)->name('docs.auth.logout'.$suffix));

    /*
     * 🛑 §8.15.1's chrome loader and §8.15.2's addons payload.
     *
     * Registered in this closure — and therefore on all three host shapes —
     * for the reason the reader endpoints are: every ingested HTML document
     * carries
     * `<script defer src="/_/addons/docup.js">` (SPEC 8.15.1's stable,
     * non-content-hashed path), and that tag is project- and
     * version-agnostic by requirement. So it resolves against whatever origin
     * the reader arrived on, and an endpoint present on two of the three host
     * shapes would mean chrome silently absent on the third — on a custom
     * domain, which is the shape an operator configured by hand and the one
     * nobody tests first.
     *
     * 🛑 The ORDER matters: the loader is declared before the payload. Both
     * live under `/_/addons`, and `/_/addons/docup.js` must not be read as a
     * payload request with a stray path segment.
     *
     * Both are before the catch-all for the reason every other `/_/` route
     * is: SPEC 7.3 makes the namespace reserved and unmountable, so the
     * resolver refuses it and a route declared after `/{docupPath?}` would
     * never be reached.
     */
    $constrain(Route::get(
        ChromeInjector::LOADER_PATH,
        ChromeLoaderController::class,
    )->name('docs.addons.loader'.$suffix));

    $constrain(Route::get(
        AddonsContract::PATH,
        AddonsController::class,
    )->name('docs.addons'.$suffix));

    /*
     * 🛑 §8.23.4's reference loader and §8.23.5's renderer files, on all three
     * host shapes for the chrome loader's reason: every reference page names
     * `/_/openapi/loader.js` origin-relative, so an endpoint missing from one
     * shape would be a reference that never draws on it. Before the
     * catch-all, like every `/_/` route (§7.3).
     */
    $constrain(Route::get(
        ReferencePages::LOADER_PATH,
        OpenApiLoaderController::class,
    )->name('docs.openapi.loader'.$suffix));

    $constrain(Route::get(
        '/_/openapi/{renderer}/{file}',
        OpenApiRendererController::class,
    )->where(['renderer' => '[a-z_]{1,32}', 'file' => '[a-f0-9]{16,64}\.(?:js|css)'])->name('docs.openapi.renderer'.$suffix));

    /*
     * 🛑 §8.16.10's reader search, on all three host shapes for the reason the
     * addons payload is: §8.15.8's combobox resolves it against the document's
     * **own** origin, so a reader on a custom domain must reach it there or the
     * request is cross-origin, carries no `__Host-` cookie, and is answered as
     * anonymous while the reader is signed in. An endpoint present on two
     * shapes would mean private results silently missing on the third.
     *
     * Before the catch-all, like every other `/_/` route: §7.3 makes the
     * namespace reserved and unmountable, so a route declared after
     * `/{docupPath?}` would never be reached.
     */
    $constrain(Route::get(
        SearchContract::PATH,
        SearchController::class,
    )->name('docs.search'.$suffix));

    /*
     * 🛑 §8.17's beacon, on all three host shapes for the reason the addons
     * payload and the search endpoint are: the chrome runtime resolves it
     * against the document's **own** origin. An endpoint present on two shapes
     * would mean a custom domain whose traffic was silently never measured —
     * and an operator comparing a custom domain's figures with a default
     * subdomain's would read the gap as a traffic fact.
     *
     * 🛑 POST, and not because the payload is large. A `GET` beacon is
     * triggerable by any `<img>` on any site, and this origin has no CSRF token
     * to fall back on (§8.1.4 gives it no middleware group and no session) —
     * the same argument `LogoutController` makes for its own verb. A POST is
     * not a defence against forgery here, but it does stop a page view being
     * recorded by a third party embedding a URL. The forgery defence is the
     * controller's own-origin check on `Sec-Fetch-Site` (RM-670).
     */
    $constrain(Route::post(
        AnalyticsContract::PATH,
        AnalyticsBeaconController::class,
    )->name('docs.analytics'.$suffix));
};

foreach ($apexes as $index => $apex) {
    /*
     * One label under the apex. SPEC 8.9.3 resolves a "single-label default
     * subdomain", and the pattern enforces the same thing the matcher does:
     * `a.b.docs.example.com` matches nothing, because a wildcard certificate
     * covers one label and a nested name is a misconfiguration or a probe.
     *
     * The label is captured only so the pattern can require exactly one. It is
     * never read: SPEC 8.9.4 forbids resolving a project from anything but the
     * host and path, and the resolver takes the whole host, so a controller
     * reading a route parameter here would be a second source of truth.
     */
    Route::domain('{docupHostLabel}.'.$apex)
        // 🛑 SPEC 8.9.6: RejectNonCanonicalPath first. See the note at the top.
        ->middleware([
            RejectNonCanonicalPath::class,
            TrustEdgeProxies::class,
            ApplyTransportSecurity::class,
            RecordServingMetrics::class,
            PenaltyBoxLimiter::class,
            ConvertShareLink::class,
        ])
        ->group(function () use ($index, $readerRoutes): void {
            /*
             * §8.12.10's handoff and the logout.
             * 🛑 The host-label pattern is applied by the group, so these
             * inherit the single-label constraint the documents do.
             */
            $readerRoutes('.'.$index, labelled: true);

            /*
             * SPEC 8.5.24's build provenance, at SPEC 20.2's reserved path.
             *
             * 🛑 Registered BEFORE the catch-all, and that ordering is the
             * whole reason it works. SPEC 7.3 makes `/_/` reserved and
             * unmountable, so the resolver refuses it — correctly — and a
             * provenance route declared after `/{docupPath?}` would never be
             * reached. The reserved namespace exists precisely so that routes
             * like this one can be carved out of a grammar that otherwise
             * owns every path.
             */
            Route::get('/_/provenance/{build}', [ProvenanceController::class, 'show'])
                ->where('docupHostLabel', '[a-z0-9]([a-z0-9-]*[a-z0-9])?')
                ->where('build', '[0-9a-fA-F-]{36}')
                ->name('docs.provenance.'.$index);

            /*
             * §7.3's `/_/downloads/...` — §8.4.5's offline formats.
             *
             * Before the catch-all for the same reason provenance is: `/_/`
             * is reserved and unmountable, so the resolver refuses it and a
             * route declared after `/{docupPath?}` would never be reached.
             *
             * 🛑 The format segment is constrained HERE as well as matched
             * against {@see OfflineFormat} in the controller, and the
             * duplication is deliberate. The router pattern means a request
             * for `../../etc/passwd` never reaches PHP; the enum means a
             * request that does reach PHP still cannot name a storage path.
             * Either alone would be enough today and the pair survives
             * someone relaxing one of them.
             *
             * `{language}` and `{version}` carry the same character classes
             * §8.6.6 and §8.6.12 give them. A slug outside that set cannot
             * exist, so a request carrying one is answered by the router.
             */
            Route::get('/_/downloads/{language}/{version}/{format}', DownloadController::class)
                ->where('docupHostLabel', '[a-z0-9]([a-z0-9-]*[a-z0-9])?')
                ->where('language', '[a-z]{2,3}(-[a-z0-9]{2,8})?')
                ->where('version', '[a-z0-9][a-z0-9._-]{0,79}')
                ->where('format', implode('|', OfflineFormat::values()))
                ->name('docs.downloads.'.$index);

            /*
             * 🛑 SPEC 8.7.16's cross-component reference namespace.
             *
             * Two routes rather than one optional parameter, because
             * `/_/x/{component}` with no path is a real request — it names
             * the component's own root — and Laravel's optional-parameter
             * form would make the trailing slash decide which of the two it
             * was.
             *
             * The component pattern is SPEC 10.2's `components.key` shape.
             * Constrained at the router as well as looked up in the
             * manifest, for the reason the downloads route gives: the
             * pattern means a traversal never reaches PHP, and the manifest
             * lookup means one that does cannot name a storage path.
             */
            Route::get('/_/x/{component}/{docupXrefPath}', CrossReferenceController::class)
                ->where('docupHostLabel', '[a-z0-9]([a-z0-9-]*[a-z0-9])?')
                ->where('component', '[a-z0-9][a-z0-9._-]{0,99}')
                /*
                 * A leading underscore is allowed because SPEC 8.7.16's own
                 * directly-served map is `_xref.json`. Traversal is still
                 * impossible: `..` never reaches here, because
                 * RejectNonCanonicalPath runs first and SPEC 8.9.6 puts it
                 * before everything.
                 */
                ->where('docupXrefPath', '[A-Za-z0-9_][A-Za-z0-9._/-]{0,511}')
                ->name('docs.xref.'.$index);

            Route::get('/_/x/{component}', CrossReferenceController::class)
                ->where('docupHostLabel', '[a-z0-9]([a-z0-9-]*[a-z0-9])?')
                ->where('component', '[a-z0-9][a-z0-9._-]{0,99}')
                ->name('docs.xref.root.'.$index);

            /*
             * SPEC 8.7.21's `/_/composition` — the auditor's answer to "what
             * was on this URL on 2026-03-04?".
             */
            Route::get('/_/composition', CompositionController::class)
                ->where('docupHostLabel', '[a-z0-9]([a-z0-9-]*[a-z0-9])?')
                ->name('docs.composition.'.$index);

            /*
             * 🛑 §8.24.16's per-page Markdown, authorised exactly as the page:
             * `MarkdownController` resolves the rest of the path as the page
             * and refuses with the page's own refusals. Inside this group, so
             * it shares the documentation penalty box (§9.3.5).
             */
            Route::get('/_/md/{docupMdPath?}', MarkdownController::class)
                ->where('docupHostLabel', '[a-z0-9]([a-z0-9-]*[a-z0-9])?')
                ->where('docupMdPath', '.*')
                ->name('docs.markdown.'.$index);

            /*
             * §8.24.17's W3C TDMRep file. §7.3 reserves `/.well-known/`, so the
             * resolver refuses it and the route must come before the catch-all.
             */
            Route::get('/.well-known/tdmrep.json', TdmRepController::class)
                ->where('docupHostLabel', '[a-z0-9]([a-z0-9-]*[a-z0-9])?')
                ->name('docs.tdmrep.'.$index);

            /*
             * 🛑 SPEC 8.11.6's four generated files, BEFORE the catch-all and
             * outside SPEC 7.3's grammar.
             *
             * They have to be outside it: the grammar puts every served
             * document under `{lang}/{version}`, and a crawler asks for
             * `robots.txt` at the root of the host. The catch-all would read
             * `robots.txt` as a version slug and 404.
             *
             * 🛑 **Two routes, not one with an optional prefix**, for the
             * reason the cross-reference routes above give: Laravel's
             * optional-parameter form puts the slash inside the optional
             * part, so `/{prefix?}/{file}` never matches `/robots.txt` at
             * all. That is not a tidy-up — a `robots.txt` silently falling
             * through to the catch-all is the whole feature not working.
             *
             * 🛑 And the prefixed route **cannot** be constrained to the
             * mount prefixes here, because those are rows and this is a
             * pattern — so it also matches `/en/v1/sitemap.xml`, which is a
             * documentation path belonging to a build. The controller
             * disambiguates against the routing snapshot and delegates what
             * is not a mount root, which is the only place
             * `UNIQUE (domain_id, path_prefix)` can be consulted.
             */
            Route::get('/{docupGeneratedFile}', GeneratedFileController::class)
                ->where('docupHostLabel', '[a-z0-9]([a-z0-9-]*[a-z0-9])?')
                ->where('docupGeneratedFile', 'robots\.txt|sitemap\.xml|llms\.txt|llms-full\.txt')
                ->name('docs.generated.'.$index);

            Route::get('/{docupGeneratedPrefix}/{docupGeneratedFile}', GeneratedFileController::class)
                ->where('docupHostLabel', '[a-z0-9]([a-z0-9-]*[a-z0-9])?')
                ->where('docupGeneratedPrefix', '[a-z0-9][a-z0-9._/-]{0,127}')
                ->where('docupGeneratedFile', 'robots\.txt|sitemap\.xml|llms\.txt|llms-full\.txt')
                ->name('docs.generated.prefixed.'.$index);

            /*
             * One route for every documentation path. SPEC 7.3's grammar is the
             * resolver's, not the router's — a router pattern per versioning
             * scheme would be a second implementation of the grammar, and
             * SPEC 17.4 freezes exactly one.
             */
            Route::get('/{docupPath?}', DocumentController::class)
                ->where('docupHostLabel', '[a-z0-9]([a-z0-9-]*[a-z0-9])?')
                ->where('docupPath', '.*')
                /*
                 * Named by position, because Laravel requires route names to
                 * be unique and both apexes register the same route. Stable
                 * across boots — the documentation apex is index 0 and the
                 * preview apex is index 1 — so a generated URL does not change
                 * between requests, which a random suffix would have made true
                 * only by accident.
                 */
                ->name('docs.document.'.$index);
        });
}

/*
|------------------------------------------------------------------------------
| §8.2.7's installation index, on the BARE apexes
|------------------------------------------------------------------------------
| 🛑 The groups above are all `{docupHostLabel}.<apex>` — one label under the
| apex, because that is what a wildcard certificate covers and what §8.9.3
| resolves. So the bare apex itself, `docs.example.com` with no label, matched
| NO ROUTE AT ALL and answered 404 to everything including `robots.txt`.
|
| That 404 was not neutral. An absent `robots.txt` means "crawl everything",
| so the documentation apex of every DocUp installation was giving the
| permissive answer by accident, and §8.2.7's index had nowhere to be served
| from.
|
| 🛑 Registered BEFORE the custom-domain group below, and that is load-bearing.
| That group's pattern is "at least two labels, minus the reserved origins",
| and a bare apex like `docs.example.com` has two labels — so it matched
| there first and answered `host.not_servable`. Ordering is how the file
| already settles this (the note on `$exclusions` says the apex groups "are
| registered first and win on their own hosts"), so this follows the idiom
| rather than adding a third mechanism.
|
| Only these four paths (security.txt joined them in RM-314). Everything else on the bare apex still falls through
| to the custom-domain group and gets the resolver's not-servable 404, which is
| the better 404: it carries `X-Docup-Resolver` and §9.3's absence cache
| policy, and a bare apex genuinely serves no documentation.
*/

$docsApex = config('docup.origins.docs');

if (is_string($docsApex) && $docsApex !== '') {
    Route::domain($docsApex)
        /*
         * 🛑 `RejectNonCanonicalPath` first, as in every group in this file
         * (S2-17). It was left out here on the argument that these
         * three paths are exact and there is no grammar to canonicalise. The
         * paths are exact; the router's match is not. It compares the path
         * decoded and with a trailing slash trimmed, so `/robots%2Etxt`,
         * `/sitemap.xml/` and `//` were all served, and SPEC 8.9.6 is about
         * the bytes that arrived rather than the route they matched.
         *
         * Then `TrustEdgeProxies` and nothing that needs a project. Not
         * `ConvertShareLink`, which is §8.12.11's reader-grant machinery and
         * has no project to attach a grant to here; not `PenaltyBoxLimiter`,
         * because §8.12.21's penalty box is keyed on a project and this page
         * belongs to none. The proxy trust IS needed — without it the
         * request's scheme and client address come from the socket rather than
         * the edge.
         */
        ->middleware([RejectNonCanonicalPath::class, TrustEdgeProxies::class, RecordServingMetrics::class])
        ->group(function (): void {
            Route::get('/', IndexController::class)->name('installation.index');

            Route::get('/robots.txt', IndexRobotsController::class)
                ->name('installation.robots');

            Route::get('/sitemap.xml', IndexSitemapController::class)
                ->name('installation.sitemap');

            // RM-314: the installation's security.txt, on the apex and not on
            // any documentation host below it.
            Route::get('/.well-known/security.txt', SecurityTxtController::class)
                ->name('installation.security_txt');
        });
}

/*
| 🛑 The bare PREVIEW apex gets a `robots.txt` and nothing else.
|
| There is no index here: §8.20 previews are per pull request, they are
| `Disallow: /` and `noindex` by §8.11.6, and listing them would publish the
| branch names of every repository on the installation. But the file itself
| has to exist, for the reason above — the alternative to `Disallow: /` is not
| silence, it is "crawl everything".
*/

$previewApex = config('docup.origins.preview');

if (is_string($previewApex) && $previewApex !== '' && $previewApex !== $docsApex) {
    Route::domain($previewApex)
        // 🛑 SPEC 8.9.6 first, for the reason the documentation apex gives.
        ->middleware([RejectNonCanonicalPath::class, TrustEdgeProxies::class])
        ->group(function (): void {
            Route::get('/robots.txt', DisallowCrawlingController::class)
                ->name('installation.preview.robots');
        });
}

/*
|------------------------------------------------------------------------------
| Custom domains (SPEC 8.10)
|------------------------------------------------------------------------------
| The host matcher offers the custom-domain candidate first (SPEC 8.9.3), and
| this group is what lets a verified custom domain reach it.
|
| 🛑 **Not a fallback, and not unconstrained.** A `Route::fallback()` would let
| the dashboard's own unconstrained `/` and Fortify's `/login` match FIRST on a
| custom documentation host — the exact leak bootstrap/app.php documents, where
| a reader on an attacker-controlled origin is served the dashboard's sign-in
| form. So this is a domain-scoped group like the two above, registered before
| the dashboard, whose host pattern excludes the origins SPEC 8.1.4 keeps apart.
|
| Everything else about safety is the resolver's and it already holds: an
| unknown host is SPEC 8.9.3's hard 404 with no fallback to a default project,
| and an unverified or suspended one is refused by SPEC 8.10.6 before the mount
| list is even read. This group adds reach, not trust.
*/
$reserved = array_values(array_filter(array_map(
    static function (mixed $origin): ?string {
        if (! is_string($origin) || $origin === '') {
            return null;
        }

        $host = parse_url($origin, PHP_URL_HOST);

        return is_string($host) ? $host : $origin;
    },
    [config('docup.origins.app'), config('docup.origins.assets')],
), is_string(...)));

/*
 * A negative lookahead per reserved origin, then the hostname grammar. The
 * two apex groups above are registered first and win on their own hosts, so
 * they need no exclusion here. The dashboard is not domain-scoped anywhere,
 * and the asset host is scoped only in routes/branding.php when it has a
 * host of its own; a host that is neither must not fall to this group, so
 * both are excluded by name rather than left to ordering (RM-808, B24-10).
 */
$exclusions = implode('', array_map(
    static fn (string $host): string => '(?!'.preg_quote($host, '/').'$)',
    $reserved,
));

/*
 * 🛑 **At least two labels**, and that is a rule rather than a tidy-up. A
 * public custom domain always has a registrable suffix, so it always has a
 * dot; a single-label name — `localhost`, a container alias, an internal
 * short name, the bare host an operator reaches a fresh installation on — is
 * never one.
 *
 * Without this the group swallows every request whose Host is not one of the
 * two origins named above, including the dashboard reached at `localhost`,
 * which then 404s as an unknown documentation host. That is not a
 * hypothetical: it is what the first version of this group did, and the whole
 * dashboard and API surface of the suite went red at once.
 */
$label = '[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?';
$multiLabel = $label.'(?:\.'.$label.')+';

/*
 * 🛑 The `where` goes BEFORE `group`, and that is not style. `group()`
 * returns null, so a trailing `->where()` is called on nothing and silently
 * does nothing — leaving Laravel's default host pattern, `[^.]++`, which
 * matches a single label and therefore no real custom domain at all. The
 * group then appears registered, answers nothing, and the two apex groups
 * above go on working, so the mistake is invisible until somebody points a
 * real hostname at the installation.
 */
Route::domain('{docupCustomHost}')
    ->where(['docupCustomHost' => $exclusions.$multiLabel])
    // 🛑 SPEC 8.9.6: the same list as the apex groups, RejectNonCanonicalPath first.
    ->middleware([
        RejectNonCanonicalPath::class,
        TrustEdgeProxies::class,
        ApplyTransportSecurity::class,
        RecordServingMetrics::class,
        PenaltyBoxLimiter::class,
        ConvertShareLink::class,
    ])
    ->group(function () use ($readerRoutes): void {
        /* §8.12.10's handoff on a custom domain — the case it exists for. */
        $readerRoutes('.custom', labelled: false);

        Route::get('/_/provenance/{build}', [ProvenanceController::class, 'show'])
            ->where('build', '[0-9a-fA-F-]{36}')
            ->name('docs.custom.provenance');

        Route::get('/_/downloads/{language}/{version}/{format}', DownloadController::class)
            ->where('language', '[a-z]{2,3}(-[a-z0-9]{2,8})?')
            ->where('version', '[a-z0-9][a-z0-9._-]{0,79}')
            ->where('format', implode('|', OfflineFormat::values()))
            ->name('docs.custom.downloads');

        Route::get('/_/x/{component}/{docupXrefPath}', CrossReferenceController::class)
            ->where('component', '[a-z0-9][a-z0-9._-]{0,99}')
            ->where('docupXrefPath', '[A-Za-z0-9_][A-Za-z0-9._/-]{0,511}')
            ->name('docs.custom.xref');

        Route::get('/_/x/{component}', CrossReferenceController::class)
            ->where('component', '[a-z0-9][a-z0-9._-]{0,99}')
            ->name('docs.custom.xref.root');

        Route::get('/_/composition', CompositionController::class)
            ->name('docs.custom.composition');

        // §8.24.16's per-page Markdown; see the apex groups above.
        Route::get('/_/md/{docupMdPath?}', MarkdownController::class)
            ->where('docupMdPath', '.*')
            ->name('docs.custom.markdown');

        // §8.24.17's W3C TDMRep file; see the apex groups above.
        Route::get('/.well-known/tdmrep.json', TdmRepController::class)
            ->name('docs.custom.tdmrep');

        // 🛑 SPEC 8.11.6's four, before the catch-all, and two routes rather
        // than one optional prefix. See the note on the apex groups above for
        // both reasons.
        Route::get('/{docupGeneratedFile}', GeneratedFileController::class)
            ->where('docupGeneratedFile', 'robots\.txt|sitemap\.xml|llms\.txt|llms-full\.txt')
            ->name('docs.custom.generated');

        Route::get('/{docupGeneratedPrefix}/{docupGeneratedFile}', GeneratedFileController::class)
            ->where('docupGeneratedPrefix', '[a-z0-9][a-z0-9._/-]{0,127}')
            ->where('docupGeneratedFile', 'robots\.txt|sitemap\.xml|llms\.txt|llms-full\.txt')
            ->name('docs.custom.generated.prefixed');

        Route::get('/{docupPath?}', DocumentController::class)
            ->where('docupPath', '.*')
            ->name('docs.custom.document');
    });
