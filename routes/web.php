<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

use App\Auth\Capability;
use App\Http\Controllers\Api\Dashboard\OrganisationController as ApiOrganisationController;
use App\Http\Controllers\Api\Dashboard\ProjectController as ApiProjectController;
use App\Http\Controllers\Api\Dashboard\ProjectVersionController as ApiProjectVersionController;
use App\Http\Controllers\BreakGlassController;
use App\Http\Controllers\ConfirmEmailChangeController;
use App\Http\Controllers\DashboardHomeController;
use App\Http\Controllers\Health\LiveController;
use App\Http\Controllers\Health\ReadyController;
use App\Http\Controllers\Health\SelfTestController;
use App\Http\Controllers\Installation\AuditExportDownloadController;
use App\Http\Controllers\Installation\DisallowCrawlingController;
use App\Http\Controllers\Installation\IndexController as InstallationIndexController;
use App\Http\Controllers\InvitationAcceptanceController;
use App\Http\Controllers\MetricsController;
use App\Http\Controllers\MfaEnrolmentController;
use App\Http\Controllers\PolicySimulatorController;
use App\Http\Controllers\ProjectController;
use App\Http\Controllers\Projects\AccessBindingController;
use App\Http\Controllers\Projects\AccessBindingProbeController;
use App\Http\Controllers\Projects\AccessBindingTestLoginController;
use App\Http\Controllers\Projects\AccessController;
use App\Http\Controllers\Projects\AccessPolicyController;
use App\Http\Controllers\Projects\AccessPolicyRuleController;
use App\Http\Controllers\Projects\AccessShareLinkController;
use App\Http\Controllers\Projects\AnalyticsController;
use App\Http\Controllers\Projects\ReaderChromeController;
use App\Http\Controllers\Projects\SearchSettingsController;
use App\Http\Controllers\Projects\ThemeAssetUploadController;
use App\Http\Controllers\Projects\ThemeController;
use App\Http\Controllers\Projects\ThemePublicationController;
use App\Http\Controllers\ProjectVisibilityController;
use App\Http\Controllers\Readers\HandoffController;
use App\Http\Controllers\Readers\LdapSignInController;
use App\Http\Controllers\Readers\OidcCallbackController;
use App\Http\Controllers\Readers\OidcStartController;
use App\Http\Controllers\Readers\PasswordSignInController;
use App\Http\Controllers\Readers\SamlAcsController;
use App\Http\Controllers\Readers\SamlStartController;
use App\Http\Controllers\SchemaController;
use App\Http\Controllers\UnsubscribeController;
use App\Http\Middleware\RequireMetricsToken;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

/*
| Phase 01 served one page: the login form. Phase 02 adds the organisation and
| project surfaces behind authentication.
*/

/*
| §8.1.10's health endpoints. Registered FIRST and outside every middleware
| group: an orchestrator's liveness probe must not depend on sessions, on
| tenancy resolution or on anything else that could itself be the thing that
| is broken.
|
| 🛑 These replace `withRouting(health: '/up')`, which is silently IGNORED
| when `using:` is supplied - as it is in bootstrap/app.php, for the route
| ordering reason recorded there. `/up` 404'd and the compose healthcheck
| had been failing against it since Phase 01.
*/
Route::prefix('_/health')->name('health.')->group(function (): void {
    Route::get('/', LiveController::class)->name('live');
    Route::get('ready', ReadyController::class)->name('ready');
    Route::get('self-test', SelfTestController::class)->name('self-test');
});

/*
| §8.1.11's `.docup.yaml` schema, published. Outside every middleware group
| for the same reason the health endpoints are: an author's editor fetches
| this to offer completion while they write the file, and a contract that
| needed a session would not be one.
|
| 🛑 The version is in the PATH, not in a header or a query parameter. §8.1.11
| gives each contract "a two-minor deprecation policy", which only means
| anything if v1 keeps saying what it said — so a v2 is a second URL rather
| than a change to this one.
*/
Route::get('_/schema/docup-yaml/v1.json', [SchemaController::class, 'show'])->name('schema.docup-yaml.v1');

