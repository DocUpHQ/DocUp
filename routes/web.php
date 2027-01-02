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
use App\Http\Controllers\Dashboard\AccountAgentsController;
use App\Http\Controllers\Dashboard\AccountController;
use App\Http\Controllers\Dashboard\OrganisationAgentsController;
use App\Http\Controllers\Dashboard\OrganisationOverviewController;
use App\Http\Controllers\Dashboard\OrganisationSearchController;
use App\Http\Controllers\DashboardHomeController;
use App\Http\Controllers\DashboardLandingController;
use App\Http\Controllers\Installation\AllOrganisationsController;
use App\Http\Controllers\Installation\AuditExportController;
use App\Http\Controllers\Installation\AuditExportStateController;
use App\Http\Controllers\Installation\DisallowCrawlingController;
use App\Http\Controllers\Installation\HealthController;
use App\Http\Controllers\Installation\IndexController as InstallationIndexController;
use App\Http\Controllers\Installation\InstallationThemeAssetUploadController;
use App\Http\Controllers\Installation\InstallationThemeController;
use App\Http\Controllers\Installation\InstallationThemePublicationController;
use App\Http\Controllers\Installation\McpController;
use App\Http\Controllers\Installation\SecurityTxtController;
use App\Http\Controllers\InvitationAcceptanceController;
use App\Http\Controllers\MfaEnrolmentController;
use App\Http\Controllers\Organisations\AgentApprovalsController;
use App\Http\Controllers\Organisations\AgentClientPolicyController;
use App\Http\Controllers\Organisations\AgentClientsController;
use App\Http\Controllers\Organisations\AgentConnectionsController;
use App\Http\Controllers\Organisations\AgentIdentityProviderController;
use App\Http\Controllers\Organisations\AgentUsageController;
use App\Http\Controllers\Organisations\ApiTokenRotationController;
use App\Http\Controllers\Organisations\ApiTokensController;
use App\Http\Controllers\Organisations\AuditLogController;
use App\Http\Controllers\Organisations\InvitationsController;
use App\Http\Controllers\Organisations\MemberRolesController;
use App\Http\Controllers\Organisations\MembersController;
use App\Http\Controllers\Organisations\OrganisationDomainsController;
use App\Http\Controllers\Organisations\OrganisationDomainVerificationController;
use App\Http\Controllers\Organisations\OrganisationThemeAssetUploadController;
use App\Http\Controllers\Organisations\OrganisationThemeController;
use App\Http\Controllers\Organisations\OrganisationThemePublicationController;
use App\Http\Controllers\Organisations\RepositoriesController;
use App\Http\Controllers\Organisations\RepositoryWebhookController;
use App\Http\Controllers\Organisations\SourceAccountController;
use App\Http\Controllers\Organisations\TeamMembersController;
use App\Http\Controllers\Organisations\TeamsController;
use App\Http\Controllers\Organisations\WebhookReplayController;
use App\Http\Controllers\Organisations\WebhooksController;
use App\Http\Controllers\Organisations\WebhookSecretController;
use App\Http\Controllers\PolicySimulatorController;
use App\Http\Controllers\ProjectController;
use App\Http\Controllers\Projects\AccessBindingController;
use App\Http\Controllers\Projects\AccessBindingPasswordController;
use App\Http\Controllers\Projects\AccessBindingProbeController;
use App\Http\Controllers\Projects\AccessBindingTestLoginController;
use App\Http\Controllers\Projects\AccessController;
use App\Http\Controllers\Projects\AccessPolicyController;
use App\Http\Controllers\Projects\AccessPolicyRuleController;
use App\Http\Controllers\Projects\AccessReaderSessionsController;
use App\Http\Controllers\Projects\AccessShareLinkController;
use App\Http\Controllers\Projects\AgentsController;
use App\Http\Controllers\Projects\AnalyticsController;
use App\Http\Controllers\Projects\AnonymousBuildLogsController;
use App\Http\Controllers\Projects\ApiReferenceRendererController;
use App\Http\Controllers\Projects\ApiReferencesController;
use App\Http\Controllers\Projects\ApiReferenceTryItOutController;
use App\Http\Controllers\Projects\BuildsController;
use App\Http\Controllers\Projects\ComponentCeilingController;
use App\Http\Controllers\Projects\CompositionModeController;
use App\Http\Controllers\Projects\DomainsController;
use App\Http\Controllers\Projects\DomainVerificationController;
use App\Http\Controllers\Projects\ForkBuildsController;
use App\Http\Controllers\Projects\ProjectCreationController;
use App\Http\Controllers\Projects\ReaderChromeController;
use App\Http\Controllers\Projects\SearchSettingsController;
use App\Http\Controllers\Projects\ThemeAssetUploadController;
use App\Http\Controllers\Projects\ThemeController;
use App\Http\Controllers\Projects\ThemePublicationController;
use App\Http\Controllers\Projects\VersionBuildController;
use App\Http\Controllers\Projects\VersionDefaultController;
use App\Http\Controllers\Projects\VersionHeldChangeController;
use App\Http\Controllers\Projects\VersionPinController;
use App\Http\Controllers\Projects\VersionRollbackController;
use App\Http\Controllers\Projects\VersionScheduleController;
use App\Http\Controllers\Projects\VersionsController;
use App\Http\Controllers\Projects\VersionUploadController;
use App\Http\Controllers\Projects\VersionVisibilityController;
use App\Http\Controllers\ProjectVisibilityController;
use App\Http\Controllers\Readers\HandoffController;
use App\Http\Controllers\Readers\LdapSignInController;
use App\Http\Controllers\Readers\OidcCallbackController;
use App\Http\Controllers\Readers\OidcStartController;
use App\Http\Controllers\Readers\PasswordSignInController;
use App\Http\Controllers\Readers\SamlAcsController;
use App\Http\Controllers\Readers\SamlStartController;
use App\Http\Controllers\SignInMethods\SignInMethodGroupMappingController;
use App\Http\Controllers\SignInMethods\SignInMethodPasswordController;
use App\Http\Controllers\SignInMethods\SignInMethodProbeController;
use App\Http\Controllers\SignInMethods\SignInMethodsController;
use App\Http\Controllers\SignInMethods\SignInMethodTestLoginController;
use App\Http\Controllers\UnsubscribeController;
use App\Http\Middleware\SeverOpener;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

