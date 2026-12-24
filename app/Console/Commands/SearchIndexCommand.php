<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Auth\OrganisationContext;
use App\Models\Project;
use App\Search\Engines\MeilisearchEngine;
use App\Search\Indexer;
use App\Search\Jobs\IndexPublishedProject;
use App\Search\SearchDriver;
use App\Search\SearchEngine;
use App\Search\SearchRefused;
use App\Search\SectionExtractor;
use App\Support\Uuid;
use Illuminate\Console\Command;

/**
 * `docup:search-index` — §8.16's indexing pass, and how an operator reaches it.
 *
 * ## 🛑 Why indexing is a command and not a part of the publish
 *
 * 1. **§9.2 budgets the indexer, not the publisher.** A 5,000-page pass is
 *    seconds of CPU and tens of megabytes; inside a publish it would be inside
 *    the compare-and-swap transaction §8.8.4 requires to be a single row
 *    update.
 * 2. **§8.12.21's gate makes a lagging index safe.** Search is disabled rather
 *    than stale after a policy change, so an index that has not caught up is
 *    an outage of search and not a disclosure — which is the property that lets
 *    indexing be asynchronous at all.
 *
 * So a publish asks for a pass, which {@see IndexPublishedProject} runs through
 * this command, and `routes/console.php` runs it for every project each hour.
 *
 * ## 🛑 `--force` re-reads every artifact
 *
 * Without it, a build already indexed at the current
 * {@see SectionExtractor::VERSION} is skipped and no artifact byte
 * is read — which is §8.16.5's "indexed once". `--force` is the escape hatch
 * for a corrupted index and it costs a full re-extraction of every build in
 * every project it touches. Said out loud because the flag is one word and the
 * cost is not.
 */
final class SearchIndexCommand extends Command
{
    protected $signature = 'docup:search-index
        {--project= : Limit to one project, by slug or UUID}
        {--force : Re-extract every build even if it is already indexed at this extractor version}
        {--accept-filter-change : Declare a changed filterable attribute set and re-extract everything (§8.16.8)}
        {--limit=0 : Stop after this many projects (0 means no limit)}';

    protected $description
        = 'Index the default, stable and latest versions of every project for search';