/*
| 🛑 §15.1's Prometheus endpoint, at §20.2's path: "served at the application
| root on the dashboard origin only, never on a documentation host".
|
| At the ROOT and deliberately not under `/_/`. §7.3 reserves that first segment
| on documentation hosts for request-scoped reader surfaces, and the metrics of
| an installation are not one — they are not scoped to a project at all, and
| putting them there would suggest they could be.
|
| 🛑 It never appears on a documentation host, and that is structural rather
| than checked: `routes/docs.php` declares domain-scoped groups and Laravel
| matches a route carrying a domain ahead of every route that does not, so
| `/metrics` on a documentation host is the documentation catch-all and resolves
| through the §7.3 grammar like any other path. `MetricsEndpointTest` asserts it
| by asking a documentation host for it.
|
| 🛑 Named `metrics`, which is load-bearing: `DashboardMaintenance` exempts
| this route by NAME so monitoring survives the window it exists to observe.
*/
Route::get('metrics', MetricsController::class)
    ->middleware(RequireMetricsToken::class)
    ->name('metrics');

/*
| §8.19.3's incoming provider webhooks are NOT here. This file is wrapped in
| the `web` middleware group (see bootstrap/app.php), which validates a CSRF
| token — and a provider has no session and cannot obtain one, so the route
| lives in routes/api.php where it declares its own middleware. Said out
| loud because "put it next to the other unauthenticated endpoints" is the
| obvious move and it would have answered 419 to every genuine delivery.
*/

/*
|------------------------------------------------------------------------------
| §8.2.7's index at the dashboard root, and the dashboard's own robots.txt
|------------------------------------------------------------------------------
| > "The system MUST serve a visibility-filtered project index at the
| > documentation apex **and at the dashboard root for anonymous visitors**."
|
| 🛑 For ANONYMOUS visitors, which is the whole of the branch below. An
| anonymous visitor used to be bounced straight to `/login`, which told them
| nothing about what the installation is or publishes. A signed-in user keeps
| the behaviour they have: `config/fortify.php` records that there is no
| dashboard surface yet and that the login page is the honest landing until
| there is, and answering a signed-in user with the public index would be a
| regression dressed up as a feature. This line changes when that surface
| arrives, not before.
|
| 🛑 The index copy served here is `private`, `noindex` and carries a canonical
| link to the documentation apex. The controller works that out from the
| REQUEST rather than from this route, and its docblock says why: this route is
| inside the `web` group, so a session has started, and a `Set-Cookie` on a
| publicly-cached response is how one visitor's session reaches another. A
| boolean passed from here would be a thing a route could get wrong in the
| permissive direction.
*/
Route::get('/', function (Request $request) {
    // 🛑 To the landing page, never to `login`: the guest guard on `login`
    // sends a signed-in person back here, and that was RM-24's cycle.
    if ($request->user() !== null) {
        return redirect()->route('dashboard');
    }

    return app(InstallationIndexController::class)($request);
})->name('home');

/*
| RM-24 (O-03): where a signed-in person lands, and Fortify's `home`. The
| organisations they can open, each linking to its projects.
*/
Route::get('dashboard', DashboardHomeController::class)->middleware('auth')->name('dashboard');

/*
| 🛑 §8.13.2's audit export for the security administrator (Phase 42, RM-131).
| On the session credential because no bearer token may hold an
| installation-administrative capability (§8.13.6), behind §8.13.5's
| five-minute step-up; the controller answers 404 to anyone without
| `installation.audit.export`.
*/
Route::get('installation/audit-export', AuditExportDownloadController::class)
    ->middleware(['auth', 'stepup:'.Capability::InstallationAuditExport->value])
    ->name('dashboard.audit-export');

/*
| §8.2.4 invitation acceptance (Phase 42, O-01, RM-22). Reachable signed out,
| because the person accepting may not have an account yet; the controller
| decides what each case may do. Throttled although a code is 256 bits of
| CSPRNG output, because an endpoint that creates accounts should never be
| the cheapest one to hammer.
*/
Route::get('invitations/{code}', [InvitationAcceptanceController::class, 'show'])
    ->middleware('throttle:30,1')
    ->name('invitations.show');
Route::post('invitations/{code}', [InvitationAcceptanceController::class, 'store'])
    ->middleware('throttle:10,1')
    ->name('invitations.accept');

