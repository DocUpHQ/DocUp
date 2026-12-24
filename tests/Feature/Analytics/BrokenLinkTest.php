<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Analytics;

use App\Analytics\AnalyticsReports;
use App\Analytics\DailySalt;
use App\Artifacts\Publisher;
use App\Auth\OrganisationContext;
use App\Http\Controllers\Serving\DocumentController;
use App\Metrics\SwallowedErrors;
use App\Metrics\SwallowSite;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Serving\CanonicalPath;
use App\Support\Uuid;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\ArchiveWriter;
use Tests\TestCase;

/**
 * 🛑 §8.17.7's "404/`Referer` broken-link reports", captured where a 404
 * actually happens.
 *
 * The browser was the obvious place for this and it is wrong three times over:
 * a beacon's own `Referer` names DocUp's 404 page rather than the page that
 * linked to the missing one, a client report costs an extra round trip on a
 * path §9.3.5 names as a rate-limited abuse class, and a build's own
 * `404.html` is handed off by the edge (§4.3/2) so DocUp could never mark it.
 * So {@see DocumentController::refuse()} records it, and these are the
 * assertions that keep it correct — including the two cases that must record
 * nothing.
 */
final class BrokenLinkTest extends TestCase
{
    use DatabaseTransactions;

    private const string READER = '198.51.100.7';

    private OrganisationContext $context;

    private Organisation $organisation;

    private Project $project;

    private string $host;

    private string $fixtures;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('artifacts');
        Storage::fake('branding');
        Cache::flush();
        DailySalt::flushMemo();

        config()->set('analytics.enabled', true);

        $this->fixtures = sys_get_temp_dir().'/docup-broken-'.getmypid();

        if (! is_dir($this->fixtures)) {
            mkdir($this->fixtures, 0o755, true);
        }

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $slug = 'broken-'.bin2hex(random_bytes(3));
        $this->host = $slug.'.'.$this->docsApex();

        $this->organisation = Organisation::query()->create([
            'name' => 'Broken Co',
            'slug' => 'broken-'.bin2hex(random_bytes(4)),
        ]);

        $this->context->for($this->organisation->id);

        $this->project = Project::query()->create([
            'slug' => $slug,
            'name' => 'Broken Demo',
            'visibility' => 'public',
        ]);

        $this->project->forceFill(['broken_link_reports_enabled' => true])->save();

        $version = $this->makeVersion('v1', 'public');
        $this->project->forceFill(['default_version_id' => $version->id])->save();

