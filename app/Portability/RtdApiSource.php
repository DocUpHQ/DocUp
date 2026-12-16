<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Portability;

use App\Egress\EgressRefused;
use App\Egress\HardenedEgressClient;

/**
 * Read the Docs API v3, read through §8.3.9's hardened client.
 *
 * 🛑 **Through `HardenedEgressClient` and nothing else.** §4.3/7 makes it the
 * sole outbound call site and `ArchitectureTest` enforces it mechanically, and
 * the reason applies here with full force: the host comes from operator
 * configuration, so an importer with its own HTTP call would be a
 * resolve-then-pin bypass pointed at an operator-supplied address. This class
 * builds URLs and parses JSON; it does not open sockets.
 *
 * ## The API's shape, and the three things that bite
 *
 * 🛑 **`next` is a path, not a URL.** The documented envelope is
 * `{"count": 25, "next": "/api/v3/projects/?limit=10&offset=10", ...}` — a
 * root-relative path. Handing that straight to a fetch produces a request to
 * nothing; resolving it against the base is what {@see self::follow()} does,
 * and it also refuses a `next` pointing at another host, because a paginator
 * that can redirect the walk off-site is an SSRF primitive with extra steps.
 *
 * 🛑 **The default page size is 10.** A project with eighty versions is eight
 * requests at the default and two at `limit=50`, against an authenticated
 * budget of sixty requests a minute. The cap is not pushed further because
 * §8.3.9's response cap is 256 KiB and a page of version objects is roughly a
 * kilobyte each — `limit=50` leaves room, `limit=500` would trip
 * `egress.response_too_large` partway through somebody's migration.
 *
 * 🛑 **The credential is `Authorization: Token <t>`**, not `Bearer`. Read the
 * Docs' own scheme, and the token never appears in a URL, in argv or in any
 * message this class produces — {@see self::describe()} names the host only.
 */
final class RtdApiSource implements RtdSource
{
    /** When the last request went out, as a float timestamp. */
    private float $lastRequestAt = 0.0;

    /**
     * Read the Docs' community API host.
     *
     * The Business product is the same API on `app.readthedocs.com`, which is
     * why the host is a constructor argument rather than a constant: an
     * operator migrating from Read the Docs for Business points this at their
     * host and nothing else changes.
     */
    public const string COMMUNITY_HOST = 'app.readthedocs.org';

    /**
     * 🛑 Bounded, because the source decides how many pages there are.
     *
     * A paginator that keeps answering with a `next` is a loop this process
     * would run until the request limit or the clock stopped it. Forty pages
     * at `limit=50` is two thousand rows of anything, which is past any real
     * project and short of a hang.
     */
    private const int MAX_PAGES = 40;

    private const int PAGE_SIZE = 50;

    /**
     * @param  HardenedEgressClient  $client  the only way out (§4.3/7)
     * @param  string  $host  the Read the Docs host, the community one unless given
     * @param  string|null  $token  an API token; null reads anonymously, which sees
     *                              public projects only
     * @param  \Closure|null  $sleep  replaces the wait between rate-limited
     *                                retries in tests; null sleeps
     */
    public function __construct(
        private readonly HardenedEgressClient $client,
        private readonly string $host = self::COMMUNITY_HOST,
        /**
         * 🛑 Nullable, and an anonymous import is a real mode rather than an
         * oversight: all but one of a public project's resources are readable
         * without a credential, and an operator can see what would arrive
         * before minting a token. The one is its redirects
         * ({@see self::redirects()}). The rate limit is five requests a
         * minute rather than sixty, which {@see self::pace()} honours.
         */
        private readonly ?string $token = null,
        /**
         * How to wait between requests. Null means `usleep`.
         *
         * @var \Closure(int): mixed|null
         */
        private readonly ?\Closure $sleep = null,
    ) {}

    public function describe(): string
    {
        return 'https://'.$this->host.'/api/v3'.($this->token === null ? ' (anonymous)' : ' (token)');
    }

    public function project(string $slug): RtdProject
    {
        return RtdProject::fromApi($this->one('/api/v3/projects/'.$slug.'/'));
    }

    public function versions(string $slug): array
    {
        $out = [];

        foreach ($this->all('/api/v3/projects/'.$slug.'/versions/') as $row) {
            $out[] = RtdVersion::fromApi($row);
        }

        return $out;
    }

    public function redirects(string $slug): ?array
    {
        try {
            $rows = $this->all('/api/v3/projects/'.$slug.'/redirects/');
        } catch (PortabilityRefused $refused) {
            if ($refused->rejection === PortabilityRejection::SourceDenied) {
                return null;
            }

            throw $refused;
        }

        return array_map(RtdRedirect::fromApi(...), $rows);
    }

    public function subprojects(string $slug): array
    {
        $out = [];

        foreach ($this->all('/api/v3/projects/'.$slug.'/subprojects/') as $row) {
            $out[] = RtdSubproject::fromApi($row);
        }

        return $out;
    }

    public function translations(string $slug): array
    {
        $out = [];

        foreach ($this->all('/api/v3/projects/'.$slug.'/translations/') as $row) {
            $out[] = RtdProject::fromApi($row);
        }

        return $out;
    }