/*
| RM-66 (S1-04): the link sent to a new e-mail address. Signed in, as the
| person who asked; the code is single-use and lives an hour (EmailChanges).
*/
Route::get('user/email/confirm/{code}', ConfirmEmailChangeController::class)
    ->middleware('auth')
    ->where('code', '[A-Za-z0-9_\\-]+')
    ->name('user.email.confirm');

/*
| 🛑 The dashboard host's `robots.txt`: `Disallow: /`.
|
| Laravel ships `public/robots.txt` containing `User-agent: *` and a bare
| `Disallow:` — which means "crawl everything" — and FrankenPHP's `php_server`
| serves an existing file from the document root BEFORE PHP is reached. That
| one file was therefore answering every `robots.txt` request on every host of
| the installation, shadowing §8.11.6's per-mount file completely: the preview
| hosts and serving aliases that are supposed to say `Disallow: /` were saying
| the opposite, and had been since Phase 01 put the file there. It is deleted,
| which is why this route and the apex ones now exist.
|
| Nothing on the dashboard should be indexed. It is an application: every path
| is either a credential page or behind one.
*/
Route::get('/robots.txt', DisallowCrawlingController::class)
    ->name('dashboard.robots');

/*
| 🛑 `/login` and `/user/confirm-password` are registered by FORTIFY, not here.
|
| Phase 01 had its own `/login`; Fortify registers one too, and both were live
| and both named `login`, so `route('login')` resolved to whichever registered
| last. The §8.13.3 and §8.13.5 middleware both redirect by name, so the
| destination of a session expiry was a matter of registration order. The same
| collision existed on `password.confirm`.
|
| Fortify owns the routes and the POST handlers; the Inertia views are supplied
| in FortifyServiceProvider.
*/

/*
| 🛑 §8.12.10's dashboard half: mint a handoff code for a documentation origin.
|
| **`auth` but not `tenant`**, deliberately. A reader arrives here from a
| documentation host carrying no organisation of their own — that is the whole
| premise of the handoff — and the organisation is whichever owns the domain
| they came from. App\Http\Controllers\Readers\HandoffController reads across
| organisations to find it and App\Readers\ReaderHandoff re-checks that the
| domain and the project share one, which is the boundary that read crosses to
| establish rather than to ignore.
|
| 🛑 Not under `o/{organisation}`: putting it there would make the documentation
| origin construct a URL naming a tenant, which is a fact it does not have and
| must not guess.
*/
Route::middleware(['auth'])
    ->get('reader/handoff', HandoffController::class)
    ->name('reader.handoff');

/*
| §8.13.4's enrolment page.
|
| 🛑 `auth` and nothing else. It must be reachable by precisely the person the
| MFA gate is holding — see `RequireMfaEnrolment::PERMITTED`, which allows the
| `mfa.` family for that reason. Adding `tenant` here would be wrong twice: the
| requirement is a property of the account rather than of an organisation, and a
| person who has not chosen a tenant yet still has to be able to enrol.
|
| 🛑 No `stepup`. §8.13.5's five-minute window guards mutations; the actual
| mutation is Fortify's `two-factor.enable`, which `config/fortify.php` already
| puts behind `confirmPassword => true`. A second gate here would mean
| confirming a password to reach a page that then asks for it again.
*/
Route::middleware(['auth'])
    ->get('account/two-factor', MfaEnrolmentController::class)
    ->name('mfa.enrol');

/*
| 🛑 §8.12.18's OIDC legs, on the dashboard origin and **unauthenticated**.
|
| The sibling route above is behind `auth` because it mints a handoff code for a
| reader who is already a dashboard user. These two are the other population:
| §8.12.1 keeps `users` and `reader_identities` "physically disjoint", so a
| reader whose identity provider vouches for them never has a dashboard session
| and a route that required one could not serve them.
|
| What stands in for `auth` is not nothing. The start leg resolves a **verified
| domain** and an **active binding** server-side, both from the project rather
| than from a parameter, and the callback leg resolves everything from a stored,
| single-use `state` row — §8.12.18's own requirements, which is why they are
| requirements.
|
| 🛑 One fixed callback path for every binding and every custom domain, which
| is ADR 0008's measurement rather than a convenience: "the identity provider
| never learns which host began the flow", and the spike's control confirmed
| that a per-domain `redirect_uri` is refused unless registered. A
| `{binding}` segment is deliberately absent — which provider guards a project
| is a fact about the project, and a reader who could name one could have DocUp
| conduct a login against another tenant's.
*/
Route::get('_/auth/oidc/start', OidcStartController::class)->name('reader.oidc.start');
Route::get('_/auth/oidc/callback', OidcCallbackController::class)->name('reader.oidc.callback');