/*
| The dashboard: its sign-in pages, and the organisation and project surfaces
| behind authentication.
*/

/*
| §8.1.10's health endpoints, §8.1.11's schema and §15.1's `/metrics` are NOT
| here: they are in routes/probes.php, outside the `web` group (RM-169).
*/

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
| nothing about what the installation is or publishes. A signed-in user goes
| to `dashboard.start` instead, the landing page signing in leads to (RM-24,
| RM-329): answering them with the public index would hide their own
| organisations behind the one view of DocUp that is not theirs.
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
        return redirect()->route('dashboard.start');
    }

    return app(InstallationIndexController::class)($request);
})->name('home');

/*
| RM-24 (O-03): where a signed-in person lands, and Fortify's `home`. The
| organisations they can open, each linking to its projects.
*/
Route::get('dashboard', DashboardHomeController::class)->middleware('auth')->name('dashboard');

/*
| RM-329: where signing in lands - the organisation last worked in, or the
| only one, and `dashboard` above when there is a real choice to make.
*/
Route::get('start', DashboardLandingController::class)->middleware('auth')->name('dashboard.start');

/*
| 🛑 §8.13.2's audit export for the security administrator (RM-131).
| On the session credential because no bearer token may hold an
| installation-administrative capability (§8.13.6), behind §8.13.5's
| five-minute step-up; the controller answers 404 to anyone without
| `installation.audit.export`.
*/
// RM-785 (B39-13): the state the page polls, outside the step-up. Before the
// group, whose `{export}` would otherwise take `state` for an export id.
Route::middleware('auth')
    ->get('installation/audit-export/state', AuditExportStateController::class)
    ->name('dashboard.audit-export.state');

Route::middleware(['auth', 'stepup:'.Capability::InstallationAuditExport->value])
    ->prefix('installation/audit-export')
    ->group(function (): void {
        Route::get('/', [AuditExportController::class, 'index'])->name('dashboard.audit-export');
        Route::post('/', [AuditExportController::class, 'store'])->name('dashboard.audit-export.store');
        Route::get('{export}', [AuditExportController::class, 'show'])->name('dashboard.audit-export.download');
    });

