<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Readers;

use App\Access\AccessSurface;
use App\Access\ReaderGate;
use App\Http\Controllers\Serving\DocumentController;
use App\Readers\ReaderCookies;
use App\Readers\ReaderResolver;
use App\Serving\ManifestReader;
use App\Serving\Resolver;
use App\Serving\RouteKind;
use App\Serving\RoutingSnapshotLoader;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * §20.2's `/_/authz`: §8.12.13's **Tier B** subrequest endpoint.
 *
 * > "**Tier B (scale, no edge scripting):** plain nginx `auth_request` with a
 * > cached subrequest keyed on an **opaque** cache-key cookie carrying no
 * > session material, so one PHP call authorises a 60-asset page. The authz
 * > endpoint emits only 2xx/401. 🛑 With a php-fpm upstream the directive family
 * > is **`fastcgi_cache`**, not `proxy_cache`; the cache key MUST combine host,
 * > opaque cookie and directory, and the **401 MUST be cached too** or an
 * > unauthenticated crawler costs one PHP call per asset."
 *
 * ## 🛑 Two vocabularies, and the endpoint must not confuse them
 *
 * §8.12.24 is explicit: "The Tier B subrequest endpoint's 2xx/401 vocabulary is
 * an internal protocol between the application and the proxy and MUST NOT leak
 * a 401 to a client that §8.12.23 says gets a 404."
 *
 * So this endpoint speaks **204 or 401 and nothing else**, and that 401 means
 * "refuse this subrequest" rather than "challenge this reader". nginx turns it
 * into whatever `error_page` says — which in the shipped configuration is the
 * application's own 404 handler, so the reader's response comes from §8.12.23's
 * rules and not from this status code. An operator who wired the 401 straight
 * through would publish the existence of every private project, which is why
 * the compose configuration ships the `error_page` and the comment that says so.
 *
 * 🛑 **`OnlyFromLoopback` is deliberately NOT applied.** §8.12.13's Tier B has
 * nginx issue the subrequest, and nginx reaches php-fpm over the app network
 * rather than from loopback. What makes the endpoint safe to expose is that it
 * grants nothing: it reads the same cookies the request already carried, makes
 * the same decision §12.3 would make for the document, and returns a status.
 * Calling it directly is indistinguishable from fetching the document.
 *
 * 🛑 **"The same decision §12.3 would make" is a claim this file makes
 * about itself, and until 2026-12-06 it was false.** The call in `__invoke()`
 * passed four of §12.3's five inputs and omitted §8.7.7's component ceiling,
 * which matters more here than on any other surface: under Tier B it is
 * *this* endpoint that gates the **files**, so a `restricted` component inside
 * a version that was later declassified to public had its assets authorised
 * by nginx — and with the shipped `error_page` wiring, its pages with them.
 * The document proxy's own check would never have been reached, because nginx
 * asks this endpoint instead of asking the proxy.
 */
