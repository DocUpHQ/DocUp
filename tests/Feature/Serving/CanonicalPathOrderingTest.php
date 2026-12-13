<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Serving;

use App\Http\Middleware\PenaltyBoxLimiter;
use App\Http\Middleware\RejectNonCanonicalPath;
use Illuminate\Cache\Events\RetrievingKey;
use Illuminate\Cache\Events\RetrievingManyKeys;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\AbuseCorpus;
use Tests\TestCase;

/**
 * 🛑 §8.9.6's ordering, measured on every documentation group (Phase 40, S2-17).
 *
 * > §8.9.6: "Any request path not **byte-identical to its own canonical
 * > normalisation** MUST be rejected with 400, **before any cache lookup or
 * > resolution**. This is the web-cache-deception defence and **its position in
 * > the pipeline is the whole of its value**."
 *
 * Phase 04's exit criterion asked for the "before" to be "asserted by
 * instrumentation". Until Phase 40 it was asserted by the status code, which
 * cannot see it: the rejection returns 400 wherever it sits. So nothing noticed
 * that RejectNonCanonicalPath was fourth in both document groups, behind a
 * limiter that reads the cache before a search's handler, or that the bare
 * apexes did not run it at all.
 *
 * These tests count what a request touched instead: every cache read the cache
 * repositories report, and every query. A hostile path must touch neither, on
 * every group `routes/docs.php` registers. The last test is the control that
 * keeps the instrument honest.
 *
 * Every request goes through the whole HTTP kernel with its path exactly as
 * sent. `$this->get()` would trim the very slashes some of these are about.
 */
final class CanonicalPathOrderingTest extends TestCase
{
    use DatabaseTransactions;

    /**
     * What a request for the front controller looks like to Symfony.
     *
     * 🛑 The input that tells the old order from the new. Given these, Symfony
     * takes an encoded `/index%2Ephp` prefix for the script's own base URL and
     * routes the rest, so `/index%2Ephp/_/search` is matched as the search
     * endpoint while its raw path stays non-canonical. {@see PenaltyBoxLimiter}
     * reads the penalty box before a search's handler, so before Phase 40 this
     * request was a cache read and only then a 400. The values are what
     * FrankenPHP passes for `public/index.php`.
     *
     * @var array<string, string>
     */
    private const array FRONT_CONTROLLER = [
        'SCRIPT_NAME' => '/index.php',
        'SCRIPT_FILENAME' => '/app/public/index.php',
    ];

    /** @var list<string> the cache keys the last request read */
    private array $cacheReads = [];

    /** @var list<string> the SQL the last request ran */
    private array $queries = [];

    protected function setUp(): void
    {
        parent::setUp();

        /*
         * The array store, so that the control below writes nothing into the
         * store other tests share (phpunit.xml records that the container
         * overrides CACHE_STORE). The instrument does not depend on the choice:
         * every repository the cache manager builds reports its reads to the
         * same dispatcher.
         */
        config(['cache.default' => 'array']);

        Event::listen(RetrievingKey::class, function (RetrievingKey $event): void {
            $this->cacheReads[] = (string) $event->key;
        });

        Event::listen(RetrievingManyKeys::class, function (RetrievingManyKeys $event): void {
            $this->cacheReads[] = (string) json_encode($event->keys);
        });

        Event::listen(QueryExecuted::class, function (QueryExecuted $event): void {
            $this->queries[] = $event->sql;
        });
    }

    /**
     * 🛑 The document groups: a traversal, a suffix confusion, and the
     * front-controller spelling of the search endpoint, which is the one the
     * old order looked up in the penalty box before refusing.
     */
    public function test_a_hostile_path_touches_no_cache_and_no_database_on_a_document_group(): void
    {
        foreach ($this->documentGroups() as $group => $host) {
            $this->assertRefusedUntouched($group, $host, '/en/latest/../../../etc/passwd');
            $this->assertRefusedUntouched($group, $host, '/en/latest/private-page.html/nonexistent.css');
            $this->assertRefusedUntouched($group, $host, '/index%2Ephp/_/search', self::FRONT_CONTROLLER);
        }
    }