/*
| 🛑 §8.12.18's SAML legs, beside OIDC's and for the same reasons: on the
| dashboard origin, unauthenticated, one fixed URL for every binding and every
| custom domain — which ADR 0013 measured on Keycloak 26.0.8 with an
| unregistered ACS refused as the control.
|
| 🛑 **The ACS is a POST, and it is exempt from CSRF.** A SAML response
| arrives as a cross-origin form the identity provider auto-submits, so there is
| no DocUp token to present and no DocUp session cookie in the request; the
| check would refuse every genuine login. What replaces it is stronger than a
| token and is §8.12.18's own requirement: the POST must carry a `RelayState`
| naming a single-use exchange DocUp opened, the response must be signed twice
| by the binding's configured certificate, and its `InResponseTo` must be the
| request id stored in that row. The controller's docblock sets out why a forged
| or captured POST fails.
|
| 🛑 The exemption is **named here, on this one route**, rather than added to
| `validateCsrfTokens(except:)` in `bootstrap/app.php`. An `except` list is a
| pattern list that grows, and a pattern is easy to widen by accident; a
| `withoutMiddleware` on a single route cannot cover a route nobody intended.

| 🛑 **AMENDED (Phase 26b, 2026-11-08): the exemption named the wrong
| class and therefore exempted nothing.**
|
| It read `withoutMiddleware(ValidateCsrfToken::class)`. The `web` group runs
| `PreventRequestForgery`, and `ValidateCsrfToken extends
| PreventRequestForgery` — so the exclusion named the SUBCLASS while the
| group ran the PARENT. `Router::gatherRouteMiddleware()` drops a gathered
| middleware only when its name matches an exclusion or is a subclass of
| one, and the parent is not a subclass of the child. Measured: with the
| HTTP kernel registered, the ACS route still gathered
| `PreventRequestForgery`.
|
| 🛑 **The suite could not see it.** `PreventRequestForgery::handle()`
| skips validation outright when `runningUnitTests()` is true, which it is
| for the whole suite — so Phase 25's ACS tests passed against a route that
| would have refused every genuine identity-provider POST in production with
| a 419. A status-code test can never catch this; the assertion that does is
| structural, over the gathered middleware, in
| `tests/Feature/Ldap/LdapSignInTest.php` — which asserts BOTH halves, this
| route exempt and the credential POST not, because the contrast is the
| requirement.
*/

/*
| 🛑 §8.12.16's credential page, which has no protocol leg because `ldap`
| has no identity provider to visit. The reader types a username and a
| password here and DocUp binds to the directory itself.
|
| 🛑 **On the dashboard origin, and unauthenticated**, for both of the
| reasons OIDC and SAML are. §8.14.12 adds a third that is specific to this
| one: "All authentication MUST redirect to the dashboard host with
| installation branding only, so a tenant-controlled domain can never
| present a DocUp-styled login form." A credential form served from a
| documentation host would be exactly that, and §8.1.4 keeps the origins
| separate so it cannot be.
|
| 🛑 **The POST keeps CSRF**, unlike the SAML ACS beside it. The exemption
| there exists because an assertion arrives as a cross-origin form the
| identity provider auto-submits, with no DocUp token to present; this form
| is served by DocUp to the same origin it posts back to, so the token is
| both available and load-bearing. Without it a third-party page could post
| a reader's cached credentials into a flow whose handoff challenge the
| attacker chose.
|
| 🛑 No `{binding}` and no `{project}` segment, as above: which directory
| guards a project is a fact about the project, and a reader who could name
| one could have DocUp send their password to a directory of their
| choosing. Both legs resolve it through §8.12.3 from the stored domain.
*/
Route::get('_/auth/ldap', [LdapSignInController::class, 'create'])->name('reader.ldap.create');
Route::post('_/auth/ldap', [LdapSignInController::class, 'store'])->name('reader.ldap.store');