/*
| §8.2.1 and §8.1.9 (RM-321): the installation's own pages, for whoever may use each.
| Session only, because §8.13.6 forbids a token holding an installation
| administrative capability; each controller answers 404 to anyone else.
| Creating an organisation takes the step-up every administrative change
| takes. The health page runs §8.1.9's checks on each visit, so it is
| throttled.
*/
Route::middleware('auth')
    ->prefix('installation')
    ->group(function (): void {
        Route::get('organisations', [AllOrganisationsController::class, 'index'])->name('dashboard.installation.organisations');
        Route::post('organisations', [AllOrganisationsController::class, 'store'])
            ->middleware('stepup:'.Capability::InstallationOrganisationCreate->value)
            ->name('dashboard.installation.organisations.store');
        Route::get('health', HealthController::class)
            ->middleware('throttle:installation_health')
            ->name('dashboard.installation.health');
        // §8.24.13: MCP for the whole installation, and the clients it refuses.
        Route::get('mcp', [McpController::class, 'show'])->name('dashboard.installation.mcp');
        // §8.14.1 and §8.14.12 (RM-660): the installation's theme, which sign-in pages show.
        Route::get('theme', [InstallationThemeController::class, 'show'])->name('dashboard.installation.theme');
        // §8.12.3 (RM-411): the installation's own sign-in methods, which serve every organisation.
        Route::get('sign-in-methods', [SignInMethodsController::class, 'show'])->name('dashboard.installation.sign-in-methods');
        Route::middleware('stepup:'.Capability::InstallationIdpManage->value)->group(function (): void {
            Route::post('sign-in-methods', [SignInMethodsController::class, 'store'])->name('dashboard.installation.sign-in-methods.store');
            Route::patch('sign-in-methods/{binding}', [SignInMethodsController::class, 'update'])->name('dashboard.installation.sign-in-methods.update');
            Route::delete('sign-in-methods/{binding}', [SignInMethodsController::class, 'destroy'])->name('dashboard.installation.sign-in-methods.destroy');
            Route::post('sign-in-methods/{binding}/probe', SignInMethodProbeController::class)->name('dashboard.installation.sign-in-methods.probe');
            Route::post('sign-in-methods/{binding}/test-login', SignInMethodTestLoginController::class)->name('dashboard.installation.sign-in-methods.test-login');
            Route::put('sign-in-methods/{binding}/password', SignInMethodPasswordController::class)->name('dashboard.installation.sign-in-methods.password');
            Route::post('sign-in-methods/{binding}/group-mappings', [SignInMethodGroupMappingController::class, 'store'])->name('dashboard.installation.sign-in-methods.group-mappings.store');
            Route::delete('sign-in-methods/{binding}/group-mappings/{mapping}', [SignInMethodGroupMappingController::class, 'destroy'])->name('dashboard.installation.sign-in-methods.group-mappings.destroy');
        });
        Route::middleware('stepup:'.Capability::InstallationSettingsUpdate->value)->group(function (): void {
            Route::post('theme', [InstallationThemeController::class, 'store'])->name('dashboard.installation.theme.draft');
            Route::post('theme/revisions/{revision}/publish', InstallationThemePublicationController::class)->name('dashboard.installation.theme.publish');
            Route::post('theme/assets', InstallationThemeAssetUploadController::class)->name('dashboard.installation.theme.assets');
            Route::put('mcp', [McpController::class, 'update'])->name('dashboard.installation.mcp.update');
            Route::post('mcp/blocks', [McpController::class, 'store'])->name('dashboard.installation.mcp.blocks.store');
            Route::delete('mcp/blocks/{block}', [McpController::class, 'destroy'])->name('dashboard.installation.mcp.blocks.destroy');
        });
    });

/*
| §8.2.4 invitation acceptance (O-01, RM-22). Reachable signed out,
| because the person accepting may not have an account yet; the controller
| decides what each case may do. Throttled although a code is 256 bits of
| CSPRNG output, because an endpoint that creates accounts should never be
| the cheapest one to hammer.
*/
Route::get('invitations/{code}', [InvitationAcceptanceController::class, 'show'])
    ->middleware('throttle:invitation_show')
    ->name('invitations.show');
Route::post('invitations/{code}', [InvitationAcceptanceController::class, 'store'])
    ->middleware('throttle:invitation_accept')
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
| one file would answer every `robots.txt` request on every host of the
| installation, shadowing §8.11.6's per-mount file completely: the preview
| hosts and serving aliases that must say `Disallow: /` would say the
| opposite. It is deleted, which is why this route and the apex ones exist.
|
| Nothing on the dashboard should be indexed. It is an application: every path
| is either a credential page or behind one.
*/
Route::get('/robots.txt', DisallowCrawlingController::class)
    ->name('dashboard.robots');

/*
| RM-314: the installation's security.txt, on the dashboard host. It is a
| route rather than a file in the document root so that documentation hosts,
| customers' own domains included, do not answer with it.
| SecurityTxtController says why.
*/
Route::get('/.well-known/security.txt', SecurityTxtController::class)
    ->name('dashboard.security_txt');

/*
| 🛑 `/login` and `/user/confirm-password` are registered by FORTIFY, not here.
|
| A `/login` here would be live beside Fortify's, both named `login`, and
| `route('login')` would resolve to whichever registered last. The §8.13.3 and
| §8.13.5 middleware both redirect by name, so the destination of a session
| expiry would be a matter of registration order. The same holds for
| `password.confirm`.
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
// SeverOpener on every step of the reader handoff (RM-490, §14.1).
Route::middleware(['auth', SeverOpener::class])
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
| 🛑 `password.confirm`, because every endpoint this page calls has it. They
| answer 423 to a script, which can offer no way on. Here the same check sends
| the person to confirm and brings them back, and the page comes here again when
| the five minutes run out while it is open (RM-474).
*/
Route::middleware(['auth', 'password.confirm'])
    ->get('account/two-factor', MfaEnrolmentController::class)
    ->name('mfa.enrol');

/*
| RM-318 (§17 P48): the person's own account. `auth` only, like enrolment:
| an account belongs to no organisation. It renders; the changes go to
| Fortify's endpoints, which carry the rules (see the controller).
*/
Route::middleware(['auth'])
    ->get('account', AccountController::class)
    ->name('account');
