<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Metrics;

use App\Search\SearchGenerations;
use App\Search\SearchState;
use App\Tls\CertificateSourceKind;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The four §15.1 SLIs that are a reading of the present, answered from MySQL at
 * scrape time.
 *
 * {@see Sli} states the rule: a counter has history to accumulate and so needs
 * something to add to it when the event happens, while a gauge is the current
 * value of something the database already knows. Querying a gauge on demand is
 * strictly better than maintaining it — it cannot drift, it survives a cache
 * flush, and it costs nothing until somebody scrapes.
 *
 * ## 🛑 Every query here is bounded, and that is a requirement rather than a
 * preference
 *
 * A scrape happens on Prometheus's cadence, not DocUp's — commonly every 15
 * seconds, forever. An unbounded query behind a metrics endpoint is a
 * background load with no obvious cause: it does not appear in request traces,
 * no user triggered it, and the installation that notices is the large one.
 * `2026_12_08_200000_index_builds_by_state_for_metrics` exists for this reason.
 *
 * ## 🛑 Failure is a missing series, never a 500
 *
 * A scrape that errors tells an operator nothing except that monitoring is
 * broken — and it breaks the series that *were* collectable alongside the one
 * that was not. Each reading is therefore independently guarded and an
 * unanswerable one is simply absent, which Prometheus shows as a gap. The
 * exposition adds `docup_metrics_collection_errors` so the gap has a cause
 * (§15.1 names nine SLIs; this is not a tenth, it is the endpoint describing
 * itself).
 */