    /** Index the default, stable and latest versions of every project for §8.16 search. */
    public function handle(Indexer $indexer, SearchEngine $engine, OrganisationContext $context): int
    {
        $this->line('  <options=bold>DocUp search index</>');
        $this->line('  engine: '.$engine->driver()->label());

        $acceptFilterChange = (bool) $this->option('accept-filter-change');
        $force = (bool) $this->option('force') || $acceptFilterChange;

        $this->line('  re-extract every build: '.($force ? 'yes' : 'no'));

        /*
         * 🛑 The index's settings before the first document. §8.16.8's
         * filterable set must be declared before anything is written, because
         * Meilisearch will not filter on an attribute it was not told about —
         * and a pass that wrote 200,000 documents first would then need the
         * full reindex §8.16.8 exists to avoid.
         *
         * A refusal here is {@see \App\Search\SearchRejection::FilterSetChanged}
         * and it stops the command: §8.16.8 calls that "a migration event", so
         * it is an operator's decision and not a thing the pass performs on its
         * own.
         *
         * `--accept-filter-change` is that decision (RM-151). It is a separate
         * flag rather than part of `--force` because `--force` is an ordinary
         * re-extraction an operator may run for other reasons, and it must
         * not rebuild the engine's whole index as a side effect. Accepting the
         * change implies `--force`: documents indexed before the change lack
         * the new attribute, so every one has to be written again.
         */
        if ($engine instanceof MeilisearchEngine) {
            try {
                $engine->declareSettings(allowReindex: $acceptFilterChange);
            } catch (SearchRefused $refused) {
                $this->components->error($refused->identifier().' — '.$refused->rejection->reason());
                $this->line('  Run with DOCUP_SEARCH_DRIVER unset to use the default engine, or run again with --accept-filter-change to reindex deliberately.');

                return self::FAILURE;
            }
        }

        if (! $engine->isReachable()) {
            $this->components->error(
                $engine->driver()->label().' is not reachable. Nothing was indexed.',
            );

            return self::FAILURE;
        }

        $projects = $this->projects($context);

        if ($projects === []) {
            $this->components->warn('No projects matched.');

            // 🛑 A --project that names nothing is a failure; an empty installation is not (RM-802, B26-13).
            $named = $this->option('project');

            return is_string($named) && $named !== '' ? self::FAILURE : self::SUCCESS;
        }

        $limit = max(0, (int) $this->option('limit'));

        $done = 0;
        $sections = 0;
        $reused = 0;
        $peak = 0;
        $failed = 0;

        foreach ($projects as $project) {
            if ($limit > 0 && $done >= $limit) {
                break;
            }

            /*
             * 🛑 One project's failure is its own (RM-467). The projects of
             * every organisation are in this list, in slug order, and an error
             * that ended the command left each later one unsearchable, every
             * hour, until somebody found the page that caused it.
             */
            try {
                $outcome = $indexer->indexProject($project, $force);
            } catch (\Throwable $failure) {
                report($failure);
                $failed++;
                $this->components->error(sprintf('%s was not indexed: %s', (string) $project->slug, mb_strimwidth($failure->getMessage(), 0, 300, '…')));

                if ($this->hasStopped($engine)) {
                    $this->components->error($engine->driver()->label().' stopped answering. The remaining projects were not indexed.');

                    return self::FAILURE;
                }

                continue;
            }

            $done++;
            $sections += $outcome->sections;
            $reused += $outcome->buildsReused;
            $peak = max($peak, $outcome->peakBytes);

            $this->line(sprintf('  %-40s %s', (string) $project->slug, $outcome->summary()));
        }

        $this->newLine();
        $this->line(sprintf(
            '  %d projects, %d sections live, %d builds reused rather than re-read, peak %.1f MiB',
            $done,
            $sections,
            $reused,
            $peak / 1048576,
        ));

        /*
         * 🛑 §8.16.1's threshold, reported where the operator is already
         * looking. `doctor` carries the same warning; printing it here too
         * means the person who just grew the corpus past the threshold learns
         * it at the moment they did, rather than the next time somebody runs
         * `doctor`.
         */
        $this->reportThreshold($engine);

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * The projects to index.
     *
     * 🛑 `acrossAllOrganisations`, because this is an installation-wide
     * operator action with no tenant of its own — and {@see Indexer} declares
     * each project's tenant with `withinOrganisation()` before touching
     * anything. §8.2.1's global scope would otherwise make this command index
     * nothing at all, silently, which is the shape of failure
     * `OrganisationContext` exists to prevent.
     *
     * @return list<Project>
     */
    private function projects(OrganisationContext $context): array
    {
        $slug = $this->option('project');

        /** @var list<Project> */
        return $context->acrossAllOrganisations(function () use ($slug): array {
            $query = Project::query()->orderBy('slug');

            if (is_string($slug) && $slug !== '') {
                $bytes = Uuid::tryToBytes($slug);

                if ($bytes !== null) {
                    $query->whereKey($bytes);
                } else {
                    $query->where('slug', $slug);
                }
            }

            return $query->get()->all();
        });
    }

    /** Whether the engine that answered when the command began no longer does. */
    private function hasStopped(SearchEngine $engine): bool
    {
        return ! $engine->isReachable();
    }

    /** §8.16.1's "doctor warning at the threshold", in the indexer's own output. */
    private function reportThreshold(SearchEngine $engine): void
    {
        $threshold = config('docup.search.meilisearch_recommended_above_sections');
        $threshold = is_numeric($threshold) ? (int) $threshold : 200_000;
        $count = $engine->sectionCount();

        if ($engine->driver() === SearchDriver::MysqlFulltext && $count > $threshold) {
            $this->components->warn(sprintf(
                'The index holds about %s sections, above §8.16.1\'s %s threshold. '
                .'Meilisearch is recommended above this size: §8.16.6 measured the filtered query at p95 80 ms '
                .'against 10 ms unfiltered, and a search wider than one project ranks every match it can reach.',
                number_format($count),
                number_format($threshold),
            ));
        }
    }
}
