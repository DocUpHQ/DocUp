<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Providers;

use App\Api\RateLimits;
use App\Auth\OrganisationContext;
use App\Auth\Providers\Oidc\IdentityAssertionVerifier;
use App\Branding\Assets\AssetStore;
use App\Branding\StylesheetStore;
use App\Domains\DomainVerifier;
use App\Egress\MeilisearchTransport;
use App\Enums\LimiterName;
use App\Features\Features;
use App\Http\Middleware\AuthenticateApiToken;
use App\Limits\LimiterRegistry;
use App\Listeners\RecordAccountEvent;
use App\Listeners\RecordFailedSignIn;
use App\Listeners\StampAuthenticatedSession;
use App\Listeners\StampSecondFactor;
use App\Listeners\TellAccountHolder;
use App\Logging\RequestId;
use App\Mcp\AgentAccess;
use App\Mcp\McpAuthenticator;
use App\Mcp\McpCatalogue;
use App\Mcp\McpTools;
use App\Mcp\OAuthTokenResolver;
use App\Mcp\ReaderTokenResolver;
use App\Metrics\Stopwatch;
use App\Models\ApiToken;
use App\Notifications\AttachUnsubscribeHeader;
use App\OAuth\AgentConsent;
use App\OAuth\AuthorizationPrompt;
use App\OAuth\ClientDirectory;
use App\OAuth\Clients;
use App\OAuth\ConsentScreen;
use App\OAuth\OAuthIssuer;
use App\OAuth\SignInPrompt;
use App\Operations\DevelopmentServices;
use App\Operations\ScheduleHealth;
use App\Retention\Retention;
use App\Retention\RetentionClass;
use App\Search\Engines\MeilisearchEngine;
use App\Search\Engines\MysqlFulltextEngine;
use App\Search\SearchDriver;
use App\Search\SearchEngine;
use App\Search\SearchPlaces;
use App\Search\SearchTransport;
use App\Session\SessionManager;
use App\Support\LimiterAddress;
use App\Support\Origins;
use App\Support\TrustedProxies;
use App\Unsafe\UnsafeMode;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Auth\Events\PasswordResetLinkSent;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Markdown;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Laravel\Fortify\Events\RecoveryCodesGenerated;
use Laravel\Fortify\Events\TwoFactorAuthenticationConfirmed;
use Laravel\Fortify\Events\TwoFactorAuthenticationDisabled;
use Laravel\Fortify\Events\TwoFactorAuthenticationEnabled;
use Laravel\Fortify\Events\TwoFactorAuthenticationFailed;
use Laravel\Fortify\Events\ValidTwoFactorAuthenticationCodeProvided;