/*
| 🛑 §8.12.16's credential page for the `password` driver (Phase 43, RM-51
| C-05): the LDAP page's shape, for its reasons — on the dashboard host
| (§8.14.12), unauthenticated, CSRF kept, no `{binding}` or `{project}`
| segment. The documentation origin's 401 reaches it through `/_/auth/start`.
*/
Route::get('_/auth/password', [PasswordSignInController::class, 'create'])->name('reader.password.create');
Route::post('_/auth/password', [PasswordSignInController::class, 'store'])->name('reader.password.store');

Route::get('_/auth/saml/start', SamlStartController::class)->name('reader.saml.start');
Route::post('_/auth/saml/acs', SamlAcsController::class)
    ->withoutMiddleware(PreventRequestForgery::class)
    ->name('reader.saml.acs');

Route::middleware(['auth', 'tenant'])
    ->prefix('o/{organisation}')
    ->name('organisations.')
    ->group(function (): void {
        Route::get('projects', [ProjectController::class, 'index'])->name('projects.index');
        Route::get('projects/{project}', [ProjectController::class, 'show'])->name('projects.show');

        // 🛑 §8.13.5 puts visibility in the 5-minute step-up window: §8.2.10
        // makes this the operator's kill switch, so a session stolen an hour
        // ago must not be able to publish a private project.
        Route::patch('projects/{project}/visibility', ProjectVisibilityController::class)
            ->middleware('stepup:project.visibility.update')
            ->name('projects.visibility.update');

        /*
         * 🛑 §8.12.25's policy simulator — "MUST exist in the UI".
         *
         * A GET, because it is one: the simulation mints nothing and writes
         * nothing (§8.12.25's answer is a read of the same decision a reader's
         * request would get), so the answer is linkable and an operator can
         * paste a surprising result to a colleague who then sees the same
         * surprise. See the controller for why no credential travels in the
         * query string.
         *
         * 🛑 **No step-up**, deliberately, and the asymmetry with the line
         * above is the point: §8.13.5's five-minute window guards *mutations*,
         * and a simulator an operator has to re-authenticate to run is a
         * simulator they run once. The capability check is
         * `project.policy.simulate`, which §12.2 withholds from
         * `project_reader` and `project_writer` precisely so this needs no
         * second gate.
         */
        Route::get('projects/{project}/policy/simulate', PolicySimulatorController::class)
            ->name('projects.policy.simulate');

        /*
         * 🛑 §8.16.2's "**in the product UI**, not only the documentation".
         *
         * The requirement names four limits and 🛑 insists the illustration use
         * a **two**-character term, because ADR 0004 found "Why can't I find
         * `go`?" to be the real first support question. A limit stated only in
         * the operator documentation is a limit the person fielding that
         * question has not read.
         *
         * A GET and nothing else: everything on the page is a read, and §8.16's
         * write path is `docup:search-index`. The capability is the policy
         * simulator's, for the reason the controller gives — this is
         * maintainer-facing configuration, which §12.2 withholds from
         * `project_reader`.
         */
        Route::get('projects/{project}/search', SearchSettingsController::class)
            ->name('projects.search');

        /*
         * 🛑 §8.17.7's "surface both in the admin UI", and §8.17.1's two
         * switches.
         *
         * The capability is `project.update` and NOT the policy simulator's —
         * narrower than the neighbouring search page on purpose, for the reason
         * `AnalyticsController` gives: §6's role table gives analytics to the
         * project admin, and an installation auditor has no business reading
         * what readers searched for even redacted and even k-anonymous.
         *
         * 🛑 The PATCH is the only write path for either switch. There is no
         * API route and no console command that flips them, because enabling
         * measurement is the moment an operator takes on a controller
         * obligation under ePrivacy — §8.17.1 — and that is an act with an
         * audit row, not a configuration convenience.
         */
        Route::get('projects/{project}/analytics', [AnalyticsController::class, 'show'])
            ->name('projects.analytics');

        Route::patch('projects/{project}/analytics', [AnalyticsController::class, 'update'])
            ->name('projects.analytics.update');

        /*
         * 🛑 §8.14.6's draft, preview and publish, and §8.14.11's upload, on
         * the dashboard (Phase 43, RM-19 D1-01). The same services as API v3's
         * theme routes, so a rule cannot hold on one surface and not the
         * other; `ThemeController` gates every verb on `project.update`.
         */
        /*
         * §8.15's reader-chrome settings and §8.6.5's version order (Phase 43,
         * RM-55 D1-03, RM-111 A-12), through Projects::update() as API v3's
         * project update is.
         */
        Route::get('projects/{project}/reader-chrome', [ReaderChromeController::class, 'show'])
            ->name('projects.reader-chrome');
        Route::patch('projects/{project}/reader-chrome', [ReaderChromeController::class, 'update'])
            ->name('projects.reader-chrome.update');

        Route::get('projects/{project}/theme', [ThemeController::class, 'show'])
            ->name('projects.theme');
        Route::post('projects/{project}/theme', [ThemeController::class, 'store'])
            ->name('projects.theme.draft');
        Route::post('projects/{project}/theme/revisions/{revision}/publish', ThemePublicationController::class)
            ->name('projects.theme.publish');
        Route::post('projects/{project}/theme/assets', ThemeAssetUploadController::class)
            ->name('projects.theme.assets');

        /*
         * 🛑 The Access screen (Phase 42, RM-2 C-01, RM-22 O-01): bindings with
         * their test login, the reader policy and its rules, share links and
         * reader tokens. Every write is in §8.13.5's step-up window under
         * `project.visibility.update`, the visibility switch's own window:
         * a reader policy decides who reads exactly as visibility does, so a
         * session stolen an hour ago must not be able to rewrite either.
         * Revoking a link is the exception, for the reason the break-glass
         * close gives above.
         */
        Route::get('projects/{project}/access', [AccessController::class, 'show'])
            ->name('projects.access');
        Route::post('projects/{project}/access/bindings', [AccessBindingController::class, 'store'])
            ->middleware('stepup:project.visibility.update')
            ->name('projects.access.bindings.store');
        Route::patch('projects/{project}/access/bindings/{binding}', [AccessBindingController::class, 'update'])
            ->middleware('stepup:project.visibility.update')
            ->name('projects.access.bindings.update');
        Route::delete('projects/{project}/access/bindings/{binding}', [AccessBindingController::class, 'destroy'])
            ->middleware('stepup:project.visibility.update')
            ->name('projects.access.bindings.destroy');
        Route::post('projects/{project}/access/bindings/{binding}/probe', AccessBindingProbeController::class)
            ->name('projects.access.bindings.probe');
        Route::post('projects/{project}/access/bindings/{binding}/test-login', AccessBindingTestLoginController::class)
            ->middleware('stepup:project.visibility.update')
            ->name('projects.access.bindings.test-login');
        Route::post('projects/{project}/access/policy', [AccessPolicyController::class, 'store'])
            ->middleware('stepup:project.visibility.update')
            ->name('projects.access.policy.store');
        Route::post('projects/{project}/access/policy/rules', [AccessPolicyRuleController::class, 'store'])
            ->middleware('stepup:project.visibility.update')
            ->name('projects.access.rules.store');
        Route::delete('projects/{project}/access/policy/rules/{rule}', [AccessPolicyRuleController::class, 'destroy'])
            ->middleware('stepup:project.visibility.update')
            ->name('projects.access.rules.destroy');
        Route::post('projects/{project}/access/share-links', [AccessShareLinkController::class, 'store'])
            ->middleware('stepup:project.visibility.update')
            ->name('projects.access.share-links.store');
        Route::delete('projects/{project}/access/share-links/{credential}', [AccessShareLinkController::class, 'destroy'])
            ->name('projects.access.share-links.destroy');

        /*
         * 🛑 §8.12.20's break-glass read override.
         *
         * A POST, although the override only ever *reads* documentation: it
         * writes a grant, raises an operator alert and consumes one of three
         * hourly activations. A GET would make it reachable from a link, which
         * is the one shape this button must never have.
         *
         * 🛑 `stepup` with no capability name, which {@see \App\Http\Middleware\RequireRecentAuthentication::windowFor()}
         * resolves to the ROUTINE fifteen minutes — so the five-minute
         * window §8.12.20 actually needs is enforced by {@see \App\Access\BreakGlass}
         * reading the session stamp itself. The middleware is here for the
         * redirect to the confirmation page, which is UX the service cannot
         * provide; it is not the control.
         */
        Route::post('projects/{project}/break-glass', [BreakGlassController::class, 'store'])
            ->middleware('stepup:5')
            ->name('projects.break-glass.store');

        /*
         * 🛑 No step-up on the close, deliberately: closing an override
         * NARROWS access, and a control harder to turn off than on is one
         * nobody turns off.
         */
        Route::delete('break-glass/{grant}', [BreakGlassController::class, 'destroy'])
            ->name('break-glass.destroy');
    });

