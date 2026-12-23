<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Metrics;

use App\Auth\OrganisationContext;
use App\Metrics\PulledGauges;
use App\Metrics\Sli;
use App\Metrics\SwallowedErrors;
use App\Metrics\SwallowSite;
use App\Models\Build;
use App\Models\Component;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Search\SearchGenerations;
use App\Search\SearchState;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The four §15.1 SLIs read from MySQL at scrape time.
 *
 * 🛑 Each is checked in BOTH directions. A gauge that always reports zero
 * passes every one-directional test ever written about it, and zero is the
 * reading an operator trusts most — so "it counts the thing" and "it does not
 * count the other thing" are both assertions here.
 */
final class PulledGaugesTest extends TestCase
{
    use DatabaseTransactions;

    private Organisation $organisation;

    private Project $project;

    private ProjectVersion $version;

    private Component $component;

    protected function setUp(): void
    {
        parent::setUp();

        $context = $this->app->make(OrganisationContext::class);
        $context->spanAllOrganisations();

        $this->organisation = Organisation::query()->create([
            'name' => 'Observed',
            'slug' => 'obs-'.bin2hex(random_bytes(4)),
        ]);

        $context->for($this->organisation->id);

        $this->project = Project::query()->create([
            'slug' => 'obs-'.bin2hex(random_bytes(3)),
            'name' => 'Observed',
            'visibility' => 'public',
        ]);

        $this->component = Component::query()->create([
            'key' => 'obs-'.bin2hex(random_bytes(4)),
            'name' => 'Observed',
            'min_access' => 'public',
        ]);

        $this->version = new ProjectVersion;
        $this->version->forceFill([
            'organisation_id' => $this->organisation->id,
            'project_id' => $this->project->id,
            'slug' => 'latest',
            'kind' => 'channel',
            'language' => 'en',
            'visibility' => 'public',
        ])->save();
    }

    /**
     * 🛑 A build that succeeded without becoming what readers get.
     *
     * §8.8.4 is explicit that `success_unpublished` is not a failure — one of
     * them is routine, two builds finished together and one won the pointer. A
     * PERSISTING one is the condition nothing else in the product reports: the
     * build says success, the version says published, and both are telling the
     * truth about different builds.
     */
    public function test_publish_lag_ages_the_oldest_unpublished_success(): void
    {
        $this->assertSame(0.0, $this->gauge(Sli::PublishLag), 'nothing waiting, and the series still exists');

        $this->build('success_unpublished', finishedAt: now()->subMinutes(30));

        $this->assertEqualsWithDelta(1800.0, $this->gauge(Sli::PublishLag), 60.0);
    }

    /**
     * 🛑 RM-668 (§15.1): a build that lost to a later publish is not lag.
     * The state is terminal, so the first lost race of an installation set
     * the gauge for ever and the documented alert never cleared.
     */
    public function test_publish_lag_ignores_a_build_a_later_publish_replaced(): void
    {
        $this->build('success_unpublished', finishedAt: now()->subDays(3));
        $this->build('published', finishedAt: now()->subDays(2));

        $this->assertSame(0.0, $this->gauge(Sli::PublishLag), '🛑 a lost race from days ago is still reported as lag');

        $this->build('success_unpublished', finishedAt: now()->subMinutes(20));
        $this->assertEqualsWithDelta(1200.0, $this->gauge(Sli::PublishLag), 60.0, 'one nothing published after still is');
    }

    /** ...and a published build is not lag, however old it is. */
    public function test_publish_lag_ignores_a_published_build(): void
    {
        $this->build('published', finishedAt: now()->subDays(400));

        $this->assertSame(0.0, $this->gauge(Sli::PublishLag));
    }

    /**
     * §15.1's "queue wait by organisation", labelled by slug.
     *
     * The slug rather than the UUID: an operator reading a graph knows which
     * organisation `acme` is, and a 36-character identifier is a lookup they
     * have to do by hand.
     */
    public function test_queue_wait_is_labelled_by_organisation_slug(): void
    {
        $this->build('queued', queuedAt: now()->subMinutes(10));

        $sample = $this->sampleFor(Sli::QueueWait);

        $this->assertNotNull($sample, 'a queued build publishes a queue-wait series');
        $this->assertSame(['organisation' => $this->organisation->slug], $sample['labels']);
        $this->assertEqualsWithDelta(600.0, $sample['value'], 60.0);
    }

    /** A running build is not a waiting one. */
    public function test_queue_wait_ignores_a_build_that_has_started(): void
    {
        $this->build('running', queuedAt: now()->subHours(3));

        $this->assertNull($this->sampleFor(Sli::QueueWait));
    }