final readonly class PulledGauges
{
    /** @param  CarbonImmutable|null  $now  a fixed clock for tests; null reads the clock */
    public function __construct(private ?CarbonImmutable $now = null) {}

    /**
     * Every pulled series, ready for exposition.
     *
     * @return array{samples: list<array{sli: Sli, labels: array<string, string>, value: float}>, errors: int}
     */
    public function collect(): array
    {
        $samples = [];
        $errors = 0;

        foreach ([
            fn (): array => $this->publishLag(),
            fn (): array => $this->queueWait(),
            fn (): array => $this->searchIndexLag(),
            fn (): array => $this->certificateIssuance(),
        ] as $reading) {
            try {
                foreach ($reading() as $sample) {
                    $samples[] = $sample;
                }
            } catch (\Throwable $failure) {
                /*
                 * Counted for this scrape, and reported so the count has a
                 * cause somewhere an operator can read it (Q-18).
                 */
                $errors++;
                SwallowedErrors::report(SwallowSite::PulledGauge, $failure);
            }
        }

        return ['samples' => $samples, 'errors' => $errors];
    }

    /**
     * §8.8.4's `success_unpublished`, aged.
     *
     * A build in that state produced valid artifacts and lost the
     * compare-and-swap, which §8.8.4 is explicit is *not* a failure. One of
     * them is routine — two builds finished together and one won. A *persisting*
     * one means the pointer never moved afterwards, so readers are being served
     * something older than what was built, and nothing else in the product
     * reports that: the build says success, the version says published, and both
     * are telling the truth about different builds.
     *
     * Zero when there is nothing waiting, rather than an absent series: "the
     * lag is zero" is a fact an operator wants to see asserted, and an absent
     * series would be indistinguishable from the collector having failed.
     *
     * @return list<array{sli: Sli, labels: array<string, string>, value: float}>
     */
    private function publishLag(): array
    {
        /*
         * 🛑 Only one newer than anything its version has published since
         * (RM-668, §15.1). The state is terminal and rows are kept, so the
         * first lost race of an installation's life set the gauge's minimum
         * for ever and the documented alert never cleared. A build that lost
         * to a newer publish is not lag; one nothing published after is.
         */
        /** @var object{oldest: string|null}|null $row */
        $row = DB::table('builds as waiting')
            ->where('waiting.state', 'success_unpublished')
            ->whereNotExists(static function ($later): void {
                $later->selectRaw('1')
                    ->from('builds as served')
                    ->whereColumn('served.project_version_id', 'waiting.project_version_id')
                    ->whereRaw('served.component_id <=> waiting.component_id')
                    ->where('served.state', 'published')
                    ->whereColumn('served.finished_at', '>=', 'waiting.finished_at');
            })
            ->selectRaw('MIN(waiting.finished_at) AS oldest')
            ->first();

        $oldest = $row->oldest ?? null;

        return [[
            'sli' => Sli::PublishLag,
            'labels' => [],
            'value' => is_string($oldest)
                ? max(0.0, (float) $this->clock()->diffInSeconds(CarbonImmutable::parse($oldest), absolute: true))
                : 0.0,
        ]];
    }

    /**
     * §15.1's "queue wait by organisation", by organisation slug.
     *
     * 🛑 **Only organisations with something queued get a series.** The label is
     * the one unbounded dimension in §15.1's list, and an installation with
     * 5,000 organisations would otherwise publish 5,000 series on every scrape,
     * 4,990 of them reading zero. Prometheus charges for series, not for
     * samples, and a metric that is mostly zeros is how a monitoring bill
     * becomes a reason to stop monitoring.
     *
     * The cost of that choice, stated: `docup_queue_wait_seconds` has no series
     * for an idle organisation, so an alert must be written as
     * `docup_queue_wait_seconds > 600` and not as a comparison that expects the
     * series to exist. The operator documentation says so beside the example.
     *
     * The **slug**, not the UUID: an operator reading a graph at 3am knows which
     * organisation `acme` is, and a 36-character identifier is a lookup they
     * have to do by hand. Organisation slugs are already unique (§8.2.1) and
     * already appear in URLs, so this exposes nothing a dashboard URL does not.
     *
     * @return list<array{sli: Sli, labels: array<string, string>, value: float}>
     */
    private function queueWait(): array
    {
        /** @var list<object{slug: string|null, oldest: string|null}> $rows */
        $rows = DB::table('builds')
            ->join('organisations', 'organisations.id', '=', 'builds.organisation_id')
            ->where('builds.state', 'queued')
            ->groupBy('organisations.slug')
            ->selectRaw('organisations.slug AS slug, MIN(builds.queued_at) AS oldest')
            ->get()
            ->all();

        $samples = [];

        foreach ($rows as $row) {
            if (! is_string($row->slug) || ! is_string($row->oldest)) {
                continue;
            }

            $samples[] = [
                'sli' => Sli::QueueWait,
                'labels' => ['organisation' => $row->slug],
                'value' => max(0.0, (float) $this->clock()->diffInSeconds(
                    CarbonImmutable::parse($row->oldest),
                    absolute: true,
                )),
            ];
        }

        return $samples;
    }

    /**
     * §8.12.21's projects whose search is disabled rather than stale.
     *
     * The comparison is `<` and not `!=`, matching
     * {@see SearchGenerations::lagsPolicy()} exactly — stated here
     * because a metric that disagreed with the gate would have an operator
     * chasing projects whose search works, or worse, trusting a zero while
     * search is off.
     *
     * 🛑 Never-indexed projects are deliberately **not** counted. That is
     * {@see SearchState::NotIndexed}, a different condition with a
     * different remedy: a project nobody has indexed is waiting for its first
     * build, while a lagging one had a working index that a policy change
     * invalidated. Summing them would produce a number that is large on a fresh
     * installation and means nothing.
     *
     * @return list<array{sli: Sli, labels: array<string, string>, value: float}>
     */
    private function searchIndexLag(): array
    {
        $lagging = DB::table('projects')
            ->whereNull('deleted_at')
            ->where('search_generation', '>', 0)
            ->whereColumn('search_policy_generation', '<', 'policy_generation')
            ->count();

        return [[
            'sli' => Sli::SearchIndexLag,
            'labels' => [],
            'value' => (float) $lagging,
        ]];
    }

    /**
     * §15.1's "certificate issuance success rate", as the two counters the rate
     * is computed from.
     *
     * 🛑 A **rate is not exposed**, and that is the Prometheus convention rather
     * than a shortcut: a ratio computed in the exporter is a ratio over an
     * arbitrary window that cannot be re-windowed or aggregated, and the first
     * question an operator asks is "over what period". Two counters answer every
     * period: `rate(docup_certificate_issuance_attempts_total{outcome="issued"}[1h])`
     * over the sum of outcomes is the success rate, for whatever hour they pick.
     *
     * Read from `certificate_issuance_attempts` rather than counted at event
     * time, which {@see Sli} explains: the table already holds one durable row
     * per attempt, no §20.3 retention class purges it, and it is small — one row
     * per issuance, not per request. A second copy of that count maintained in
     * Valkey could only disagree with it.
     *
     * 🛑 `certificates` could not answer this. Its `state` enum is
     * `active|superseded|revoked` with no failure case, because a failed
     * issuance produces no certificate — "no row is the whole signal", as
     * {@see CertificateSourceKind} puts it. A success rate derived from
     * that table would read 100% on an installation where issuance was failing
     * for every host.
     *
     * @return list<array{sli: Sli, labels: array<string, string>, value: float}>
     */
    private function certificateIssuance(): array
    {
        /** @var list<object{source: string|null, outcome: string|null, attempts: int|string}> $rows */
        $rows = DB::table('certificate_issuance_attempts')
            ->groupBy('source', 'outcome')
            ->selectRaw('source, outcome, COUNT(*) AS attempts')
            ->get()
            ->all();

        $samples = [];

        foreach ($rows as $row) {
            if (! is_string($row->source) || ! is_string($row->outcome)) {
                continue;
            }

            $samples[] = [
                'sli' => Sli::CertificateIssuance,
                'labels' => ['source' => $row->source, 'outcome' => $row->outcome],
                'value' => (float) $row->attempts,
            ];
        }

        return $samples;
    }

    private function clock(): CarbonImmutable
    {
        return $this->now ?? CarbonImmutable::now();
    }
}