/*
| The dashboard's own API reads.
|
| 🛑 `api/v3`, not `api/v1`. Phase 02 created these under v1 before anything had
| read §8.21.1, which names "REST API v3" — and the number is not cosmetic:
| §3 and §20.4 make RTD compatibility a goal, so an imported CI script or
| importer looking for a v3 path should find the shape it expects where it
| expects it. Shipping v1 and v3 side by side would have been two public
| contracts on day one, which §8.1.11 is precisely about not doing. Corrected
| in Phase 03, while the only callers are this repository's own tests.
|
| These carry session authentication and a tenant in the path; the Phase 03
| publish endpoints under the same prefix carry a bearer token and take their
| tenant from it (§8.21.2, §8.9.4). One API surface, two credential types — the
| dashboard is a first-party client, not a third-party one.
*/
/*
| 🛑 Creating an organisation, and the one §8.19.1 resource no bearer token can
| reach. §8.13.6 forbids a token holding an installation-scope administrative
| capability, and `installation.organisation.create` is one — so this sits on
| the session credential, outside the `tenant` middleware and outside the
| `{organisation}` prefix below, because there is no tenant yet. The
| controller's docblock carries the §1.1 amendment this forced on Phase 33's
| exit criterion.
*/
Route::middleware('auth')
    ->post('api/v3/organisations', [ApiOrganisationController::class, 'store'])
    ->name('api.v3.organisations.store');