    /**
     * 🛑 `path-009`: the bare apexes, which did not run the check at all before
     * Phase 40.
     *
     * Their routes are exact paths, which is why it was left out, but the router
     * matches the decoded path with a trailing slash trimmed. Each of these
     * reached a controller and was served.
     */
    public function test_a_non_canonical_spelling_of_a_bare_apex_route_is_refused_untouched(): void
    {
        $status = (int) AbuseCorpus::expect('path-009');
        $robots = (string) AbuseCorpus::case('path-009')['input'];
        $docs = $this->docsApex();

        foreach ([$robots, '/sitemap%2Exml', '/sitemap.xml/', '//'] as $path) {
            $this->assertRefusedUntouched('the bare documentation apex', $docs, $path, status: $status);
        }

        $preview = $this->previewApex();

        if ($preview !== null && $preview !== $docs) {
            $this->assertRefusedUntouched('the bare preview apex', $preview, $robots, status: $status);
        }
    }

    /**
     * The control: the same pipeline, given a canonical search, reports the
     * penalty box's read and the resolver's query. Without it, a dispatcher that
     * had stopped reporting would pass every test above in silence.
     */
    public function test_the_instrument_sees_what_a_canonical_request_touches(): void
    {
        $this->send('probe.'.$this->docsApex(), '/_/search?q=containment', ['REMOTE_ADDR' => '203.0.113.40']);

        $this->assertNotSame([], $this->cacheReads, 'a canonical search reads the penalty box, and the spy saw no read');
        $this->assertNotSame([], $this->queries, 'a canonical search resolves its host, and the listener saw no query');
    }

    /**
     * Send one request and assert it was refused by §8.9.6 having read nothing.
     *
     * @param  array<string, string>  $server
     */
    private function assertRefusedUntouched(string $group, string $host, string $path, array $server = [], int $status = 400): void
    {
        $response = $this->send($host, $path, $server);
        $where = '['.$path.'] on '.$group.' ('.$host.')';

        $this->assertSame($status, $response->getStatusCode(), '🛑 §8.9.6: '.$where.' was not refused');

        $this->assertStringStartsWith(
            'path.',
            (string) $response->headers->get(RejectNonCanonicalPath::RESOLVER_HEADER),
            $where.' was refused, but not by RejectNonCanonicalPath',
        );

        $this->assertStringContainsString(
            'no-store',
            (string) $response->headers->get('Cache-Control'),
            $where.': a cached rejection is a cache entry whose key the attacker chose',
        );

        $this->assertSame(
            [],
            $this->cacheReads,
            '🛑 §8.9.6: '.$where.' read the cache before it was refused',
        );

        $this->assertSame(
            [],
            $this->queries,
            '🛑 §8.9.6: '.$where.' reached the database before it was refused',
        );
    }

    /**
     * One request through the HTTP kernel, with its path exactly as given.
     *
     * @param  array<string, string>  $server
     * @return TestResponse<Response>
     */
    private function send(string $host, string $path, array $server = []): TestResponse
    {
        $this->cacheReads = [];
        $this->queries = [];

        $request = Request::create('http://'.$host.$path, 'GET', [], [], [], $server);

        return TestResponse::fromBaseResponse($this->app->handle($request));
    }

    /**
     * One host on each group of `routes/docs.php` that serves documents.
     *
     * @return array<string, string> a description of the group, and a host on it
     */
    private function documentGroups(): array
    {
        $groups = ['a default subdomain' => 'probe.'.$this->docsApex()];

        $preview = $this->previewApex();

        if ($preview !== null) {
            $groups['a preview host'] = 'probe.'.$preview;
        }

        /*
         * Two labels and neither of them a reserved origin, which is the
         * custom-domain group's own pattern. No domain row exists for it, and
         * that is the point: the rejection must not need one.
         */
        $groups['a custom domain'] = 'docs.customer.example';

        return $groups;
    }

    /** Read rather than hardcoded; DocumentServingTest::docsApex() says why. */
    private function docsApex(): string
    {
        $apex = config('docup.origins.docs');

        return is_string($apex) && $apex !== '' ? $apex : 'docup-docs.test';
    }

    private function previewApex(): ?string
    {
        $apex = config('docup.origins.preview');

        return is_string($apex) && $apex !== '' ? $apex : null;
    }
}