    /**
     * 🛑 §8.12.21's lagging projects, counted the way the gate counts them.
     *
     * `<` and not `!=`, matching
     * {@see SearchGenerations::lagsPolicy()} exactly. A metric that
     * disagreed with the gate would have an operator chasing projects whose
     * search works — or worse, trusting a zero while search is disabled.
     */
    public function test_search_index_lag_counts_a_project_whose_policy_moved(): void
    {
        $this->assertSame(0.0, $this->gauge(Sli::SearchIndexLag));

        $this->project->forceFill([
            'search_generation' => 4,
            'search_policy_generation' => 7,
            'policy_generation' => 9,
        ])->save();

        $this->assertSame(1.0, $this->gauge(Sli::SearchIndexLag));
    }

    /**
     * 🛑 A never-indexed project is NOT lag.
     *
     * That is {@see SearchState::NotIndexed}, a different condition
     * with a different remedy: a project nobody has indexed is waiting for its
     * first build, while a lagging one had a working index that a policy change
     * invalidated. Summing them gives a number that is large on a fresh
     * installation and means nothing.
     */
    public function test_search_index_lag_excludes_a_project_never_indexed(): void
    {
        $this->project->forceFill([
            'search_generation' => 0,
            'search_policy_generation' => 0,
            'policy_generation' => 9,
        ])->save();

        $this->assertSame(0.0, $this->gauge(Sli::SearchIndexLag));
    }

    /**
     * §15.1's certificate issuance, as two counters rather than a ratio.
     *
     * 🛑 A rate is deliberately not exposed. A ratio computed in the exporter
     * is a ratio over an arbitrary window that cannot be re-windowed or
     * aggregated, and the first question an operator asks is "over what
     * period". Two counters answer every period.
     */
    public function test_certificate_issuance_is_counted_by_source_and_outcome(): void
    {
        $before = $this->issuance('public_acme', 'issued');

        DB::table('certificate_issuance_attempts')->insert([
            'id' => DB::raw('UUID_TO_BIN(UUID(), 1)'),
            'host' => 'metrics-gauge.test',
            'registered_domain' => 'metrics-gauge.test',
            'source' => 'public_acme',
            'outcome' => 'issued',
            'attempted_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->assertSame($before + 1.0, $this->issuance('public_acme', 'issued'));
    }

    /** One failed reading does not take the collectable ones down with it. */
    public function test_a_collector_failure_is_reported_and_isolated(): void
    {
        $healthy = $this->app->make(PulledGauges::class)->collect();
        $this->assertSame(0, $healthy['errors'], 'the premise: nothing fails on its own');

        /*
         * One reading made to fail, at its query: the test used to make none
         * fail, so collect() without its try/catch passed (RM-770, B59-4).
         */
        DB::connection()->beforeExecuting(static function (string $query): void {
            if (str_contains($query, 'certificate_issuance_attempts')) {
                throw new \RuntimeException('the issuance reading failed on purpose');
            }
        });

        SwallowedErrors::forgetThrottle();
        $before = SwallowedErrors::count(SwallowSite::PulledGauge);

        $collected = $this->app->make(PulledGauges::class)->collect();

        $this->assertSame(1, $collected['errors'], 'the failed reading is counted');
        $this->assertSame($before + 1, SwallowedErrors::count(SwallowSite::PulledGauge), 'and reported where an operator can read it');

        $slis = array_unique(array_map(static fn (array $sample): string => $sample['sli']->value, $collected['samples']));
        $this->assertContains(Sli::PublishLag->value, $slis, 'the other readings are still collected');
        $this->assertNotContains(Sli::CertificateIssuance->value, $slis, 'the premise: it was the issuance reading that failed');
    }

    /**
     * @param  array<string, string>  $labels
     * @return array{sli: Sli, labels: array<string, string>, value: float}|null
     */
    private function sampleFor(Sli $sli, array $labels = []): ?array
    {
        foreach ($this->app->make(PulledGauges::class)->collect()['samples'] as $sample) {
            if ($sample['sli'] === $sli && ($labels === [] || $sample['labels'] === $labels)) {
                return $sample;
            }
        }

        return null;
    }

    private function gauge(Sli $sli): float
    {
        $sample = $this->sampleFor($sli);

        return $sample === null ? -1.0 : $sample['value'];
    }

    private function issuance(string $source, string $outcome): float
    {
        $sample = $this->sampleFor(
            Sli::CertificateIssuance,
            ['source' => $source, 'outcome' => $outcome],
        );

        return $sample === null ? 0.0 : $sample['value'];
    }

    private function build(string $state, mixed $queuedAt = null, mixed $finishedAt = null): Build
    {
        $build = new Build;

        $build->forceFill([
            'organisation_id' => $this->organisation->id,
            'project_version_id' => $this->version->id,
            'component_id' => $this->component->id,
            'content_key' => bin2hex(random_bytes(32)),
            'state' => $state,
            'kind' => 'full',
            'queued_at' => $queuedAt,
            'started_at' => $state === 'queued' ? null : now()->subMinutes(5),
            'finished_at' => $finishedAt,
        ])->save();

        return $build;
    }
}