Route::middleware(['auth', 'tenant'])
    ->prefix('api/v3/organisations/{organisation}')
    ->name('api.v3.organisations.')
    ->group(function (): void {
        Route::get('projects', [ApiProjectController::class, 'index'])->name('projects.index');
        Route::get('projects/{project}', [ApiProjectController::class, 'show'])->name('projects.show');

        /*
         * §8.6's version list. 🛑 `listed` is what decides membership —
         * §8.6.2's "a hidden version serves by direct URL but is absent
         * from the flyout, sitemap, `llms.txt` and search", of which this
         * is the first surface to exist.
         */
        Route::get('projects/{project}/versions', [ApiProjectVersionController::class, 'index'])
            ->name('projects.versions.index');
    });

/*
|------------------------------------------------------------------------------
| §8.18.4's unsubscribe
|------------------------------------------------------------------------------
| 🛑 Outside every authenticated group, and reachable with no session at all.
| The person following this link is in a mail client and has already decided;
| an unsubscribe behind a login is an unsubscribe that becomes a spam report,
| and a spam report costs the installation's domain its deliverability for
| everybody. `signed` is the authorisation: the URL carries an HMAC over
| itself, minted by `UnsubscribeLinks` and nowhere else.
|
| Both verbs, because RFC 8058's one-click `List-Unsubscribe-Post` makes a POST
| while a plain click makes a GET, and a header that advertises an endpoint
| which then refuses the method is worse than no header.
|
| 🛑 And no CSRF check (RM-170, S1-03). A mailbox provider's one-click POST
| carries no token, so the `web` group's check answered every one of them 419
| and the advertised endpoint refused the method after all. The token defends
| an action a third party can trigger in the user's session; this one needs no
| session, and the signature is the authorisation, as the ACS's assertion is.
| Named on the route, never through an `except` pattern list that grows.
*/
Route::match(['get', 'post'], '_/notifications/unsubscribe/{user}/{event?}', UnsubscribeController::class)
    ->middleware('signed')
    ->withoutMiddleware(PreventRequestForgery::class)
    ->name('notifications.unsubscribe');