final readonly class AuthzController
{
    /**
     * 🛑 The cache lifetime nginx is told to honour for a **2xx**, and so
     * §10.8's revocation bound at Tier B: five minutes (RM-215).
     *
     * A request nginx answers from its cache never reaches this class, so a
     * revoked reader keeps what was already authorised until the entry lapses.
     * The bound is this number and nothing shortens it: the cache key moves
     * only when the application mints the reader a new grant.
     */
    private const int ALLOW_CACHE_SECONDS = 300;

    /**
     * nginx's own cache header, which it reads before `Cache-Control`.
     *
     * 🛑 Needed, not a refinement. nginx never stores a response marked
     * `private`, and these must stay `private` for every other cache (§9.3.2).
     * Zero means "do not store this one".
     */
    private const string EDGE_TTL_HEADER = 'X-Accel-Expires';

    /**
     * 🛑 And for a **401**, which §8.12.13 requires to be cached too.
     *
     * "or an unauthenticated crawler costs one PHP call per asset" — the
     * measurement in ADR 0005 is that one page is sixty assets, so an
     * uncached denial turns one crawl of a private project into sixty PHP
     * invocations. Shorter than the allow, because a denial that becomes an
     * allow is somebody signing in and waiting is worse than a wasted call.
     */
    private const int DENY_CACHE_SECONDS = 30;

    /**
     * @param  RoutingSnapshotLoader  $snapshots  the host's routing snapshot, the serving path's
     *                                            one database read (§8.9.1)
     * @param  Resolver  $resolver  the one mount matcher (§4.3/7)
     * @param  ManifestReader  $manifests  a version's manifest, and the files it lists
     * @param  ReaderGate  $gate  §8.12.21's gate: load the policy, decide, record
     * @param  ReaderResolver  $readers  the reader a request presents
     */
    public function __construct(
        private RoutingSnapshotLoader $snapshots,
        private Resolver $resolver,
        private ManifestReader $manifests,
        private ReaderGate $gate,
        private ReaderResolver $readers,
    ) {}

    /**
     * The edge's subrequest: may this request read this path? Answered by status code (§8.12.13,
     * Tier B).
     */
    public function __invoke(Request $request): Response
    {
        /*
         * 🛑 The path comes from nginx, which puts the document's URI in the
         * subrequest's query string — an `auth_request` subrequest's own URI is
         * `/_/authz`, not the document's.
         *
         * 🛑 **Read from the RAW query string, not through `$request->query()`,
         * and that is an authorisation bypass closed rather than a style
         * choice.**
         *
         * nginx sets `QUERY_STRING "uri=$request_uri"`, and `$request_uri`
         * includes the client's own query string. So a request for
         * `/private/page.html?x=1&uri=/public/` produces
         * `uri=/private/page.html?x=1&uri=/public/` — and PHP's query parser
         * takes the **last** `uri`, which is the client's. The subrequest would
         * then authorise `/public/` while nginx served `/private/page.html`.
         *
         * Everything after the **first** `uri=` is the document's URI verbatim,
         * including any `&` the client put in it, so taking the remainder of
         * the raw string is both unambiguous and correct for an ordinary page
         * with two query parameters. There is no parse for a client to exploit.
         *
         * 🛑 And it is then a **path**, resolved through the same resolver the
         * document controller uses. §8.9.4 forbids resolving a project from
         * anything but the host and path, and the host here is the real one:
         * nginx passes the client's `Host` through to the subrequest, which is
         * what makes this endpoint answer for the right domain at all.
         */
        /*
         * Narrowed with `is_string` rather than cast: `server()` is typed
         * `float|int|list<string>|string|null`, and §9.4's level 9 refuses a
         * cast from it — correctly, because an array arriving here would
         * stringify to `"Array"` and then fail `str_starts_with`, which is a
         * refusal reached by accident rather than by rule.
         */
        $raw = $request->server('QUERY_STRING');
        $query = is_string($raw) ? $raw : '';
        $uri = str_starts_with($query, 'uri=') ? substr($query, 4) : '';
        $path = (string) (parse_url(urldecode($uri), PHP_URL_PATH) ?: '/');

        $snapshot = $this->snapshots->load((string) $request->getHost());

        if (! $snapshot->servable || $snapshot->domainId === null) {
            return self::deny();
        }

        $route = $this->resolver->resolveRoute($snapshot, $path);

        if ($route->kind !== RouteKind::Resolved || $route->mount === null || $route->version === null) {
            /*
             * 🛑 A path that does not resolve is denied, not allowed. The
             * subrequest's job is to gate the file server, and a file the
             * resolver cannot account for must not be served because the
             * authorisation layer had no opinion about it.
             */
            return self::deny();
        }

        $reader = $this->readers->establish(
            $request,
            $snapshot->domainId,
            $route->mount->project,
            AccessSurface::Proxy,
        );

        $decision = $this->gate->authorise(
            mount: $route->mount,
            version: $route->version,
            language: $route->language,
            path: $route->remainder,
            surface: AccessSurface::Proxy,
            /*
             * §8.7.7's ceiling — the fifth input, and the reason the class
             * note above carries an amendment.
             * {@see ManifestReader::ceilingForPath()} does the mount match
             * through the one Resolver (§4.3/7) and answers null only where no
             * component owns the path, which here can only be a path the
             * resolver has already accounted for.
             */
            componentCeiling: $this->manifests->ceilingForPath(
                $route->version->publishedManifestId,
                $route->remainder,
            ),
            reader: $reader->context,
        );

        if (! $decision->allowed) {
            return self::deny($decision->header());
        }

        /*
         * 🛑 An allow is stored only where the key identifies who it was for.
         * nginx keys on the host, the `docup_ck` cookie and the directory. A
         * reader let in by their network address, or by a session whose cache
         * key has not been issued yet, presents no such cookie, so their allow
         * would be filed under "nobody" and handed to the next stranger. It is
         * stored without the cookie only when a stranger would be let in too.
         */
        $key = $request->cookies->get(ReaderCookies::CACHE_KEY);
        $keyed = is_string($key) && $key !== '';

        return self::allow($decision->header(), $keyed || $decision->rulePubliclyCacheable);
    }

    /**
     * 🛑 204, with no body and no content type.
     *
     * nginx discards an `auth_request` response body, so sending one would be
     * bytes generated for nobody — and a 200 with a body is the shape that
     * tempts an operator to proxy this endpoint to a client.
     */
    private static function allow(string $decision, bool $storable): Response
    {
        return new Response('', 204, [
            'Cache-Control' => 'private, max-age='.self::ALLOW_CACHE_SECONDS,
            self::EDGE_TTL_HEADER => (string) ($storable ? self::ALLOW_CACHE_SECONDS : 0),
            /*
             * 🛑 `Vary: Cookie` even though nginx's cache key already includes
             * the cookie. The directive is what any *other* cache in the path
             * reads, and §9.3.2's rule — private content never carries a public
             * cache directive — has to hold for this endpoint as well as for a
             * document.
             */
            'Vary' => 'Cookie',
            DocumentController::NOTICE_HEADER => 'authz.tier_b',
            ReaderGate::DECISION_HEADER => $decision,
        ]);
    }

    /** 🛑 401, cached, and meaning "refuse the subrequest" (§8.12.24). */
    private static function deny(string $decision = 'deny'): Response
    {
        return new Response('', 401, [
            'Cache-Control' => 'private, max-age='.self::DENY_CACHE_SECONDS,
            self::EDGE_TTL_HEADER => (string) self::DENY_CACHE_SECONDS,
            'Vary' => 'Cookie',
            DocumentController::NOTICE_HEADER => 'authz.tier_b',
            ReaderGate::DECISION_HEADER => $decision,
        ]);
    }
}