// §8.24.13: a person disconnects their own AI applications.
Route::middleware(['auth'])
    ->delete('account/agents/{connection}', [AccountAgentsController::class, 'destroy'])
    ->name('account.agents.destroy');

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
| 🛑 One callback for each binding, whatever custom domain the reader came from:
| ADR 0008 measured that "the identity provider never learns which host began the
| flow", so a domain never appears here. The binding does, and only to be
| compared with the one the stored request names (RM-439): an answer that comes
| to another binding's address is from another provider. It never chooses a
| binding. The start leg takes none at all, because a reader who could name one
| could have DocUp conduct a login against another tenant's.
*/
Route::get('_/auth/oidc/start', OidcStartController::class)->middleware([SeverOpener::class, 'throttle:reader_sign_in'])->name('reader.oidc.start');
Route::get('_/auth/oidc/callback/{answeredAt?}', OidcCallbackController::class)
    ->middleware([SeverOpener::class, 'throttle:reader_sign_in'])
    ->whereUuid('answeredAt')
    ->name('reader.oidc.callback');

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

| 🛑 **AMENDED (2026-11-08): the exemption named the wrong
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
| 🛑 **The suite cannot see it.** `PreventRequestForgery::handle()`
| skips validation outright when `runningUnitTests()` is true, which it is
| for the whole suite — so an ACS test passes against a route that would
| refuse every genuine identity-provider POST in production with a 419. A status-code test can never catch this; the assertion that does is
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
Route::get('_/auth/ldap', [LdapSignInController::class, 'create'])->middleware([SeverOpener::class, 'throttle:reader_sign_in'])->name('reader.ldap.create');
Route::post('_/auth/ldap', [LdapSignInController::class, 'store'])->middleware([SeverOpener::class, 'throttle:reader_sign_in'])->name('reader.ldap.store');

/*
| 🛑 §8.12.16's credential page for the `password` driver (RM-51
| C-05): the LDAP page's shape, for its reasons — on the dashboard host
| (§8.14.12), unauthenticated, CSRF kept, no `{binding}` or `{project}`
| segment. The documentation origin's 401 reaches it through `/_/auth/start`.
*/
Route::get('_/auth/password', [PasswordSignInController::class, 'create'])->middleware([SeverOpener::class, 'throttle:reader_sign_in'])->name('reader.password.create');
Route::post('_/auth/password', [PasswordSignInController::class, 'store'])->middleware([SeverOpener::class, 'throttle:reader_sign_in'])->name('reader.password.store');

Route::get('_/auth/saml/start', SamlStartController::class)->middleware([SeverOpener::class, 'throttle:reader_sign_in'])->name('reader.saml.start');
/*
| 🛑 The ACS runs without the session, not only without CSRF (RM-361). The
| identity provider's auto-submitted form is a cross-site POST, so the
| browser's `SameSite=Lax` session cookie never arrives with it. A session
| started here would be a new, empty one whose `Set-Cookie` replaced the
| browser's own: a dashboard user signed out by signing in to documentation,
| and an agent's pending authorization (§8.24.8) lost on the way back. The
| ACS reads nothing from a session; the exchange row is its state.
*/
Route::post('_/auth/saml/acs', SamlAcsController::class)
    ->withoutMiddleware('web')
    ->middleware(['docup.trust_proxies', 'docup.security_headers', 'docup.dashboard_host', 'docup.maintenance', SeverOpener::class, 'throttle:reader_sign_in'])
    ->name('reader.saml.acs');

