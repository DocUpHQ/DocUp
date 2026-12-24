<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

use App\Api\RateLimits;
use App\Http\Middleware\AssignRequestId;
use App\Http\Middleware\AuthenticateApiToken;
use App\Http\Middleware\DashboardMaintenance;
use App\Http\Middleware\DashboardSecurityHeaders;
use App\Http\Middleware\EnforceSessionLifetime;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RedirectForwardedPlaintext;
use App\Http\Middleware\RefuseOversizedMcpRequest;
use App\Http\Middleware\RefuseOversizedWebhook;
use App\Http\Middleware\RefuseRememberMe;
use App\Http\Middleware\RegenerateSessionOnPrivilegeChange;
use App\Http\Middleware\RequireDashboardHost;
use App\Http\Middleware\RequireMfaEnrolment;
use App\Http\Middleware\RequireRecentAuthentication;
use App\Http\Middleware\RequireTokenCapability;
use App\Http\Middleware\ResolveOrganisation;
use App\Http\Middleware\SetLocale;
use App\Http\Middleware\ThrottlePasswordResets;
use App\Http\Middleware\TrustEdgeProxies;
use App\Http\Responses\SignedOut;
use App\Support\Refusal;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Support\Facades\Route;
use Sentry\Laravel\Integration;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        /*
         * 🛑 `using:` rather than `web:` + `then:`, because the ORDER matters
         * and registration order is most of what decides matching.
         *
         * 🛑 **Most, not all.** A route that declares a **domain** is matched
         * ahead of every route that does not, whatever order they were
         * registered in; order governs only among routes that are alike in
         * that respect. The documentation groups below are all
         * domain-scoped, so order decides between them; `routes/edge.php`
         * declares a wildcard domain of its own, without which being
         * required first would mean nothing.
         *
         * The documentation routes are domain-scoped (SPEC 8.1.4) and must be
         * registered FIRST. With the dashboard first, its unconstrained `/` and
         * Fortify's unconstrained `/login` matched on documentation hosts too:
         * a reader asking a documentation host for `/` was redirected to the
         * dashboard's login page, and `/login` inside a documentation tree would
         * have served the dashboard's own form on the attacker-controlled
         * origin SPEC 8.1.4 exists to keep separate. Registering the
         * domain-scoped routes first costs nothing — they cannot match the
         * dashboard host — and closes both.
         *
         * routes/api.php is required rather than passed as `api:` so its prefix
         * and middleware come from the file. Laravel's `api:` helper applies its
         * own `api` prefix and group, which would have produced /api/api/v3 and
         * attached the stateless group to routes that declare their own —
         * SPEC 8.19.2's bearer authentication is ours, not the framework's.
         */
        using: function (): void {
            /*
             * 🛑 §8.10.18: "`/.well-known/acme-challenge/*` MUST be matched
             * **before** the documentation catch-all, the canonical redirect
             * and the HTTPS redirect." And §20.2's `/_/edge/*` pair, which
             * the proxy calls during a TLS handshake.
             *
             * 🛑 **This line is necessary and not sufficient.** Registration
             * order governs only among routes that are alike: a route
             * declaring a **domain** is matched ahead of every route that
             * does not, whatever order they were registered in. So
             * `routes/edge.php` declares a wildcard domain
             * of its own — the comment at the top of that file sets out
             * both silent failures that follow from omitting it — and this
             * `require` is what puts it first within that bucket.
             */
            require __DIR__.'/../routes/edge.php';

            /*
             * 🛑 §8.14.4's stylesheet and §8.14.11's asset host, before
             * routes/docs.php and for the same reason routes/edge.php is: both
             * files declare domains, so they are in one matching bucket and
             * registration order is what decides between them. Required after
             * the edge so an ACME challenge still wins, and before the
             * documentation catch-all so `/_/theme/<hash>.css` on a custom
             * domain is not read as a version slug — which would leave every
             * page on every custom domain unstyled while every test that used
             * the dashboard host passed.
             */
            require __DIR__.'/../routes/branding.php';

            require __DIR__.'/../routes/docs.php';

            /*
             * 🛑 The probes, outside the `web` group's session stack, with the
             * four request-shaping middleware they still need named one by
             * one (RM-169). See routes/probes.php.
             */
            Route::middleware([
                TrustEdgeProxies::class,
                DashboardSecurityHeaders::class,
                RequireDashboardHost::class,
                DashboardMaintenance::class,
            ])->group(__DIR__.'/../routes/probes.php');

            Route::middleware('web')->group(__DIR__.'/../routes/web.php');

            require __DIR__.'/../routes/api.php';

            // §8.24.2: outside the `web` group, so no session, cookie or CSRF
            // middleware can reach the MCP endpoint. See routes/mcp.php.
            require __DIR__.'/../routes/mcp.php';
        },
        commands: __DIR__.'/../routes/console.php',

        /*
         * 🛑 §8.5.22's optional WebSocket profile needs its channel
         * authorisation registered whether or not a broadcaster is
         * configured — a private channel whose callback is missing is a
         * channel Laravel refuses, which looks identical to a channel
         * nobody secured until the day somebody enables the profile and
         * it does not work. Registering it costs one closure and keeps
         * the boundary in the repository rather than in the overlay.
         */
        channels: __DIR__.'/../routes/channels.php',
        // No `health:`: it is ignored when `using:` is given, as here (routes/probes.php, RM-808 B24-10).
    )
    /*
     * Listeners are registered by hand in AppServiceProvider, each beside the
     * reason it exists. Discovery registered every class in app/Listeners a
     * second time, so each ran twice per event. That is harmless for a session
     * stamp, but an audit listener run twice writes two rows for one change
     * (§8.22.4).
     */
    ->withEvents(discover: false)
    ->withMiddleware(function (Middleware $middleware): void {
        /*
         * RM-329: a signed-in person who opens a guest page (the sign-in
         * page, say) goes where signing in would have taken them. Laravel's
         * default is the route named `dashboard`, which is the list of
         * organisations rather than their own.
         */
        $middleware->redirectUsersTo(fn (): string => route('dashboard.start'));

        /*
         * 🛑 SPEC 15.1's correlation identifier, GLOBAL and prepended.
         *
         * Global because every origin logs - the documentation hosts, the
         * dashboard, the API, the ACME challenge path - and an identifier that
         * only some requests carry is one an operator stops quoting. Group
         * registration would have given it to the dashboard and silently
         * omitted routes/docs.php, routes/edge.php and routes/branding.php,
         * which are required outside the `web` group (see the `using:` block).
         *
         * Prepended because anything in the stack may log or refuse, and an
         * identifier assigned after the refusal is absent from the one line an
         * operator will go looking for.
         */
        $middleware->prepend([
            AssignRequestId::class,

            /*
             * 🛑 S2-22 (RM-191): ahead of ValidatePostSize, TrimStrings and
             * ConvertEmptyStringsToNull, because the last two decode a JSON
             * body to walk its strings, which reads all of it. After the
             * request id, so its refusal is logged under one.
             */
            RefuseOversizedWebhook::class,

            // §8.24.3's 64 KiB, for the same reason and in the same place.
            RefuseOversizedMcpRequest::class,

            /*
             * 🛑 §8.10.18's HTTPS redirect for plaintext the edge handed on
             * because it carried X-Forwarded-Proto (RM-311). Global, because
             * the asset host's routes carry no TrustEdgeProxies, and early, so
             * nothing is served over plaintext before it decides.
             */
            RedirectForwardedPlaintext::class,
        ]);

        /*
         * S2-22 (RM-191), continued.
         *
         * The two string middlewares then skip the webhook path altogether.
         * The HMAC is over the raw body, the ingestor parses that body
         * itself, and nothing on the path reads `input()`, so trimming it
         * would do nothing except read a chunked body that declared no
         * length, unbounded, before the controller's bounded read.
         */
        $middleware->trimStrings(except: [
            static fn (Request $request): bool => $request->is(RefuseOversizedWebhook::PATH),
            // §8.24.3: the MCP controller reads its body raw, as JSON-RPC.
            static fn (Request $request): bool => $request->is(RefuseOversizedMcpRequest::PATH),
            /*
             * §8.24.10: RFC 6749 returns `state` "exactly" as the client sent
             * it, and compares PKCE verifiers and secrets byte for byte. A
             * trimmed parameter is a different parameter.
             */
            static fn (Request $request): bool => $request->is('oauth/*'),
        ]);
        $middleware->convertEmptyStringsToNull(except: [
            static fn (Request $request): bool => $request->is(RefuseOversizedWebhook::PATH),
            static fn (Request $request): bool => $request->is(RefuseOversizedMcpRequest::PATH),
            static fn (Request $request): bool => $request->is('oauth/*'),
        ]);

        // 🛑 One call. Two separate web(append:) calls did not accumulate — the
        // second replaced the first, so EnforceSessionLifetime silently never
        // ran and every §8.13.3 expiry test returned 200. The failure mode is
        // the dangerous direction: a session control that is configured,
        // reviewed, and absent at runtime.
        /*
         * 🛑 PREPENDED, because everything that reads `$request->ip()` or
         * `getHost()` must run after it — §8.12.17's `ip_allowlist` gate and
         * §8.9.3's host resolution both do. Appending it would leave the first
         * middleware in the group reading the edge's address.
         */
        $middleware->web(prepend: [
            TrustEdgeProxies::class,
            /*
             * 🛑 §8.14.16's nonce CSP, anti-framing and HSTS (D1-02
             * and S2-21). Outermost after the proxy resolution, so every
             * dashboard response carries them, a refusal by the two below
             * included, and after it because HSTS asks whether the request
             * arrived over TLS, which only the edge knows.
             */
            DashboardSecurityHeaders::class,
            /*
             * 🛑 §8.9.5's literal host check (S2-02), on the
             * dashboard group and the API group and nowhere else. Inside the
             * headers, so its refusal carries them; ahead of everything else,
             * so a request for the dashboard on any other host is refused
             * before anything here spends work on it; and after
             * TrustEdgeProxies for the ordering argument above.
             */
            RequireDashboardHost::class,
            /*
             * 🛑 §15.3's maintenance mode, on the DASHBOARD group and nowhere
             * else. That placement is the mechanism: routes/docs.php,
             * routes/edge.php and routes/branding.php are required outside this
             * group, so documentation, the ACME challenge path and the theme
             * stylesheet keep serving while the dashboard is 503. Laravel's own
             * PreventRequestsDuringMaintenance is global and would take all of
             * them down, which §15.3 forbids in as many words.
             *
             * Early in the group, because a 503 should cost nothing: there is
             * no reason to start a session or resolve a tenant for a request
             * that is about to be refused, and during an upgrade the session
             * store may be mid-migration. After TrustEdgeProxies only because
             * of the ordering argument above it.
             */
            DashboardMaintenance::class,
        ]);

        $middleware->web(append: [
            HandleInertiaRequests::class,
            SetLocale::class,
            // §8.13.3: on the whole group, because an idle or expired session
            // must end on ANY request, not only the routes someone remembered.
            EnforceSessionLifetime::class,
            // §8.13.3's privilege-change regeneration (RM-79): the
            // permission epoch "compared on every request", so the whole group
            // for the same reason. After the lifetime check, because an
            // expired session is ended rather than given a new identifier.
            RegenerateSessionOnPrivilegeChange::class,
            // 🛑 §8.13.4, on the whole group for the same reason and with the
            // same failure mode: a person whose role obliges MFA must be held
            // on ANY authenticated request, not on the routes somebody
            // remembered to decorate. A per-route alias would be a list that
            // the next phase's new page is missing from — and the symptom would
            // be an administrator using the dashboard without a second factor,
            // which looks exactly like it working.
            //
            // It no-ops when there is no dashboard `User`, which is every
            // documentation-origin route: §8.12.1 keeps the two principal
            // populations disjoint, so a reader is never `$request->user()`.
            RequireMfaEnrolment::class,
            // 🛑 RM-105 (S1-06): a changed password ends every OTHER session.
            // Laravel's own check: the session carries a keyed hash of the
            // password, and a session whose hash no longer matches is signed
            // out on its next request, whatever the session driver. The
            // request that changes the password re-stamps its own session
            // afterwards, so the person who changed it stays signed in.
            AuthenticateSession::class,
            // RM-67 (S1-05): a per-address limit on the reset endpoints, by
            // route name so that `route:cache` cannot drop it.
            ThrottlePasswordResets::class,
            // RM-623: no sign-in is remembered; see the class for why.
            RefuseRememberMe::class,
        ]);

        /*
         * 🛑 §8.9.5: `allowSameSite: false`, stated rather than defaulted
         * (RM-46, B-23). The documentation origin and the dashboard's are
         * siblings under one site (§8.9.2), and a documentation page runs
         * whatever script its author wrote. With same-site allowed, that
         * script could POST to the dashboard and pass on `Sec-Fetch-Site`
         * alone, with no token. Laravel's default is the same today. A
         * framework upgrade can change a default; it does not edit this.
         */
        $middleware->preventRequestForgery(originOnly: false, allowSameSite: false);

        // 🛑 An alias, not appended globally. Declaring the §8.2.1 tenancy
        // context on every request would mean guessing a tenant for routes
        // that have none — login, the health check — and a guessed tenant is
        // the failure the context throws to prevent. Routes opt in.
        $middleware->alias([
            /*
             * §15.3's maintenance mode for the API group. The dashboard gets it
             * from the `web` group above; routes/api.php declares its own
             * middleware (the `api:` helper is deliberately unused - see the
             * `using:` block), so it names this alias instead. 🛑 The API writes
             * - it publishes versions and rolls back pointers - so it goes down
             * with the dashboard. Documentation reads do not pass through here.
             */
            'docup.maintenance' => DashboardMaintenance::class,
            // RM-69 (S1-09): routes/api.php names it first, before anything reads the client's address.
            'docup.trust_proxies' => TrustEdgeProxies::class,
            // §8.9.5 (S2-02): routes/api.php names it after the proxy trust and the headers.
            'docup.dashboard_host' => RequireDashboardHost::class,
            // §8.14.16 (D1-02, S2-21): routes/api.php names it first.
            'docup.security_headers' => DashboardSecurityHeaders::class,
            'tenant' => ResolveOrganisation::class,
            'stepup' => RequireRecentAuthentication::class,
            // SPEC 8.19.2: bearer tokens. An alias for the same reason `tenant`
            // is one - the API declares its own authentication and the web
            // group must not inherit it.
            'api.token' => AuthenticateApiToken::class,
            'token.can' => RequireTokenCapability::class,
        ]);

        /*
         * 🛑 And it MUST run before SubstituteBindings.
         *
         * Route-model binding resolves `{project}` through the §8.2.1 global
         * scope, which is what makes §8.2.2's "404, never 403" free. But
         * SubstituteBindings sits in the `web` group, so by default it runs
         * BEFORE route middleware like `tenant` — binding happened with no
         * context declared, and every request died with
         * TenancyContextMissing instead of resolving.
         *
         * Worth noting how that failed: loudly, with a 500, because the context
         * throws when undeclared. Had it failed open it would have bound the
         * project from the whole table and served another tenant's row — the
         * exact leak this phase exists to prevent, caused by middleware
         * ordering and invisible in every test that did not cross a tenant
         * boundary.
         */
        $middleware->prependToPriorityList(
            before: SubstituteBindings::class,
            prepend: ResolveOrganisation::class,
        );

        /*
         * 🛑 The API middleware is deliberately NOT in the priority list.
         *
         * Adding AuthenticateApiToken to it looked like the same fix, and it
         * was the opposite: the priority list re-sorts every middleware on the
         * route, which hoisted `throttle:api` ahead of authentication. The
         * limiter then never saw a token, so SPEC 8.19.2's per-token limit
         * silently degraded to the anonymous per-IP one on every request — a
         * control that is configured, reviewed and not doing its job, which is
         * the failure mode this file already carries two other warnings about.
         *
         * The API routes need no help with ordering: they declare
         * `['api.token', 'throttle:api']` and carry no SubstituteBindings,
         * because the publish controller resolves its own models (so that one
         * 404 covers every out-of-reach case, per SPEC 8.2.2).
         */

        /*
         * 🛑 SPEC 8.9.5 / 9.3.8: no `trustHosts()` here, deliberately (Phase
         * 38, S2-02). It was here, with the dashboard origin and Laravel's
         * default `subdomains: true`. Symfony compiles each entry as an
         * unanchored pattern whose dots match any character, so look-alike
         * hosts and every subdomain of APP_URL were trusted; and being global,
         * it judged the documentation hosts too, none of which was listed, so
         * outside `local` every documentation request 404ed. The dashboard and
         * the API now compare the host as a literal in RequireDashboardHost,
         * on their own groups; the documentation resolves its hosts through
         * the routing snapshot, where an unknown host is SPEC 8.9.3's 404.
         */
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        /*
         * SPEC 15.1, RM-375: an unhandled exception is also reported to
         * Sentry. With no DOCUP_SENTRY_DSN the SDK has no destination and
         * this sends nothing; with one, the event is cleaned by
         * App\Logging\SentryEvents and sent by App\Egress\SentryTransport.
         */
        Integration::handles($exceptions);

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        /*
         * 🛑 §8.19.1's refusals, rendered in ONE place.
         *
         * Every service in this repository that declines a write throws a
         * {@see Refusal} carrying a stable, namespaced identifier — the same
         * identifier §9.4's abuse corpus states its expectations as. The API
         * turns that into `{"error": "<identifier>"}` with a 422, and it does
         * it here rather than in each controller because the alternative is a
         * `catch` in sixty methods: the one that gets forgotten answers 500 for
         * a refusal the service stated perfectly well, and a 500 is the answer
         * a caller retries.
         *
         * 🛑 **The identifier only.** The exception *message* may carry detail
         * a service assembled for an operator reading a log — a path, a
         * resolver answer, a hostname somebody else owns — and this response
         * goes to whoever holds the token. So the body carries the contract and
         * nothing else; a refusal with something safe to say to a caller says
         * it through `userMessage()`, which is a deliberate act.
         *
         * 422 is the default because a refusal is a well-formed request the
         * rules decline — §8.20.2's own example of the shape. A controller
         * needing a different status catches locally, which is visible at the
         * call site rather than hidden in a mapping table here.
         *
         * 🛑 Scoped to `api/v3` deliberately. A `Refusal` escaping a dashboard
         * page must render as a page, not as JSON: the two credential families
         * have two audiences, and this is the API's contract, not the
         * application's error handling.
         */
        /*
         * 🛑 §8.19.2's 429, with a stable identifier (§8.19.1).
         *
         * Laravel already attaches `Retry-After` and the `X-RateLimit-*`
         * headers, which is the half of §8.19.2 that needed no code. The half
         * that did is the body: the framework's is `{"message": "Too Many
         * Attempts."}`, and a message is prose — reworded, localised or
         * changed by an upgrade. §8.19.1's contract is an `error` a caller
         * branches on, and a client that cannot tell "slow down" from "your
         * request was malformed" retries the one it should not.
         *
         * 🛑 The headers are carried through rather than rebuilt. `Retry-After`
         * is the whole of what makes a 429 actionable, and a hand-built
         * response that dropped it would satisfy every assertion about the
         * body while leaving a caller to guess — which is a retry storm
         * against an installation that is already refusing.
         *
         * Scoped to the programmatic endpoints for the reason the refusal handler is: the
         * dashboard's 429 must render as a page.
         */
        $exceptions->render(function (ThrottleRequestsException $throttled, Request $request): ?JsonResponse {
            // §8.24.15: the MCP and token endpoints are called by programs too, never by a page.
            $agent = $request->is('mcp/*', 'oauth/token', 'oauth/revoke');

            if (! $agent && ! $request->is('api/v3/*') && ! $request->is('api/v3')) {
                return null;
            }

            return new JsonResponse(
                [
                    'error' => RateLimits::REFUSAL,
                    'message' => $agent
                        ? 'Too many requests. See the Retry-After header.'
                        : 'Too many requests. See the Retry-After header, and GET /api/v3 for the limits.',
                ],
                429,
                $throttled->getHeaders(),
            );
        });

        /*
         * RM-344: a dashboard page whose session has already ended (signed
         * out in another tab, or ended by the idle limit before this click)
         * goes to the sign-in page. Without this an Inertia request counts as
         * one that expects JSON, gets a bare 401, and Inertia draws that over
         * the whole page.
         */
        $exceptions->render(function (AuthenticationException $unauthenticated, Request $request): ?Response {
            if (! $request->headers->has('X-Inertia') || ! $request->hasSession()) {
                return null;
            }

            return SignedOut::toSignIn($request, SignedOut::ENDED);
        });

        $exceptions->render(function (Refusal $refused, Request $request): ?JsonResponse {
            if (! $request->is('api/v3/*')) {
                return null;
            }

            $body = ['error' => $refused->identifier()];

            if (method_exists($refused, 'userMessage')) {
                $message = $refused->userMessage();

                if (is_string($message) && $message !== '') {
                    $body['message'] = $message;
                }
            }

            return new JsonResponse($body, 422);
        });
    })->create();