    /**
     * Every result across every page of one collection.
     *
     * @return list<array<string, mixed>>
     *
     * @throws PortabilityRefused
     */
    public function all(string $path): array
    {
        $rows = [];
        $next = $this->paged($path);

        for ($page = 0; $page < self::MAX_PAGES && $next !== null; $page++) {
            $body = $this->one($next);

            $results = $body['results'] ?? null;

            if (! is_array($results)) {
                throw PortabilityRefused::of(
                    PortabilityRejection::SourceMalformed,
                    $path.' answered without a `results` array',
                );
            }

            foreach ($results as $row) {
                if (is_array($row)) {
                    /** @var array<string, mixed> $row */
                    $rows[] = $row;
                }
            }

            $next = $this->follow($body['next'] ?? null);
        }

        return $rows;
    }

    /**
     * One resource, decoded.
     *
     * @return array<string, mixed>
     *
     * @throws PortabilityRefused
     */
    private function one(string $path): array
    {
        $this->pace();

        try {
            $response = $this->client->get('https://'.$this->host.$path, $this->headers());
        } catch (EgressRefused $refused) {
            /*
             * 🛑 The identifier, not the message. §8.3.9's rejections are
             * public contract and a migration script matching on
             * `egress.response_too_large` can tell "the page was too big" from
             * "the host does not resolve" — which are different things for the
             * operator to do next.
             */
            throw PortabilityRefused::of(
                PortabilityRejection::SourceUnreachable,
                $path.': '.$refused->identifier(),
            );
        }

        if (! $response->successful()) {
            $denied = in_array($response->status, [401, 403], true);

            throw PortabilityRefused::of(
                $denied ? PortabilityRejection::SourceDenied : PortabilityRejection::SourceUnreachable,
                $path.' answered '.$response->status
                    .($denied && $this->token === null ? ' (anonymous; set DOCUP_RTD_TOKEN)' : ''),
            );
        }

        $body = $response->json();

        if (! is_array($body)) {
            throw PortabilityRefused::of(
                PortabilityRejection::SourceMalformed,
                $path.' answered with something that is not a JSON object',
            );
        }

        /** @var array<string, mixed> $body */
        return $body;
    }

    /** @return array<string, string> */
    private function headers(): array
    {
        $headers = ['Accept' => 'application/json'];

        if ($this->token !== null) {
            // Read the Docs' own scheme, and deliberately not RFC 6750 Bearer.
            $headers['Authorization'] = 'Token '.$this->token;
        }

        return $headers;
    }

    /** The first page of a collection, at a page size this client can hold. */
    private function paged(string $path): string
    {
        return $path.(str_contains($path, '?') ? '&' : '?').'limit='.self::PAGE_SIZE;
    }

    /**
     * The next page's path, or null at the end of the collection.
     *
     * 🛑 A `next` naming another host is refused rather than followed. The
     * address policy would catch an unroutable one, and that is not the point:
     * following somebody else's paginator to somebody else's host means
     * sending the operator's Read the Docs token there.
     *
     * @throws PortabilityRefused
     */
    private function follow(mixed $next): ?string
    {
        if (! is_string($next) || trim($next) === '') {
            return null;
        }

        $next = trim($next);

        if (str_starts_with($next, '/')) {
            return $next;
        }

        $parts = parse_url($next);

        if ($parts === false || ! isset($parts['host']) || $parts['host'] !== $this->host) {
            throw PortabilityRefused::of(
                PortabilityRejection::SourceMalformed,
                'pagination pointed at a different host; the credential is not following it',
            );
        }

        return ($parts['path'] ?? '/').(isset($parts['query']) ? '?'.$parts['query'] : '');
    }

    /**
     * 🛑 Read the Docs' documented rate limit, honoured rather than discovered.
     *
     * "The API limits unauthenticated requests to 5 per minute and
     * authenticated requests to 60 per minute." A project with subprojects and
     * translations is dozens of requests; an importer that fires them as fast
     * as PHP can is one that gets a 429 in the middle of a migration and
     * leaves the tenant half-built. One second between authenticated requests
     * is sixty a minute exactly; twelve seconds is the anonymous budget.
     *
     * Sleeping in a console command is the right shape here — there is nothing
     * else for the process to do, and the alternative is a retry loop that
     * discovers the limit by being refused.
     */
    private function pace(): void
    {
        $gap = $this->token === null ? 12.0 : 1.0;
        $since = microtime(true) - $this->lastRequestAt;

        if ($this->lastRequestAt > 0.0 && $since < $gap) {
            /*
             * Injectable, so the suite drives the pacing without waiting
             * twelve seconds for it — the same shape
             * `App\Tls\Acme\AcmeClient` uses for RFC 8555's authorization
             * poll, and for the same reason: a wait nothing can stub is a
             * wait that gets deleted.
             */
            ($this->sleep ?? static fn (int $microseconds): ?int => usleep($microseconds))(
                (int) (($gap - $since) * 1_000_000),
            );
        }

        $this->lastRequestAt = microtime(true);
    }
}