        $this->mountOnADefaultSubdomain($slug);
        $this->publish($version);
    }

    protected function tearDown(): void
    {
        $this->context->forget();

        if (is_dir($this->fixtures)) {
            foreach ((array) glob($this->fixtures.'/*') as $file) {
                if (is_string($file)) {
                    @unlink($file);
                }
            }

            @rmdir($this->fixtures);
        }

        parent::tearDown();
    }

    /**
     * 🛑 A 404 inside a resolved project records the path and the referrer,
     * and the referrer is trimmed before it is stored.
     *
     * The operator's question has two halves — the page that is missing, and
     * the page that still points at it — so both are columns. The query string
     * is discarded by {@see RefererTrimmer} before storage rather than at
     * display, because redaction before storage survives a database dump, a
     * backup restore and a binlog read, and a display filter survives none of
     * them.
     */
    public function test_a_404_records_the_path_and_the_trimmed_referrer(): void
    {
        $response = $this->document('/en/v1/moved.html', referer: 'https://docs.example.test/en/v1/guide.html?token=abc123#frag');

        $this->assertSame(404, $response->getStatusCode());

        $rows = $this->brokenLinks();

        $this->assertCount(1, $rows);
        $this->assertSame('/en/v1/moved.html', $rows[0]->path);
        $this->assertSame('https://docs.example.test/en/v1/guide.html', $rows[0]->referer);
        $this->assertSame(1, (int) $rows[0]->hits);

        /*
         * 🛑 And no visitor hash, because there is no such column. A broken
         * link is a fact about the operator's own documentation, not about who
         * followed it — which is why a reader's objection does not apply here
         * and why this table needs no salt.
         */
        $this->assertObjectNotHasProperty('visitor_hash', $rows[0]);
    }

    /**
     * 🛑 Reported, never raised. A 404 that became a 500 because the rollup
     * table was locked, full or mid-migration would turn every broken link
     * into an error page; the reader still gets the 404, and the operator a
     * count on `/metrics` and a throttled log line (RM-238).
     */
    public function test_a_broken_link_that_cannot_be_recorded_is_still_a_404(): void
    {
        $before = SwallowedErrors::count(SwallowSite::AnalyticsBrokenLink);
        DB::connection()->beforeExecuting(static function (string $query): void {
            if (str_contains($query, 'broken_links')) {
                throw new \RuntimeException('broken_links is locked');
            }
        });

        $response = $this->document('/en/v1/moved.html');

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame($before + 1, SwallowedErrors::count(SwallowSite::AnalyticsBrokenLink));
    }

    /** The same link followed twice is one row and two hits. */
    public function test_repeat_hits_increment_a_counter(): void
    {
        $this->document('/en/v1/moved.html', referer: 'https://docs.example.test/en/v1/guide.html');
        $this->document('/en/v1/moved.html', referer: 'https://docs.example.test/en/v1/guide.html');

        $rows = $this->brokenLinks();

        $this->assertCount(1, $rows);
        $this->assertSame(2, (int) $rows[0]->hits);
    }

    /**
     * 🛑 Two long paths that share their first 512 bytes are two rows.
     *
     * `path_hash` is a stored `UNHEX(SHA1(path))` over whatever the `path`
     * column holds, and that column used to be `VARCHAR(512)` while
     * {@see CanonicalPath} accepts 2048. So the recorder
     * truncated to 512 first, the hash was taken of the truncated value, and
     * two genuinely different pages collided into ONE rollup row — its
     * counter the sum of both, attributed to whichever was written first, with
     * nothing in the data to show it had happened. A reader chasing a broken
     * link would have been sent to the wrong page by the operator's own
     * report.
     *
     * The two paths below are identical for 520 bytes and differ only after
     * that, which is the case the old width could not tell apart. They are
     * under 2048, so both survive intact.
     */
    public function test_two_long_paths_sharing_a_512_byte_prefix_are_not_merged(): void
    {
        $shared = '/en/v1/'.str_repeat('a', 520);

        $this->document($shared.'/one.html');
        $this->document($shared.'/two.html');

        $rows = $this->brokenLinks();

        $this->assertCount(2, $rows, 'the prefix collision merged two distinct pages into one row');
        $this->assertNotSame($rows[0]->path, $rows[1]->path);
        $this->assertSame(1, (int) $rows[0]->hits);
        $this->assertSame(1, (int) $rows[1]->hits);
        $this->assertStringEndsWith('/one.html', $rows[0]->path);
        $this->assertStringEndsWith('/two.html', $rows[1]->path);
    }

    /**
     * 🛑 The report keeps two broken paths that differ only by case apart.
     * It grouped by a column whose collation ignores case and accents, so
     * `/Install` and `/install` were one row under one spelling (RM-797,
     * B33-19).
     */
    public function test_the_report_keeps_paths_that_differ_by_case_apart(): void
    {
        $this->document('/en/v1/Install.html');
        $this->document('/en/v1/install.html');

        $report = app(AnalyticsReports::class)->brokenLinks(
            (string) $this->project->getRawOriginal('id'),
            CarbonImmutable::now()->subDay(),
            CarbonImmutable::now()->addDay(),
        );

        $paths = array_column($report, 'path');
        sort($paths);
        $this->assertSame(['/en/v1/Install.html', '/en/v1/install.html'], $paths);
    }

    /** Nothing is recorded while the project's own switch is off. */
    public function test_nothing_is_recorded_while_the_project_switch_is_off(): void
    {
        $this->project->forceFill(['broken_link_reports_enabled' => false])->save();
        Cache::flush();

        $this->assertSame(404, $this->document('/en/v1/moved.html')->getStatusCode());
        $this->assertSame([], $this->brokenLinks());
    }

    /**
     * 🛑 Nor while the installation switch is off, even though this table holds
     * no identifier.
     *
     * §8.17.1's "off by default" is about §8.17 as a whole. An operator who
     * turned measurement off at the installation and then found one analytics
     * table filling anyway would be right to call it a defect, and "that table
     * has no identifier in it" is an argument made after the fact to somebody
     * who did not ask for the distinction.
     */
    public function test_nothing_is_recorded_while_the_installation_switch_is_off(): void
    {
        config()->set('analytics.enabled', false);

        $this->assertSame(404, $this->document('/en/v1/moved.html')->getStatusCode());
        $this->assertSame([], $this->brokenLinks());
    }

    /**
     * 🛑 Consent does **not** gate this, and the decision is asserted rather
     * than left as an absence of code.
     *
     * §8.17.1's scope was amended on 2026-12-06 so that
     * `DOCUP_ANALYTICS_CONSENT_MODE=required` governs every **visitor-linked**
     * write — page views and page feedback on the beacon, and the search-query
     * rollup on the search request. This table was put to the same question
     * separately and answered the other way, so the answer needs a test or the
     * next person to read the amendment will "fix" it.
     *
     * The reason is not that the write is server-side: that is the reasoning
     * the amendment rejected for search queries, and it would be no better
     * here. It is that the row holds no personal data to consent to — a
     * project, a day, the missing path, a trimmed referring URL and a counter.
     * It records which *document* links to which missing *document*. Consent
     * under ePrivacy Article 5(3) is consent to storing or accessing
     * information in the reader's terminal equipment, and this row puts nothing
     * there and takes nothing from it.
     *
     * `required` is set explicitly rather than relied on as the default,
     * because a default that changed would make this test assert nothing while
     * continuing to pass.
     */
    public function test_a_broken_link_is_recorded_in_required_consent_mode_with_no_assertion(): void
    {
        config()->set('analytics.consent.mode', 'required');

        $this->assertSame(404, $this->document('/en/v1/moved.html')->getStatusCode());

        $rows = $this->brokenLinks();

        $this->assertCount(
            1,
            $rows,
            '§8.17.1: a row with no visitor identifier has nothing for consent to govern',
        );
        $this->assertSame('/en/v1/moved.html', $rows[0]->path);
    }

    /**
     * 🛑 A crawler's 404 is not a broken-link report.
     *
     * The opposite reason to the traffic figures: a crawler following a stale
     * link floods this table with the same row, and the operator's useful
     * signal is which *human-followed* links are broken. A list topped by
     * Googlebot's view of a sitemap from 2019 is a list nobody reads twice.
     */
    public function test_a_crawlers_404_is_not_recorded(): void
    {
        $this->assertSame(404, $this->document('/en/v1/moved.html', agent: 'Googlebot/2.1')->getStatusCode());
        $this->assertSame(404, $this->document('/en/v1/moved.html', agent: 'curl/8.5.0')->getStatusCode());

        $this->assertSame([], $this->brokenLinks());
    }

    /**
     * 🛑 A §12 refusal is NOT a broken link, and this is the assertion that
     * keeps the two apart.
     *
     * `refuse()` and `deny()` look alike and mean opposite things: under a
     * refusal the path does not exist, under a denial it exists and the reader
     * may not see it. Recording the second would fill the operator's
     * broken-link list with their own private pages — and would make the list
     * a place to discover them.
     */
    public function test_a_refused_private_version_is_not_a_broken_link(): void
    {
        $this->publish($this->makeVersion('secret-release', 'restricted'));

        $response = $this->document('/en/secret-release/');

        $this->assertSame(404, $response->getStatusCode(), '§8.2.2: 404, never 403');
        $this->assertSame([], $this->brokenLinks(), 'and the private path is not in the operator-visible list');
    }

    /**
     * 🛑 A referrer that is not an http(s) URL is stored as nothing rather
     * than stored as itself.
     *
     * The header is reader-supplied, so `javascript:` and `data:` arrive
     * eventually. A rendered admin list is the one place they would be
     * dangerous, and the trim refuses them before they reach a column rather
     * than relying on the template to escape them for ever.
     */
    public function test_an_unusable_referrer_is_discarded_and_the_hit_is_still_recorded(): void
    {
        $this->document('/en/v1/moved.html', referer: 'javascript:alert(1)');

        $rows = $this->brokenLinks();

        $this->assertCount(1, $rows, 'the 404 is still a documentation-quality signal');
        $this->assertNull($rows[0]->referer);
    }

    /* ------------------------------------------------------------------ */

    private function document(string $path, ?string $referer = null, ?string $agent = null): Response
    {
        $server = [
            'REMOTE_ADDR' => self::READER,
            'HTTP_USER_AGENT' => $agent ?? 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
        ];

        if ($referer !== null) {
            $server['HTTP_REFERER'] = $referer;
        }

        return $this->app->handle(Request::create('http://'.$this->host.$path, 'GET', [], [], [], $server));
    }

    /** @return list<object{path: string, referer: string|null, hits: int|string}> */
    private function brokenLinks(): array
    {
        /** @var list<object{path: string, referer: string|null, hits: int|string}> $rows */
        $rows = array_values(
            DB::table('broken_links')
                ->where('project_id', (string) $this->project->getRawOriginal('id'))
                ->orderBy('path')
                ->get()
                ->all()
        );

        return $rows;
    }

    private function makeVersion(string $slug, string $visibility): ProjectVersion
    {
        $version = new ProjectVersion;

        $version->forceFill([
            'organisation_id' => $this->organisation->id,
            'project_id' => $this->project->id,
            'slug' => $slug,
            'kind' => 'release',
            'language' => 'en',
            'visibility' => $visibility,
            'ref_name' => $slug,
            'ref_kind' => 'tag',
        ])->save();

        return $version;
    }

    private function publish(ProjectVersion $version): void
    {
        $writer = new ArchiveWriter;
        $writer->add('html/index.html', '<!doctype html><html lang="en"><head></head><body><h1>Page</h1></body></html>');

        $archive = $writer->toTarGz($this->fixtures.'/'.bin2hex(random_bytes(4)).'.tar.gz');

        $this->context->for($this->organisation->id);

        /** @var Publisher $publisher */
        $publisher = app(Publisher::class);
        $publisher->publishUpload($version, $archive);
        $version->refresh();

        $this->context->forget();
        $this->context->for($this->organisation->id);
    }

    private function docsApex(): string
    {
        $apex = config('docup.origins.docs');

        return is_string($apex) && $apex !== '' ? $apex : 'docup-docs.test';
    }

    private function mountOnADefaultSubdomain(string $slug): void
    {
        $domainId = Uuid::v7();

        DB::table('domains')->insert([
            'id' => $domainId,
            'organisation_id' => $this->organisation->id,
            'host' => $slug.'.'.$this->docsApex(),
            'kind' => 'default_subdomain',
            'state' => 'active',
            'verified_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('domain_mounts')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'domain_id' => $domainId,
            'project_id' => $this->project->id,
            'path_prefix' => '',
            'mode' => 'canonical',
            'mount_exposure' => 'inherit',
            'position' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