Route::middleware(['auth', 'tenant'])
    ->prefix('o/{organisation}')
    ->name('organisations.')
    ->group(function (): void {
        // RM-318 (§17 P48): the organisation's front page.
        Route::get('/', OrganisationOverviewController::class)->name('overview');

        // RM-325 (§17 P48 D2b): the top bar's search, inside this organisation.
        Route::get('search', OrganisationSearchController::class)->name('search');

        // §8.24.1: whether AI agents may read this organisation's documentation.
        Route::get('agents', [OrganisationAgentsController::class, 'show'])->name('agents');
        Route::put('agents', [OrganisationAgentsController::class, 'update'])
            ->middleware('stepup:'.Capability::OrganisationUpdate->value)
            ->name('agents.update');
        // §8.24.14: how much agents read, never what they asked.
        Route::get('agents/usage', [AgentUsageController::class, 'index'])->name('agents.usage');
        /*
         * §8.24.11 and §8.24.13. Widening who may connect takes §8.13.5's
         * sensitive window; removing and disconnecting only narrow, and take none.
         */
        Route::middleware('stepup:'.Capability::OrganisationUpdate->value)->group(function (): void {
            Route::put('agents/policy', [AgentClientPolicyController::class, 'update'])->name('agents.policy.update');
            Route::put('agents/identity-provider', [AgentIdentityProviderController::class, 'update'])->name('agents.identity-provider.update');
            Route::put('agents/approvals/{approval}', [AgentApprovalsController::class, 'update'])->name('agents.approvals.update');
            Route::post('agents/clients', [AgentClientsController::class, 'store'])->name('agents.clients.store');
        });
        Route::delete('agents/clients/{client}', [AgentClientsController::class, 'destroy'])->name('agents.clients.destroy');
        Route::delete('agents/connections/{connection}', [AgentConnectionsController::class, 'destroy'])->name('agents.connections.destroy');

        Route::get('projects', [ProjectController::class, 'index'])->name('projects.index');

        /*
         * 🛑 §8.13.6's tokens, the person's own (§17 P48 D3; RM-320). Creating
         * and rotating hand out a secret, so they take §8.13.5's sensitive
         * window; revoking only narrows access and takes none.
         */
        Route::get('tokens', [ApiTokensController::class, 'index'])->name('tokens.index');
        Route::middleware('stepup:'.Capability::TokenMint->value)->group(function (): void {
            Route::post('tokens', [ApiTokensController::class, 'store'])->name('tokens.store');
            Route::post('tokens/{token}/rotate', ApiTokenRotationController::class)->name('tokens.rotate');
        });
        Route::delete('tokens/{token}', [ApiTokensController::class, 'destroy'])->name('tokens.destroy');

        // §8.22.5's chain, read-only, for `audit.read` (§17 P48 D3; RM-320).
        Route::get('audit', AuditLogController::class)->name('audit');

        /*
         * §8.2.3's teams (RM-320): read with `organisation.view`, changed
         * with `organisation.team.manage` in §8.13.5's routine window, as
         * the API splits them.
         */
        /*
         * §8.10: every domain the organisation holds (RM-320). Changed with
         * `organisation.domain.manage` in §8.13.5's five-minute window, as
         * the project's domains page is, for the reason given there.
         */
        Route::get('domains', [OrganisationDomainsController::class, 'index'])->name('domains.index');
        Route::middleware('stepup:'.Capability::OrganisationDomainManage->value)->group(function (): void {
            Route::post('domains', [OrganisationDomainsController::class, 'store'])->name('domains.store');
            Route::post('domains/{domain}/verify', OrganisationDomainVerificationController::class)->name('domains.verify');
            Route::delete('domains/{domain}', [OrganisationDomainsController::class, 'destroy'])->name('domains.destroy');
        });

        /*
         * §8.2.3, §8.2.4, §12.1: the organisation's people, their roles and
         * its invitations (RM-320), split as /api/v3/role-assignments and
         * /api/v3/invitations split them.
         */
        Route::get('members', [MembersController::class, 'index'])->name('members.index');
        Route::middleware('stepup:'.Capability::OrganisationRoleAssign->value)->group(function (): void {
            Route::post('members/roles', [MemberRolesController::class, 'store'])->name('members.roles.store');
            Route::delete('members/roles/{role}', [MemberRolesController::class, 'destroy'])->name('members.roles.destroy');
        });
        Route::middleware('stepup:'.Capability::OrganisationMemberInvite->value)->group(function (): void {
            Route::post('members/invitations', [InvitationsController::class, 'store'])->name('members.invitations.store');
            Route::delete('members/invitations/{invitation}', [InvitationsController::class, 'destroy'])->name('members.invitations.destroy');
        });

        Route::get('teams', [TeamsController::class, 'index'])->name('teams.index');
        Route::get('teams/{team}', [TeamsController::class, 'show'])->name('teams.show');
        Route::middleware('stepup:'.Capability::OrganisationTeamManage->value)->group(function (): void {
            Route::post('teams', [TeamsController::class, 'store'])->name('teams.store');
            Route::patch('teams/{team}', [TeamsController::class, 'update'])->name('teams.update');
            Route::delete('teams/{team}', [TeamsController::class, 'destroy'])->name('teams.destroy');
            Route::post('teams/{team}/members', [TeamMembersController::class, 'store'])->name('teams.members.store');
            Route::delete('teams/{team}/members/{member}', [TeamMembersController::class, 'destroy'])->name('teams.members.destroy');
        });

        /*
         * §8.19.4's outgoing webhooks (§17 P48 D3; RM-320). Read with
         * `organisation.view`; every change, the replay included, in the
         * routine step-up window of `organisation.webhook.manage`: a replay
         * sends a body to a third party, as registering the address does.
         */
        /*
         * §8.14.1's organisation rung (RM-660): the theme and locks every
         * project here inherits. Read and written with `organisation.update`,
         * as on API v3; every write in its step-up window, as a project
         * theme's is, because a publish restyles every project at once.
         */
        /*
         * §8.12.3 (RM-411): the organisation's own sign-in methods, which serve
         * every project in it, and their group mappings (RM-817). Read and
         * written with `organisation.update`, as on API v3; every write in its
         * step-up window, because one changes who may read every project here.
         */
        Route::get('sign-in-methods', [SignInMethodsController::class, 'show'])->name('sign-in-methods');
        Route::middleware('stepup:'.Capability::OrganisationUpdate->value)->group(function (): void {
            Route::post('sign-in-methods', [SignInMethodsController::class, 'store'])->name('sign-in-methods.store');
            Route::patch('sign-in-methods/{binding}', [SignInMethodsController::class, 'update'])->name('sign-in-methods.update');
            Route::delete('sign-in-methods/{binding}', [SignInMethodsController::class, 'destroy'])->name('sign-in-methods.destroy');
            Route::post('sign-in-methods/{binding}/probe', SignInMethodProbeController::class)->name('sign-in-methods.probe');
            Route::post('sign-in-methods/{binding}/test-login', SignInMethodTestLoginController::class)->name('sign-in-methods.test-login');
            Route::put('sign-in-methods/{binding}/password', SignInMethodPasswordController::class)->name('sign-in-methods.password');
            Route::post('sign-in-methods/{binding}/group-mappings', [SignInMethodGroupMappingController::class, 'store'])->name('sign-in-methods.group-mappings.store');
            Route::delete('sign-in-methods/{binding}/group-mappings/{mapping}', [SignInMethodGroupMappingController::class, 'destroy'])->name('sign-in-methods.group-mappings.destroy');
        });

        Route::get('theme', [OrganisationThemeController::class, 'show'])->name('theme');
        Route::middleware('stepup:'.Capability::OrganisationUpdate->value)->group(function (): void {
            Route::post('theme', [OrganisationThemeController::class, 'store'])->name('theme.draft');
            Route::post('theme/revisions/{revision}/publish', OrganisationThemePublicationController::class)->name('theme.publish');
            Route::post('theme/assets', OrganisationThemeAssetUploadController::class)->name('theme.assets');
        });

        Route::get('webhooks', [WebhooksController::class, 'index'])->name('webhooks.index');
        Route::get('webhooks/{endpoint}', [WebhooksController::class, 'show'])->name('webhooks.show');
        Route::middleware('stepup:'.Capability::OrganisationWebhookManage->value)->group(function (): void {
            Route::post('webhooks', [WebhooksController::class, 'store'])->name('webhooks.store');
            Route::patch('webhooks/{endpoint}', [WebhooksController::class, 'update'])->name('webhooks.update');
            Route::delete('webhooks/{endpoint}', [WebhooksController::class, 'destroy'])->name('webhooks.destroy');
            Route::post('webhooks/{endpoint}/secret', WebhookSecretController::class)->name('webhooks.secret');
            Route::post('webhooks/{endpoint}/deliveries/{delivery}/replay', WebhookReplayController::class)->name('webhooks.replay');
        });

        /*
         * §8.3's repositories, and the accounts they are read with (RM-39).
         * §8.13.5's routine window on every write: a stored token reads
         * private source for as long as it lives.
         */
        Route::get('repositories', [RepositoriesController::class, 'index'])->name('repositories.index');
        Route::middleware('stepup:'.Capability::OrganisationRepositoryManage->value)->group(function (): void {
            Route::post('repositories', [RepositoriesController::class, 'store'])->name('repositories.store');
            Route::post('repositories/{repository}/webhook', [RepositoryWebhookController::class, 'store'])->name('repositories.webhook.store');
            Route::post('source-accounts', [SourceAccountController::class, 'store'])->name('source-accounts.store');
            Route::delete('source-accounts/{account}', [SourceAccountController::class, 'destroy'])->name('source-accounts.destroy');
        });
        /*
         * 🛑 §17 P48, D2 (RM-319): creating a project. `new-project` and not
         * `projects/new`: a project's slug is the next segment after
         * `projects/`, so a page there would be shadowed by, or would shadow,
         * a project called `new`.
         *
         * §8.13.5's routine window on the write, as on every write below
         * that is not about who can read or where a project is served.
         */
        Route::get('new-project', [ProjectCreationController::class, 'create'])->name('projects.create');
        Route::post('projects', [ProjectCreationController::class, 'store'])
            ->middleware('stepup:'.Capability::ProjectCreate->value)
            ->name('projects.store');

        Route::get('projects/{project}', [ProjectController::class, 'show'])->name('projects.show');

        /*
         * §8.6's versions (D2, RM-319). Each write is the API's route of the
         * same name through the same service, and asks the capability that
         * route asks: `project.update`, but for who can read, which is
         * `project.visibility.update` in §8.13.5's five-minute window.
         */
        Route::get('projects/{project}/versions', [VersionsController::class, 'index'])->name('projects.versions.index');
        Route::middleware('stepup:'.Capability::ProjectUpdate->value)->group(function (): void {
            Route::post('projects/{project}/versions', [VersionsController::class, 'store'])->name('projects.versions.store');
            Route::patch('projects/{project}/versions/{version}', [VersionsController::class, 'update'])->name('projects.versions.update');
            Route::put('projects/{project}/versions/{version}/default', VersionDefaultController::class)->name('projects.versions.default');
            Route::delete('projects/{project}/versions/{version}', [VersionsController::class, 'destroy'])->name('projects.versions.destroy');

            // §8.5.3's build schedules (RM-418), the API's `api.v3.schedules.*` by the same service.
            Route::post('projects/{project}/schedules', [VersionScheduleController::class, 'store'])->name('projects.schedules.store');
            Route::delete('projects/{project}/schedules/{schedule}', [VersionScheduleController::class, 'destroy'])->name('projects.schedules.destroy');
        });
        Route::put('projects/{project}/versions/{version}/visibility', VersionVisibilityController::class)
            ->middleware('stepup:'.Capability::ProjectVisibilityUpdate->value)
            ->name('projects.versions.visibility');

        // §8.19.6's direct upload, by a person. The archive goes where the
        // API's upload goes: one path, so one set of rules.
        Route::post('projects/{project}/versions/{version}/uploads', VersionUploadController::class)
            ->middleware('stepup:'.Capability::ProjectVersionPublish->value)
            ->name('projects.versions.uploads.store');

        // §8.8.7's held change (RM-366), decided by whoever may publish.
        Route::post('projects/{project}/versions/{version}/held-change/{decision}', VersionHeldChangeController::class)
            ->whereIn('decision', ['approve', 'reject'])
            ->middleware('stepup:'.Capability::ProjectVersionPublish->value)
            ->name('projects.versions.held-change');

        // §8.8.5's rollback and unpin (RM-812), by whoever may roll back, as the API's are.
        Route::middleware('stepup:'.Capability::ProjectVersionRollback->value)->group(function (): void {
            Route::post('projects/{project}/versions/{version}/rollback', VersionRollbackController::class)->name('projects.versions.rollback');
            Route::delete('projects/{project}/versions/{version}/pin', [VersionPinController::class, 'destroy'])->name('projects.versions.unpin');
        });

        // RM-408: "Build now", by whoever may publish (§8.5.3's `manual` trigger).
        Route::post('projects/{project}/versions/{version}/build', VersionBuildController::class)
            ->middleware('stepup:'.Capability::ProjectVersionPublish->value)
            ->name('projects.versions.build');

        // §8.5.21, §8.5.23: every build, and each build's log. Reading only.
        Route::get('projects/{project}/builds', [BuildsController::class, 'index'])->name('projects.builds.index');
        Route::get('projects/{project}/builds/{build}', [BuildsController::class, 'show'])->name('projects.builds.show');

        /*
         * §8.10: the addresses a project is served at. 🛑 §8.13.5 names
         * domains among the changes that need a password typed in the last
         * five minutes: a hostname pointed at a project decides where its
         * pages, and a reader's session for them, are served.
         */
        Route::get('projects/{project}/domains', [DomainsController::class, 'index'])->name('projects.domains.index');
        Route::middleware('stepup:'.Capability::OrganisationDomainManage->value)->group(function (): void {
            Route::post('projects/{project}/domains', [DomainsController::class, 'store'])->name('projects.domains.store');
            Route::post('projects/{project}/domains/{domain}/verify', DomainVerificationController::class)->name('projects.domains.verify');
            Route::delete('projects/{project}/domains/mounts/{mount}', [DomainsController::class, 'destroy'])->name('projects.domains.mounts.destroy');
        });

        // 🛑 §8.13.5 puts visibility in the 5-minute step-up window: §8.2.10
        // makes this the operator's kill switch, so a session stolen an hour
        // ago must not be able to publish a private project.
        Route::patch('projects/{project}/visibility', ProjectVisibilityController::class)
            ->middleware('stepup:project.visibility.update')
            ->name('projects.visibility.update');

        // §8.7.7's loosening, offered where its absence is felt (RM-278). In
        // the same window as the switch above: it decides who reads, too.
        Route::put('projects/{project}/components/{component}/min-access', ComponentCeilingController::class)
            ->middleware('stepup:organisation.component.manage')
            ->name('projects.components.min-access');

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
            ->middleware('stepup:'.Capability::ProjectUpdate->value)
            ->name('projects.analytics.update');

        /*
         * 🛑 §8.23.4's renderer, per project and per reference, through the
         * same service as API v3's routes. `ApiReferencesController` gates
         * every verb on `project.update`.
         */
        Route::get('projects/{project}/api-references', [ApiReferencesController::class, 'show'])
            ->name('projects.api-references');

        Route::put('projects/{project}/api-references', [ApiReferencesController::class, 'update'])
            ->middleware('stepup:'.Capability::ProjectUpdate->value)
            ->name('projects.api-references.update');

        Route::put('projects/{project}/api-references/{component}/{reference}', ApiReferenceRendererController::class)
            ->middleware('stepup:'.Capability::ProjectUpdate->value)
            ->name('projects.api-references.reference');

        Route::put('projects/{project}/api-references/{component}/{reference}/try-it-out', ApiReferenceTryItOutController::class)
            ->middleware('stepup:'.Capability::ProjectUpdate->value)
            ->name('projects.api-references.try-it-out');

        /*
         * §8.24's "AI agents" page: §8.24.9's hidden-text flag first.
         * `AgentsController` gates on `project.update`.
         */
        Route::get('projects/{project}/agents', [AgentsController::class, 'show'])
            ->name('projects.agents');

        Route::put('projects/{project}/agents', [AgentsController::class, 'update'])
            ->middleware('stepup:'.Capability::ProjectUpdate->value)
            ->name('projects.agents.update');

        /*
         * 🛑 §8.14.6's draft, preview and publish, and §8.14.11's upload, on
         * the dashboard (RM-19 D1-01). The same services as API v3's
         * theme routes, so a rule cannot hold on one surface and not the
         * other; `ThemeController` gates every verb on `project.update`.
         *
         * 🛑 Every project-setting write here is in §8.13.5's step-up window
         * (RM-618): a session taken over hours after its password was typed
         * must not turn on measurement or publish a theme to every reader.
         */
        /*
         * §8.15's reader-chrome settings and §8.6.5's version order (RM-55
         * D1-03, RM-111 A-12), through Projects::update() as API v3's
         * project update is.
         */
        Route::get('projects/{project}/reader-chrome', [ReaderChromeController::class, 'show'])
            ->name('projects.reader-chrome');
        Route::patch('projects/{project}/reader-chrome', [ReaderChromeController::class, 'update'])
            ->middleware('stepup:'.Capability::ProjectUpdate->value)
            ->name('projects.reader-chrome.update');

        // §8.7.12's composition mode (RM-367), a project setting like the two above.
        Route::put('projects/{project}/composition-mode', CompositionModeController::class)
            ->middleware('stepup:'.Capability::ProjectUpdate->value)
            ->name('projects.composition-mode.update');

        // §8.5.10's opt-in for pull requests from forks (RM-416), the same kind of setting.
        Route::put('projects/{project}/fork-builds', ForkBuildsController::class)
            ->middleware('stepup:'.Capability::ProjectUpdate->value)
            ->name('projects.fork-builds.update');

        // §8.5.22's opt-in for anonymous readers of build logs (RM-845), the same kind of setting.
        Route::put('projects/{project}/anonymous-build-logs', AnonymousBuildLogsController::class)
            ->middleware('stepup:'.Capability::ProjectUpdate->value)
            ->name('projects.anonymous-build-logs.update');

        Route::get('projects/{project}/theme', [ThemeController::class, 'show'])
            ->name('projects.theme');
        Route::post('projects/{project}/theme', [ThemeController::class, 'store'])
            ->middleware('stepup:'.Capability::ProjectUpdate->value)
            ->name('projects.theme.draft');
        Route::post('projects/{project}/theme/revisions/{revision}/publish', ThemePublicationController::class)
            ->middleware('stepup:'.Capability::ProjectUpdate->value)
            ->name('projects.theme.publish');
        Route::post('projects/{project}/theme/assets', ThemeAssetUploadController::class)
            ->middleware('stepup:'.Capability::ProjectUpdate->value)
            ->name('projects.theme.assets');

        /*
         * 🛑 The Access screen (RM-2 C-01, RM-22 O-01): bindings with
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
        Route::put('projects/{project}/access/bindings/{binding}/password', AccessBindingPasswordController::class)
            ->middleware('stepup:project.visibility.update')
            ->name('projects.access.bindings.password');
        Route::delete('projects/{project}/access/bindings/{binding}', [AccessBindingController::class, 'destroy'])
            ->middleware('stepup:project.visibility.update')
            ->name('projects.access.bindings.destroy');
        // §8.12.15 (RM-373): sign every reader out, in the same step-up window as the rest of access.
        Route::post('projects/{project}/access/reader-sessions/revoke', AccessReaderSessionsController::class)
            ->middleware('stepup:project.visibility.update')
            ->name('projects.access.reader-sessions.revoke');
        Route::post('projects/{project}/access/bindings/{binding}/probe', AccessBindingProbeController::class)
            ->middleware('stepup:'.Capability::ProjectVisibilityUpdate->value)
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
         * 🛑 `stepup:5`, which {@see \App\Http\Middleware\RequireRecentAuthentication::windowFor()}
         * reads as five minutes, the window §8.12.20 needs. The control is
         * still {@see \App\Access\BreakGlass}, which reads the session stamp
         * itself; the middleware is here for the redirect to the confirmation
         * page, which is UX the service cannot provide.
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
| 🛑 `api/v3`, not `api/v1`. §8.19.1 names "REST API v3", and the number is
| not cosmetic: §3 and §20.4 make RTD compatibility a goal, so an imported CI
| script or importer looking for a v3 path should find the shape it expects
| where it expects it. Shipping v1 and v3 side by side would be two public
| contracts on day one, which §8.1.11 is precisely about not doing.
|
| These carry session authentication and a tenant in the path; the
| publish endpoints under the same prefix carry a bearer token and take their
| tenant from it (§8.19.2, §8.9.4). One API surface, two credential types — the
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
    ->middleware('stepup:'.Capability::InstallationOrganisationCreate->value)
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