final class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        /*
         * §8.24's MCP server. The catalogue is the tools and resources; the
         * authenticator asks each kind of bearer token in turn (§8.24.8).
         */
        $this->app->bind(McpCatalogue::class, McpTools::class);
        $this->app->bind(McpAuthenticator::class, static fn ($app): McpAuthenticator => new McpAuthenticator([
            $app->make(OAuthTokenResolver::class),
            $app->make(ReaderTokenResolver::class),
        ]));

        /*
         * §8.24.10's three steps, each behind an interface so a test can stand
         * in one without the others: who the client is, how its reader signs
         * in, and what they are asked to agree to.
         */
        $this->app->bind(ClientDirectory::class, Clients::class);
        $this->app->bind(AuthorizationPrompt::class, SignInPrompt::class);
        $this->app->bind(AgentConsent::class, ConsentScreen::class);

        /*
         * 🛑 §20.3's application-log period, enforced by the daily channel's
         * rotation (RM-59). The registry is the one place the figure and its
         * 7..400 clamp live, and config/logging.php cannot ask it, because
         * config files load before anything that could. Set here, in
         * register(), so it is in place before the first record is written
         * and the channel is built. Before this, `LOG_DAILY_DAYS` (14) decided
         * and nothing read DOCUP_LOG_RETENTION_DAYS at all.
         */
        config(['logging.channels.daily.max_files' => (new Retention)->days(RetentionClass::ApplicationLogs)]);

        /*
         * 🛑 The session manager that keeps binary strings through JSON
         * session serialization. Without it the signed-in person's
         * raw 16-byte key came back corrupted on the request after sign-in,
         * and nobody could use the dashboard. {@see \App\Session\BinarySafeJson} has the
         * whole story. Rebinding `session` reaches every consumer, because
         * the framework aliases `Illuminate\Session\SessionManager` to it.
         */
        $this->app->singleton('session', static fn (Application $app): SessionManager => new SessionManager($app));

        /*
         * 🛑 One instance per container, and NOT a static (§8.2.1, §12.1).
         *
         * §12.1 rejects `spatie/laravel-permission` partly because its teams
         * mode carries "a single ambient integer team id with a documented
         * ordering gotcha in queued jobs": a worker handles jobs for many
         * tenants in sequence, so ambient state set by one job is still set
         * when the next begins. Resolving this from the container keeps the
         * declaration an explicit act rather than process-wide state, and
         * because the undeclared state throws, a job that forgets to declare
         * one fails on its first query instead of quietly reading the previous
         * job's tenant.
         */
        $this->app->singleton(OrganisationContext::class);

        /*
         * §8.22.10's registry, a singleton because it caches a resolution per
         * request. A flag resolved twice in one request must give the same
         * answer: half a page rendered with a capability on and half with it
         * off is a bug nobody can reproduce.
         */
        $this->app->singleton(Features::class);

        /*
         * 🛑 §15.1's latency accumulator, a singleton because the whole point
         * is that several collaborators in one request add to ONE total. The
         * controller measures the grammar and `ReaderGate` measures the
         * decision; if each resolved its own instance, `RecordServingMetrics`
         * would flush an empty third one and both histograms would stay at
         * zero for ever — a metric that is configured, reviewed and silently
         * absent, which is the failure mode §15.1 exists to remove.
         *
         * Request-scoped by binding shape under php-fpm, and drained on read so
         * that §11.3's optional Octane profile cannot carry one request's
         * measurements into the next. {@see Stopwatch} says more.
         */
        $this->app->singleton(Stopwatch::class);

        /*
         * 🛑 SPEC 15.1's correlation identifier, bound **scoped** and not
         * singleton. Under php-fpm the two are identical - one resolution per
         * request - so the distinction only shows up in the process this
         * identifier exists to serve: the queue worker, which is one PHP
         * process running thousands of builds. Laravel forgets scoped
         * instances between jobs, so each build gets its own; a singleton
         * would stamp the FIRST job's identifier onto every later one and
         * join unrelated builds in the aggregator. Correlation that is
         * confidently wrong is worse than correlation that is absent, because
         * an operator acts on it. {@see RequestId} says more.
         */
        $this->app->scoped(RequestId::class);

        /*
         * 🛑 §8.14.11's and §8.14.4's stores, bound to the `theme-assets`
         * disk — because the container cannot guess which one.
         *
         * Both take an `Illuminate\Contracts\Filesystem\Filesystem`, and
         * without these bindings the container resolves that contract to the
         * **default** disk. The symptom is a controller that reads from
         * `storage/app/private` while the pipeline writes to the branding
         * store: every upload succeeds, every logo 404s, and nothing is logged
         * as wrong. Found by the first test that fetched an asset through the
         * route rather than through the store.
         *
         * Bound by their own class names rather than by contextual binding on
         * each controller, so a second caller cannot acquire a differently
         * configured store.
         */
        $this->app->bind(AssetStore::class, static fn (): AssetStore => AssetStore::make());
        $this->app->bind(StylesheetStore::class, static fn (): StylesheetStore => StylesheetStore::make());

        /*
         * 🛑 §8.10.4's proof of control, built from the installation's **own**
         * configuration — the same reason the two stores above are bound by
         * class name rather than contextually. A verifier a caller could
         * influence is a verifier that proves nothing, and the whole output of
         * §8.10.4 is "this organisation may serve this hostname".
         *
         * Bound rather than constructed inside the endpoint, because
         * `DomainVerifier::fromConfig()` called in a controller is a seam a
         * test cannot reach: proving a hostname needs two agreeing resolvers
         * that both see a record, which only a fake can arrange. The binding
         * keeps the production path identical and gives a test one place to
         * substitute — and §8.10.6's re-verification job, which already
         * constructs its own, is unaffected.
         */
        $this->app->bind(DomainVerifier::class, static fn (): DomainVerifier => DomainVerifier::fromConfig());

        /*
         * 🛑 §8.16.1's seam, bound to the configured driver.
         *
         * > "Search MUST sit behind one `SearchEngine` seam with MySQL InnoDB
         * > FULLTEXT as the shipped default … and **Meilisearch** selectable by
         * > one environment variable."
         *
         * This binding IS that environment variable. One place resolves the
         * contract, so "switching to Meilisearch passes the identical suite"
         * is a one-line change in a test rather than a reconstruction of the
         * call graph — and nothing in the application may construct a driver
         * directly, which `SearchArchitectureTest` asserts.
         *
         * 🛑 `SearchDriver::configured()` resolves an unrecognised value to the
         * **default** rather than throwing, and says why: a typo in
         * `DOCUP_SEARCH_DRIVER` must not 500 every documentation page that
         * carries a search box.
         */
        $this->app->bind(SearchTransport::class, MeilisearchTransport::class);

        $this->app->bind(SearchEngine::class, static fn (Application $app): SearchEngine => match (SearchDriver::configured()) {
            SearchDriver::Meilisearch => $app->make(MeilisearchEngine::class),
            SearchDriver::MysqlFulltext => $app->make(MysqlFulltextEngine::class),
        });

        // RM-413's limit on searches running at once. A binding rather than a
        // singleton: it holds two integers, and a changed setting is then read
        // wherever the container builds a `SearchQuery`.
        $this->app->bind(SearchPlaces::class, static fn (): SearchPlaces => SearchPlaces::fromConfig());
    }

    /**
     * Listen for events, refuse an unsafe origin or debug setting, harden the
     * framework's defaults and define the rate limiters.
     *
     * @throws \RuntimeException when the dashboard and documentation origins share a
     *                           registrable domain, or debug is on at a reachable origin
     */
    public function boot(): void
    {
        /*
         * 🛑 RM-664, RM-679 (§8.14.13, §8.18.2): every value a mail template
         * prints has its Markdown link syntax escaped. The template parses
         * Markdown after Blade, so a project named `[sign in](https://…)`,
         * or a tenant's greeting, became a working link or image in DocUp's
         * own mail to installation owners.
         */
        Markdown::withSecuredEncoding();

        // §8.13.3: regenerate and stamp on every authentication path.
        Event::listen(Login::class, StampAuthenticatedSession::class);

        // §8.12.20: the session presented a second factor (C-17).
        Event::listen(
            [ValidTwoFactorAuthenticationCodeProvided::class, TwoFactorAuthenticationConfirmed::class],
            StampSecondFactor::class,
        );

        // RM-708: and a failed sign-in, bounded, since anyone may cause one.
        Event::listen([Failed::class, TwoFactorAuthenticationFailed::class], RecordFailedSignIn::class);

        // §8.22.4: the account changes that Laravel and Fortify make, not DocUp.
        Event::listen(
            [
                Login::class,
                Logout::class,
                PasswordResetLinkSent::class,
                TwoFactorAuthenticationEnabled::class,
                TwoFactorAuthenticationConfirmed::class,
                TwoFactorAuthenticationDisabled::class,
                RecoveryCodesGenerated::class,
            ],
            RecordAccountEvent::class,
        );

        // §8.18.1: the account's holder hears of a reset and of a second factor.
        Event::listen([PasswordReset::class, TwoFactorAuthenticationConfirmed::class], TellAccountHolder::class);

        /*
         * §8.18.4's unsubscribe headers. Registered globally and gated inside
         * the listener on {@see AttachUnsubscribeHeader::during()}, so only
         * mail that {@see Notifications} sent carries a link offering to stop
         * mail that {@see Notifications} sends.
         */
        Event::listen(MessageSending::class, AttachUnsubscribeHeader::class);

        // §15.1: what the doctor says about the scheduled jobs.
        Event::listen(ScheduledTaskFinished::class, [ScheduleHealth::class, 'finished']);
        Event::listen(ScheduledTaskFailed::class, [ScheduleHealth::class, 'failed']);

        $this->assertOriginSeparation();
        $this->refuseLooseProxyTrust();
        $this->refuseDebugOnAReachableOrigin();
        $this->refuseReachableDevelopmentServices();
        $this->hardenFrameworkDefaults();
        $this->defineRateLimiters();
    }

    /**
     * §8.19.2: "documented rate limits per token and per IP, and `Retry-After`
     * on 429."
     *
     * 🛑 **Per token AND per IP**, as two limits rather than one. They defend
     * different things, and either alone has a hole:
     *
     * - A per-token limit alone lets somebody with a handful of tokens — or an
     *   unauthenticated flood against the 401 path, which has no token at all —
     *   exhaust the server from one address.
     * - A per-IP limit alone punishes the common legitimate shape, a CI fleet
     *   behind one NAT address, while a distributed caller with one token walks
     *   straight past it.
     *
     * Laravel applies the most restrictive matching limit and adds `Retry-After`
     * to its own 429, so the header requirement needs no code here — but it does
     * need the limiter to exist. Without this method the `throttle:api`
     * middleware throws `MissingRateLimiterException` and every API request is a
     * 500: Laravel 11 removed the `RouteServiceProvider` that used to define
     * `api` by default, so an API route group that names it has to supply it.
     *
     * 🛑 **The numbers live in {@see RateLimits} and not here**, because
     * §8.19.2 says "documented" and a limit nobody can read is not. Four
     * integer literals in this method were documented nowhere a caller could
     * reach, so a CI script learned its budget by being refused — and a
     * published copy that could drift from the enforced one would be worse
     * than silence.
     *
     * The numbers are deliberately generous. A publish uploads a whole
     * documentation tree, so a build pipeline makes very few requests and a
     * tight limit would only break someone's monorepo pushing twenty components
     * at once. Abuse of this endpoint is bounded by §8.8.2's caps and §8.8.10's
     * quota, which are the controls that actually cost an attacker something.
     */
    private function defineRateLimiters(): void
    {
        RateLimiter::for('api', function (Request $request): array {
            $token = $request->attributes->get(AuthenticateApiToken::ATTRIBUTE);

            /*
             * Keyed on the token's id, never on the bearer credential. A limiter
             * key reaches the cache, and a cache key containing a live secret is
             * a secret written somewhere nobody is auditing — the same reason
             * §8.19.2's bearer must not travel in a query string.
             */
            $perToken = $token instanceof ApiToken
                ? Limit::perMinute(RateLimits::PER_TOKEN_PER_MINUTE)->by('token:'.bin2hex($token->id))
                : Limit::perMinute(RateLimits::ANONYMOUS_PER_MINUTE)->by('anon:'.LimiterAddress::of($request->ip()));

            return [
                $perToken,
                Limit::perMinute(RateLimits::PER_ADDRESS_PER_MINUTE)->by('ip:'.LimiterAddress::of($request->ip())),
            ];
        });

        /*
         * §9.3.5's "webhook ingestion per integration", and §8.5.4's
         * "build triggers per repository per minute" — one limiter,
         * because on the incoming path they are the same thing: an
         * integration belongs to exactly one repository (§8.3.6).
         *
         * 🛑 Keyed on the integration id from the PATH, which is
         * unauthenticated input, and that is deliberate: the limit has to
         * apply before the signature is checked, or an attacker with no
         * secret at all could make us unseal an envelope and compute an
         * HMAC as fast as they can send bytes. A limiter keyed on the
         * verified integration would only ever throttle legitimate
         * senders.
         *
         * The per-IP limit is the backstop for exactly that case: a flood
         * across many invented integration ids has a different key every
         * time and would otherwise never trip the first limit.
         *
         * 120 a minute is far above any real provider. GitHub sends one
         * delivery per push; a monorepo with a script pushing twenty tags
         * in a loop is the busiest honest shape, and it fits.
         */
        /*
         * §8.24.15's route limiters, whose figures are the registry's
         * (§9.3.5). The `mcp` limits per principal and per client are not
         * here: they have no key until the credential is known, so
         * McpController asks for them (App\Limits\LimiterRegistry::hit).
         *
         * `mcp_anonymous` is per client address as §9.3.5 derives it
         * (`docup.trust_proxies` runs first), and only for a request with no
         * bearer.
         */
        RateLimiter::for('mcp_anonymous', static function (Request $request): Limit {
            if ($request->bearerToken() !== null) {
                return Limit::none();
            }

            $organisation = app(AgentAccess::class)->endpointOrganisation((string) $request->route('organisation'));

            return app(LimiterRegistry::class)->limit(LimiterName::McpAnonymous, LimiterAddress::of($request->ip()), $organisation?->id);
        });

        /*
         * §9.3.5: a page's own counter each. `throttle:30,1` keys on the
         * address or the person alone, not the route, so opening an
         * invitation spent the attempts to accept one: five colleagues
         * behind one office address used up the next person's acceptance
         * (RM-808, B24-7).
         */
        RateLimiter::for('invitation_show', static fn (Request $request): Limit => Limit::perMinute(30)->by('invitation-show:'.LimiterAddress::of((string) $request->ip())));
        RateLimiter::for('invitation_accept', static fn (Request $request): Limit => Limit::perMinute(10)->by('invitation-accept:'.LimiterAddress::of((string) $request->ip())));
        RateLimiter::for('installation_health', static fn (Request $request): Limit => Limit::perMinute(30)->by(
            'installation-health:'.hash('sha256', (string) ($request->user()?->getAuthIdentifier() ?? LimiterAddress::of((string) $request->ip()))),
        ));

        /*
         * §9.3.5 (RM-511): a reader's sign-in pages and callbacks, keyed on
         * the address, checked before the controller. Organisation-free: the
         * routes name no organisation, and a bogus callback names none either.
         */
        RateLimiter::for('reader_sign_in', static fn (Request $request): Limit => app(LimiterRegistry::class)->limit(
            LimiterName::ReaderSignIn,
            LimiterAddress::of($request->ip()),
        ));

        // Before anyone is authenticated, so keyed on the address.
        RateLimiter::for('oauth_authorize', static fn (Request $request): Limit => app(LimiterRegistry::class)->limit(
            LimiterName::OAuthAuthorize,
            LimiterAddress::of($request->ip()),
            self::requestedOrganisation($request, $request->query('resource')),
        ));

        /*
         * The token and revocation endpoints. 🛑 The per-client key is the
         * unverified `client_id`, hashed: a limiter key reaches the cache, and
         * a client identifier is an arbitrary URL.
         */
        RateLimiter::for('oauth_token', static function (Request $request): array {
            $clientId = $request->request->get('client_id');
            $assertion = $request->request->get('assertion');
            // §8.24.12: an assertion names the endpoint inside itself. As unverified here as the parameter is.
            $organisationId = self::requestedOrganisation($request, $request->request->get('resource')
                ?? (is_string($assertion) ? IdentityAssertionVerifier::claimedResource($assertion) : null));
            $limits = app(LimiterRegistry::class);

            return [
                $limits->limit(LimiterName::OAuthToken, LimiterAddress::of($request->ip()), $organisationId),
                $limits->limit(LimiterName::OAuthTokenClient, hash('sha256', is_string($clientId) ? $clientId : ''), $organisationId),
            ];
        });

        RateLimiter::for('webhooks', function (Request $request): array {
            $integration = (string) $request->route('integration');

            return [
                Limit::perMinute(120)->by('webhook:'.$integration),
                Limit::perMinute(600)->by('webhook-ip:'.LimiterAddress::of($request->ip())),
            ];
        });
    }

    /**
     * The organisation an OAuth request says it is for, raw 16 bytes, so an
     * operator's exception for that organisation applies (§8.24.15).
     *
     * The request's own claim, and safe as one: naming an organisation with an
     * override buys that organisation's own bucket and no other's.
     */
    private static function requestedOrganisation(Request $request, mixed $resource): ?string
    {
        return is_string($resource) ? app(OAuthIssuer::class)->organisationFor($request, $resource)?->id : null;
    }

    /**
     * 🛑 §8.9.5: refuse to boot unless the trusted proxies are explicit
     * addresses or CIDRs (RM-107, S2-13).
     *
     * On every boot, artisan included, so `DOCUP_TRUSTED_PROXIES=*` is found
     * by the operator who set it, at deploy time, rather than by a client
     * that sets its own `X-Forwarded-For`.
     *
     * @throws \RuntimeException when the setting is a wildcard or malformed
     */
    private function refuseLooseProxyTrust(): void
    {
        try {
            TrustedProxies::parse(config('docup.edge.trusted_proxies'));
        } catch (\InvalidArgumentException $refused) {
            throw new \RuntimeException($refused->getMessage(), 0, $refused);
        }
    }

    /**
     * 🛑 SPEC 8.1.4: refuse to boot when the dashboard and documentation origins
     * share a registrable domain. This runs on every boot, including artisan, so
     * a misconfiguration cannot lie dormant until the first reader arrives.
     *
     * Skipped while running unit tests that have not configured origins, because
     * the assertion itself is covered by its own feature test (which sets the
     * config explicitly and asserts both the pass and the throw).
     */
    private function assertOriginSeparation(): void
    {
        if ($this->app->runningUnitTests() && config('docup.origins.app') === null) {
            return;
        }

        Origins::assert(
            config('docup.origins.app'),
            config('docup.origins.docs'),
            config('docup.origins.preview'),
            UnsafeMode::SingleOrigin->isOn(),
        );
    }

    /**
     * 🛑 Debug mode on an origin another machine can reach refuses to boot
     * (S2-03; {@see Origins::assertDebugIsLocal()} has the why).
     *
     * 🛑 **Debug is switched off before the refusal is thrown.** The exception
     * is rendered by the same handler that renders every other error, and that
     * handler reads `app.debug` when it renders: left on, the refusal itself
     * would be the debug page, headers and cookies included, on every request.
     *
     * HTTP only. The exposure is the error page a request receives. A worker,
     * the scheduler and an artisan command render to their own operator, and
     * `docup:doctor` has to stay runnable to report this very finding.
     *
     * @throws \RuntimeException when debug is on and an origin is not `.localhost`
     */
    private function refuseDebugOnAReachableOrigin(): void
    {
        if ($this->app->runningInConsole()) {
            return;
        }

        try {
            Origins::assertDebugIsLocal(config('app.debug') === true, array_map(
                static fn (mixed $origin): ?string => is_string($origin) ? $origin : null,
                [
                    config('docup.origins.app'),
                    config('docup.origins.docs'),
                    config('docup.origins.preview'),
                    config('docup.origins.assets'),
                ],
            ));
        } catch (\RuntimeException $refused) {
            config()->set('app.debug', false);

            throw $refused;
        }
    }

    /**
     * 🛑 §8.1.3: production refuses to boot while MailPit or phpMyAdmin is
     * reachable (RM-36, A-02), from the minute the scheduler finds it.
     *
     * 🛑 It reads what was found and never looks: a lookup here made every
     * page wait on a name server ({@see DevelopmentServices}, RM-305).
     *
     * A production stack started with the development overlay would otherwise
     * serve, with a database browser on the data network. HTTP only, for the
     * same reason as {@see self::refuseDebugOnAReachableOrigin()}: the
     * worker, the scheduler and an artisan command answer to their own
     * operator, and `docup:doctor` has to stay runnable to report this very
     * finding, which it does as a failure.
     *
     * @throws \RuntimeException when either service is reachable in production
     */
    private function refuseReachableDevelopmentServices(): void
    {
        if ($this->app->runningInConsole() || ! $this->app->environment('production')) {
            return;
        }

        $reachable = $this->app->make(DevelopmentServices::class)->found();

        if ($reachable !== []) {
            throw new \RuntimeException(
                'DocUp refuses to start in production while '.implode(' and ', $reachable)
                .' is reachable (§8.1.3). Start the stack without compose.dev.yaml;'
                .' the scheduler looks again every minute.',
            );
        }
    }

    /**
     * Close the framework defaults SPEC 9.3.8 names as landmines.
     *
     * The host allowlist is RequireDashboardHost, on the dashboard and API
     * groups (S2-02), not Laravel's global TrustHosts; what belongs
     * here is everything expressible as a runtime default. Argon2id parameters
     * are raised in config/hashing.php, because Laravel's default of m=1024 is
     * roughly 19x below the OWASP floor of 19456 KiB (SPEC 8.12.16).
     */
    private function hardenFrameworkDefaults(): void
    {
        /*
         * Not on a `.localhost` dashboard (S2-03). `.env.example` now
         * ships production, and the README's trial serves plain HTTP on
         * `http://docup.localhost:8080`: forcing the scheme there would point
         * every generated link and asset at TLS on a port that does not speak
         * it. A `.localhost` name reaches only its own machine (RFC 6761), and
         * browsers treat it as a secure context, so the `__Host-` session
         * cookie still holds.
         */
        if ($this->app->environment('production')
            && ! Origins::isLoopbackName((string) config('docup.origins.app'))) {
            URL::forceScheme('https');
        }
    }
}
