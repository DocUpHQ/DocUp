<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Serving\RoutingSnapshotLoader;
use App\Support\Invalidation;
use App\Support\Uuid;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Seed the scale §9.2 names, so its budgets can be measured rather than hoped.
 *
 * 🛑 **§9.2's budgets are measured "at 500 projects, 10,000 versions, 2,000
 * domains", and until this command existed there was no way to stand at that
 * scale.** A latency figure from a seven-row fixture is not a smaller version
 * of the real answer — it is a different question, because every table here is
 * indexed and an index's whole point is that it changes shape with cardinality.
 *
 * What it builds, from §9.2's own row:
 *
 * - 500 projects across a small number of organisations
 * - 10,000 project versions, 20 per project
 * - 2,000 custom domains, each with one or more mounts
 *
 * 🛑 **Deliberately NOT a fixture for correctness tests.** The rows are
 * plausible in shape and arbitrary in content; nothing here should be asserted
 * on. It exists to put realistic cardinality under the five queries
 * {@see RoutingSnapshotLoader} makes, and the index decisions
 * those queries depend on.
 *
 * @see PerfMeasureCommand the other half
 */
final class PerfSeedCommand extends Command
{
    /**
     * 🛑 `--force` is required in production and the command still refuses.
     *
     * There is no flag that makes this run against a production database. The
     * rows are indistinguishable from real projects to every part of the
     * product that lists, bills, serves or backs them up, and an operator who
     * ran this once would be deleting invented projects by hand forever.
     */
    protected $signature = 'docup:perf:seed
        {--projects=500 : How many projects (§9.2 measures at 500)}
        {--versions-per-project=20 : 500 x 20 = §9.2\'s 10,000 versions}
        {--domains=2000 : How many custom domains (§9.2 measures at 2,000)}
        {--sections=500000 : Indexed search sections (§9.2 measures search at 500k)}
        {--fresh : Delete a previous seed of this command before seeding}';

    protected $description = 'Seed §9.2\'s measurement scale: 500 projects, 10,000 versions, 2,000 domains';

    /**
     * Every seeded row carries this marker, so `--fresh` can remove exactly
     * what this command made and nothing a person created.
     *
     * 🛑 A prefix rather than a flag column: a column would have to be added
     * to five tables and classified (§8.22.7), and it would then exist in
     * production schemas to support something that must never run there.
     */
    private const string MARKER = 'perfseed-';

    /** Distinct terms in the seeded corpus; the tail is what makes a query selective. */
    private const int VOCABULARY = 5_000;

    /** Words per section, in the range a real documentation section holds. */
    private const int WORDS_PER_SECTION = 60;

    /** How many rows go in one insert. Chosen to stay inside max_allowed_packet. */
    private const int CHUNK = 500;

    /** Seed §9.2's measurement scale: 500 projects, 10,000 versions, 2,000 domains. */
    public function handle(): int
    {
        if (app()->environment('production')) {
            $this->components->error(
                'Refusing to run in production. This command invents projects, versions and '
                .'domains that every other part of DocUp will treat as real.',
            );

            return self::FAILURE;
        }

        $projectCount = (int) $this->option('projects');
        $perProject = (int) $this->option('versions-per-project');
        $domainCount = (int) $this->option('domains');

        if ($projectCount < 1 || $perProject < 1 || $domainCount < 1) {
            $this->components->error('Counts must be positive.');

            return self::FAILURE;
        }

        if ($this->option('fresh')) {
            $this->removePreviousSeed();
        }

        $organisations = $this->seedOrganisations();
        $projects = $this->seedProjects($organisations, $projectCount);
        $versions = $this->seedVersions($projects, $perProject);
        $this->seedDomains($projects, $domainCount);
        $sections = $this->seedSections($versions, (int) $this->option('sections'));

        $this->newLine();
        $this->components->info(sprintf(
            'Seeded %d projects, %d versions, %d domains and %d sections. '
            .'Measure with `docup:perf:measure`.',
            count($projects),
            count($versions),
            $domainCount,
            $sections,
        ));

        return self::SUCCESS;
    }

    /**
     * 🛑 More than one organisation, on purpose.
     *
     * Every query in the resolution path runs under a tenancy scope, and a
     * single-organisation seed would let an index that ignores
     * `organisation_id` look fast. Ten is enough to make the column selective
     * without making the seed a tenancy test.
     *
     * @return list<string> raw 16-byte keys
     */
    private function seedOrganisations(): array
    {
        $rows = [];
        $ids = [];

        for ($i = 0; $i < 10; $i++) {
            $id = Uuid::v7();
            $ids[] = $id;

            $rows[] = [
                'id' => $id,
                'name' => 'Perf Seed Org '.$i,
                'slug' => self::MARKER.'org-'.$i,
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }

        DB::table('organisations')->insert($rows);

        $this->components->twoColumnDetail('organisations', (string) count($ids));

        return $ids;
    }

    /**
     * @param  list<string>  $organisations
     * @return list<array{id: string, organisation_id: string, slug: string}>
     */
    private function seedProjects(array $organisations, int $count): array
    {
        $projects = [];
        $rows = [];

        for ($i = 0; $i < $count; $i++) {
            $id = Uuid::v7();
            $organisation = $organisations[$i % count($organisations)];
            $slug = self::MARKER.'project-'.$i;

            $projects[] = ['id' => $id, 'organisation_id' => $organisation, 'slug' => $slug];

            $rows[] = [
                'id' => $id,
                'organisation_id' => $organisation,
                'slug' => $slug,
                'name' => 'Perf Seed Project '.$i,
                /*
                 * A spread of visibilities, because §9.2's authorisation budget
                 * is about the decision and a seed that is all `public` would
                 * never reach the lattice at all.
                 */
                'visibility' => ['public', 'authenticated', 'members', 'restricted'][$i % 4],
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }

        foreach (array_chunk($rows, self::CHUNK) as $chunk) {
            DB::table('projects')->insert($chunk);
        }

        $this->components->twoColumnDetail('projects', (string) count($projects));

        return $projects;
    }

    /**
     * @param  list<array{id: string, organisation_id: string, slug: string}>  $projects
     * @return list<array{project: array{id: string, organisation_id: string, slug: string}, version_id: string}>
     */
    private function seedVersions(array $projects, int $perProject): array
    {
        $rows = [];
        $written = 0;
        $pairs = [];

        foreach ($projects as $project) {
            for ($v = 0; $v < $perProject; $v++) {
                $versionId = Uuid::v7();
                /*
                 * One channel, the rest releases. §8.7's comparator and
                 * §8.11's redirect both behave differently for a channel, so a
                 * seed of only releases would exercise one branch.
                 */
                $isChannel = $v === 0;

                $pairs[] = ['project' => $project, 'version_id' => $versionId];

                $rows[] = [
                    'id' => $versionId,
                    'organisation_id' => $project['organisation_id'],
                    'project_id' => $project['id'],
                    'kind' => $isChannel ? 'channel' : 'release',
                    'slug' => $isChannel ? 'latest' : sprintf('v%d.%d.0', intdiv($v, 10), $v % 10),
                    'visibility' => ['public', 'authenticated', 'members', 'restricted'][$v % 4],
                    'created_at' => now(),
                    'updated_at' => now(),
                ];

                $written++;

                if (count($rows) >= self::CHUNK) {
                    DB::table('project_versions')->insert($rows);
                    $rows = [];
                }
            }
        }

        if ($rows !== []) {
            DB::table('project_versions')->insert($rows);
        }

        $this->components->twoColumnDetail('project_versions', (string) $written);

        return $pairs;
    }

    /**
     * @param  list<array{id: string, organisation_id: string, slug: string}>  $projects
     */
    private function seedDomains(array $projects, int $count): void
    {
        $domainRows = [];
        $mountRows = [];

        for ($i = 0; $i < $count; $i++) {
            $project = $projects[$i % count($projects)];
            $domainId = Uuid::v7();

            $domainRows[] = [
                'id' => $domainId,
                'organisation_id' => $project['organisation_id'],
                /*
                 * 🛑 `.invalid` is reserved by RFC 2606 and can never resolve
                 * in DNS, so a seed that escaped into a real installation
                 * cannot be certified, cannot be verified, and cannot be
                 * mistaken for a host somebody owns.
                 */
                'host' => self::MARKER.$i.'.example.invalid',
                'kind' => 'custom',
                'state' => 'active',
                'verified_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ];

            /*
             * Most domains carry one mount and some carry several, because
             * §18.8 measured the longest-prefix scan at 100 mounts and a seed
             * of one mount each would never exercise it.
             */
            $mounts = $i % 50 === 0 ? 20 : 1;

            for ($m = 0; $m < $mounts; $m++) {
                $mounted = $projects[($i + $m) % count($projects)];

                $mountRows[] = [
                    'id' => Uuid::v7(),
                    'organisation_id' => $project['organisation_id'],
                    'domain_id' => $domainId,
                    'project_id' => $mounted['id'],
                    'path_prefix' => $m === 0 ? '' : 'p'.$m,
                    'mode' => 'serve',
                    'mount_exposure' => 'inherit',
                    'position' => $m,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }

            /*
             * 🛑 Both buffers flush together, parents first, and the two are
             * never flushed independently.
             *
             * `domain_mounts.domain_id` is a real foreign key, so a mount may
             * only be written after the domain it names. Flushing each buffer
             * when it alone filled up looked correct and was not: the mount
             * buffer fills faster (some domains carry twenty), so it reached
             * the chunk size while the domain rows it referenced were still in
             * memory, and the insert failed with error 1452.
             *
             * A 60-domain seed never reached either threshold and passed,
             * which is why this is written down - the bug is invisible at any
             * size small enough to be convenient to test.
             */
            if (count($domainRows) >= self::CHUNK || count($mountRows) >= self::CHUNK) {
                $this->flushDomains($domainRows, $mountRows);
            }
        }

        $this->flushDomains($domainRows, $mountRows);

        $this->components->twoColumnDetail('domains', (string) $count);
        $this->components->twoColumnDetail(
            'domain_mounts',
            (string) DB::table('domain_mounts')->count(),
        );
    }

    /**
     * Seed §9.2's search corpus: 500,000 indexed sections.
     *
     * 🛑 **The term distribution is the whole difficulty, and the first
     * version of this method got it wrong in a way that invalidated the
     * measurement completely.**
     *
     * That version drew every section's words from a 30-term vocabulary. It
     * looked reasonable - real words, varied per section - and it produced a
     * corpus in which **a two-term `AND` query matched all 500,000 rows**,
     * verified by counting them. The search measurement was therefore timing
     * "rank and sort half a million matched rows", which is not search and is
     * not a shape any real documentation corpus has. A fast figure would have
     * been meaningless and a slow one would have condemned the product for the
     * seeder's error.
     *
     * Real prose is Zipfian: a handful of terms appear everywhere, and the
     * long tail appears in a few documents each. What search latency actually
     * depends on is the size of a query's matching set, so that distribution
     * is reproduced here directly - term of rank k is drawn with probability
     * proportional to 1/k, over a vocabulary of {@see self::VOCABULARY} terms.
     * A query for a mid-tail term then matches a small fraction of the corpus,
     * which is the case an operator's readers will actually generate.
     *
     * 🛑 **Spread across builds, because the query filters by build.**
     * `search_documents` is indexed on `(build_id, build_generation)` and a
     * reader's search is scoped to the builds they may read. A corpus under one
     * build id would make that filter free.
     *
     * @param  list<array{project: array{id: string, organisation_id: string, slug: string}, version_id: string}>  $versions
     * @return int how many section rows were written
     */
    private function seedSections(array $versions, int $target): int
    {
        if ($target < 1 || $versions === []) {
            $this->components->twoColumnDetail('search_documents', 'skipped');

            return 0;
        }

        $vocabulary = self::vocabulary();
        $cumulative = self::zipfCumulative(count($vocabulary));

        /*
         * 🛑 Each build belongs to a real seeded version, and a matching
         * `search_mount_scopes` row is written for it.
         *
         * The first version of this seeder invented build ids with nothing
         * behind them, which forced the measurement to construct an
         * `AuthorisedScope` by hand and call the engine directly - bypassing
         * `SearchQuery`, the path a reader's search actually takes, and
         * tripping §8.16.6's architecture test in the process. A synthetic
         * scope is also the kind of shortcut that makes a figure untrustworthy:
         * §8.16.6 makes the scope the whole visibility filter, so inventing one
         * skips the filter the budget is supposed to include.
         *
         * `search_mount_scopes` is the projection the query path reads
         * (`SearchScopes::rowsFor`), so seeding it is what lets the measurement
         * go through the real seam.
         */
        $builds = [];

        for ($b = 0, $n = max(1, intdiv($target, 2000)); $b < $n; $b++) {
            $builds[] = [
                'id' => Uuid::v7(),
                'pair' => $versions[$b % count($versions)],
            ];
        }

        $projects = $this->seedMountScopes($builds);

        /*
         * 🛑 The policy each project is under, read before any section is
         * written. That is the order Invalidation::advanceSearchGeneration()
         * requires of an indexer, and the seed follows it like any other
         * writer (RM-232).
         */
        $policies = DB::table('projects')->whereIn('id', $projects)->pluck('policy_generation', 'id')->all();

        $rows = [];
        $written = 0;
        $sectionsByProject = [];

        for ($i = 0; $i < $target; $i++) {
            $words = [];

            for ($w = 0; $w < self::WORDS_PER_SECTION; $w++) {
                $words[] = $vocabulary[self::zipfDraw($cumulative)];
            }

            /*
             * The title draws from the same distribution but from the head of
             * it, because a real page title is made of common words.
             */
            $title = $vocabulary[self::zipfDraw($cumulative)]
                .' '.$vocabulary[random_int(0, 50)];

            $path = sprintf('/page-%d.html', intdiv($i, 8));
            $anchor = 'section-'.($i % 8);

            /*
             * `path_hash` and `anchor_hash` are generated columns and are
             * deliberately absent below: MySQL refuses an insert that supplies
             * one (error 3105), which is the schema refusing to let two
             * sources of truth exist for the same value.
             */
            $build = $builds[$i % count($builds)];
            $sectionsByProject[$build['pair']['project']['id']] = ($sectionsByProject[$build['pair']['project']['id']] ?? 0) + 1;

            $rows[] = [
                'uuid' => Uuid::v7(),
                'build_id' => $build['id'],
                'build_generation' => 1,
                'language' => 'en',
                'path' => $path,
                'anchor' => $anchor,
                'title' => $title,
                'heading_path' => $title,
                'page_title' => $vocabulary[random_int(0, 50)].' guide',
                'content' => implode(' ', $words),
                'page_rank' => 0,
                'position' => $i % 8,
                'extracted_from' => 'html',
                'extractor_version' => 1,
                'created_at' => now(),
            ];

            $written++;

            if (count($rows) >= self::CHUNK) {
                DB::table('search_documents')->insert($rows);
                $rows = [];

                if ($written % 100_000 === 0) {
                    $this->components->twoColumnDetail(
                        'search_documents',
                        number_format($written).' of '.number_format($target),
                    );
                }
            }
        }

        if ($rows !== []) {
            DB::table('search_documents')->insert($rows);
        }

        /*
         * 🛑 Generation 1 becomes live only now, after every section exists,
         * and only through the registry (RM-232).
         * Until Phase 45 this seed set `search_generation` itself, before
         * writing any section, and the architecture rule that reads epoch
         * increments could not see an assignment.
         */
        foreach ($projects as $projectId) {
            Invalidation::advanceSearchGeneration(
                $projectId,
                generation: 1,
                policyGeneration: (int) ($policies[$projectId] ?? 0),
                sections: $sectionsByProject[$projectId] ?? 0,
            );
        }

        $this->components->twoColumnDetail('search_documents', number_format($written));

        return $written;
    }

    /**
     * The scope projection the query path reads.
     *
     * 🛑 `search_mount_scopes.generation` must equal the project's
     * `search_generation` or `SearchScopes::rowsFor()` matches nothing and
     * every search returns empty - fast, and measuring the guard clause rather
     * than the query. The rows are written at generation 1, and the caller
     * advances each project returned here to generation 1 once its sections
     * exist (RM-232).
     *
     * `search_policy_generation` is set to the `policy_generation` read before
     * the sections were written, because §8.12.21 disables a project's search
     * while the former lags the latter, and a seed that tripped that gate would
     * also measure nothing.
     *
     * @param  list<array{id: string, pair: array{project: array{id: string, organisation_id: string, slug: string}, version_id: string}}>  $builds
     * @return list<string> the projects given scope rows, as raw 16-byte keys
     */
    private function seedMountScopes(array $builds): array
    {
        $rows = [];
        $projectIds = [];

        foreach ($builds as $build) {
            $project = $build['pair']['project'];
            $projectIds[$project['id']] = true;

            $rows[] = [
                'id' => Uuid::v7(),
                'organisation_id' => $project['organisation_id'],
                'project_id' => $project['id'],
                'project_version_id' => $build['pair']['version_id'],
                'build_id' => $build['id'],
                'build_generation' => 1,
                'generation' => 1,
                'scope' => 'public',
                'min_access' => null,
                'language' => 'en',
                'channel' => 'stable',
                'created_at' => now(),
            ];
        }

        foreach (array_chunk($rows, self::CHUNK) as $chunk) {
            DB::table('search_mount_scopes')->insert($chunk);
        }

        $this->components->twoColumnDetail('search_mount_scopes', (string) count($rows));

        return array_map(strval(...), array_keys($projectIds));
    }

    /**
     * A synthetic but Zipf-usable vocabulary.
     *
     * Real documentation words at the head, so a reader of the seeded corpus
     * can tell what it is, and generated tokens for the tail - what matters to
     * an inverted index is the number of distinct terms and the length of each
     * posting list, not whether a token is a dictionary word.
     *
     * 🛑 Every generated token is at least four characters, because
     * InnoDB's `innodb_ft_min_token_size` defaults to 3 and anything shorter
     * would be silently dropped from the index - a corpus whose tail does not
     * exist in the index is the earlier mistake in a subtler form.
     *
     * @return list<string>
     */
    private static function vocabulary(): array
    {
        $head = [
            'deployment', 'configuration', 'authentication', 'reference', 'quickstart',
            'migration', 'troubleshooting', 'webhook', 'pipeline', 'artifact', 'manifest',
            'resolver', 'container', 'certificate', 'retention', 'provisioning', 'schema',
            'endpoint', 'credential', 'repository', 'component', 'renderer', 'navigation',
            'theme', 'search', 'index', 'backup', 'restore', 'upgrade', 'rotation',
            'install', 'cluster', 'network', 'storage', 'database', 'session', 'request',
            'response', 'header', 'version', 'release', 'channel', 'branch', 'commit',
            'template', 'variable', 'function', 'parameter', 'example', 'tutorial',
        ];

        $vocabulary = $head;

        for ($i = count($head); $i < self::VOCABULARY; $i++) {
            $vocabulary[] = 'topic'.$i;
        }

        return $vocabulary;
    }

    /**
     * Cumulative weights for a Zipf draw over `$size` ranks.
     *
     * @return list<float>
     */
    private static function zipfCumulative(int $size): array
    {
        $cumulative = [];
        $total = 0.0;

        for ($k = 1; $k <= $size; $k++) {
            $total += 1.0 / $k;
            $cumulative[] = $total;
        }

        /* Normalised once, so each draw is one binary search and no division. */
        foreach ($cumulative as $i => $value) {
            $cumulative[$i] = $value / $total;
        }

        return $cumulative;
    }

    /**
     * One Zipf-distributed index, by binary search over the cumulative weights.
     *
     * @param  list<float>  $cumulative
     */
    private static function zipfDraw(array $cumulative): int
    {
        $target = random_int(0, PHP_INT_MAX - 1) / PHP_INT_MAX;

        $low = 0;
        $high = count($cumulative) - 1;

        while ($low < $high) {
            $mid = intdiv($low + $high, 2);

            if ($cumulative[$mid] < $target) {
                $low = $mid + 1;
            } else {
                $high = $mid;
            }
        }

        return $low;
    }

    /**
     * Write both buffers, parents before children, and empty them.
     *
     * @param  list<array<string, mixed>>  $domainRows  emptied by reference
     * @param  list<array<string, mixed>>  $mountRows  emptied by reference
     */
    private function flushDomains(array &$domainRows, array &$mountRows): void
    {
        if ($domainRows !== []) {
            DB::table('domains')->insert($domainRows);
            $domainRows = [];
        }

        if ($mountRows !== []) {
            DB::table('domain_mounts')->insert($mountRows);
            $mountRows = [];
        }
    }

    /**
     * Remove a previous seed, and only a previous seed.
     *
     * 🛑 Deletion is keyed on the marker in every case, never on "everything
     * in this table". A developer who seeded into a database that also holds
     * their own test projects must not lose them to a `--fresh`.
     */
    private function removePreviousSeed(): void
    {
        $organisations = DB::table('organisations')
            ->where('slug', 'like', self::MARKER.'%')
            ->pluck('id')
            ->all();

        if ($organisations === []) {
            $this->components->twoColumnDetail('previous seed', 'none found');

            return;
        }

        /*
         * Children before parents: these tables carry real foreign keys and the
         * database is right to refuse the other order.
         */
        foreach ([
            'search_mount_scopes',
            'domain_mounts',
            'domains',
            'project_versions',
            'projects',
        ] as $table) {
            DB::table($table)->whereIn('organisation_id', $organisations)->delete();
        }

        DB::table('organisations')->whereIn('id', $organisations)->delete();

        /*
         * 🛑 `search_documents` carries no `organisation_id` - §10 keeps the
         * table deliberately free of foreign keys and of a tenancy column, so
         * it cannot be cleared by organisation like the others. The seeded rows
         * are identifiable by their `extractor_version` of 1 paired with a
         * `page-N.html` path, which is this seeder's shape and not a real
         * generator's. Narrower than the marker used elsewhere, so it is
         * spelled out rather than left to look like an oversight.
         */
        DB::table('search_documents')
            ->where('path', 'like', '/page-%.html')
            ->where('extractor_version', 1)
            ->delete();

        $this->components->twoColumnDetail(
            'previous seed',
            'removed '.count($organisations).' organisations',
        );
    }
}
