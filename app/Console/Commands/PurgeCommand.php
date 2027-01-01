<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Artifacts\ArtifactReaper;
use App\Artifacts\GarbageCollector;
use App\Artifacts\LiveBuilds;
use App\Artifacts\OrphanPrefixes;
use App\Audit\ActorType;
use App\Audit\Audit;
use App\Auth\OrganisationContext;
use App\Auth\Providers\Bindings;
use App\Auth\RoleAssignments;
use App\Branding\Assets\AssetStore;
use App\Branding\ThemeAssets;
use App\Models\Build;
use App\Models\Component;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Projects\ProjectRemains;
use App\Retention\Purgeable;
use App\Retention\Retention;
use App\Retention\RetentionClass;
use App\Retention\RetentionSweep;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * `docup:purge` — §8.22.6's mandatory hard purge, and the sweep of the
 * retention classes §8.22.8 makes it the owner of.
 *
 * ## The hard purge
 *
 * 🛑 §8.22.6: "`deleted_at` MUST be a **recovery window, not a state**: a
 * mandatory scheduled hard purge at 30 days, not operator-optional, documented
 * as the erasure latency floor."
 *
 * The reason that word "mandatory" is in the specification: a soft delete that
 * is never hard-purged retains personal data indefinitely while the product
 * tells people it was erased. Thirty days is then the honest answer to "how
 * long until my data is gone", and the number only means anything if something
 * actually runs. So this is scheduled rather than offered, and it reports what
 * it destroyed — a purge job that runs silently is one nobody notices has
 * stopped.
 *
 * 🛑 The models it reaches are declared in {@see Purgeable::MODELS}, not
 * written here, and an architecture test holds the list to the schema. A
 * list written here falls behind as soft-deletable models are added, and a
 * model it misses keeps its rows — a deleted team's membership rows are
 * personal data by §8.22.7's own register — behind a `deleted_at` for ever
 * while the report says success.
 *
 * ## One named owner per class (§8.22.8)
 *
 * §8.22.8 requires the §20.3 retention table to exist "as one configuration
 * block" with exactly one named owner per class and a `retention:report`
 * command. This job owns the classes nothing else does, and it is
 * **accountable for every class**: it names the owner of each one it does not
 * sweep. A class may be owned by a specialist whose own schedule
 * and exit criteria already prove it — `docup:analytics-retention`,
 * `docup:previews:purge`, `docup:webhooks:prune`, `docup:domains:verify
 * --purge` — or by §8.22.1's separate maintenance principal, which the
 * application's database user cannot stand in for.
 *
 * 🛑 What this job must never do is sweep a class a specialist already sweeps.
 * Two jobs deleting the same rows on two different numbers is "mutually
 * inconsistent" in the most expensive way, and §8.22.8's own rationale names
 * it. So the owner is declared once, in the one configuration block, and this
 * command sweeps what it owns, names who owns the rest, and reports a class
 * nothing sweeps as a finding rather than leaving it to be assumed.
 */
final class PurgeCommand extends Command
{
    protected $signature = 'docup:purge
        {--dry-run : Report what would be destroyed without destroying it}
        {--json : Machine-readable output}';

    protected $description = 'Hard-purge deleted rows past their recovery window, and sweep the retention classes this job owns';

    /**
     * What failed this run, one line each. 🛑 RM-683: one organisation that
     * could not be purged threw out of the whole command, so every sweep and
     * the collection after it were skipped every night, and the scheduler
     * logged a failure nobody read. Each row and each phase now fails alone,
     * and the command exits non-zero if anything did.
     *
     * @var list<string>
     */
    private array $failures = [];

    /** A day: longer than any upload takes to commit its row. */
    public const int THEME_ASSET_GRACE_SECONDS = 86400;

    /**
     * Hard-purge rows past the §8.22.6 recovery window, and sweep the §20.3 classes this job owns.
     */
    public function handle(
        Retention $retention,
        ArtifactReaper $reaper,
        GarbageCollector $collector,
    ): int {
        $days = $retention->days(RetentionClass::SoftDeletedRows);
        $cutoff = now()->subDays($days);
        $dryRun = $this->option('dry-run') === true;

        /*
         * Installation-wide by declaration, not by accident. The purge spans
         * every tenant, and §8.2.1's context throws rather than defaulting —
         * so this has to say so, which is exactly the explicitness the context
         * exists to force.
         *
         * 🛑 `acrossAllOrganisations()` and NOT `spanAllOrganisations()` then
         * `forget()`, which is what the first version of this did.
         * `forget()` clears rather than restores, so a caller that already had
         * a context — a test, a queued job, anything that invokes this
         * command in process — came back undeclared and the next model query
         * threw. `PreviewPurge` records the same mistake with the sign
         * reversed; this is the second time it has been made, which is why
         * both are written down.
         */
        [$purged, $swept, $collected, $themeAssets, $orphans] = app(OrganisationContext::class)->acrossAllOrganisations(
            fn (): array => [
                $this->phase('hard purge', fn (): array => $this->hardPurge($cutoff, $days, $dryRun, $reaper)),
                // Resolved inside its phase, so a sweep that cannot even be built fails alone.
                $this->phase('retention sweep', fn (): array => app(RetentionSweep::class)->run($dryRun)),
                $this->phase('artifact collection', fn (): array => $this->collect($collector, $dryRun)),
                // RM-833: after the hard purge, so the files its rows named are collected in the same run.
                $this->phase('theme asset collection', fn (): array => [
                    ThemeAssets::collectUnreferenced(AssetStore::make(), self::THEME_ASSET_GRACE_SECONDS, $dryRun),
                ]),
                // RM-820: trees the collector cannot find, because it starts from rows.
                $this->phase('orphaned build trees', fn (): array => app(OrphanPrefixes::class)->collect($dryRun)),
            ],
        );

        // RM-833: reported with the artifact collection, so `--json` carries it under `garbage_collection`.
        $collected['theme_assets'] = ['deleted' => $themeAssets[0] ?? 0];
        $collected['orphans'] = $orphans;

        $status = $this->render($retention, $purged, $swept, $collected, $cutoff, $days, $dryRun);

        foreach ($this->failures as $failure) {
            $this->error('  '.$failure);
        }

        return $this->failures === [] ? $status : self::FAILURE;
    }

    /**
     * One phase, whose failure is recorded and does not stop the others.
     *
     * @template T of array<array-key, mixed>
     *
     * @param  \Closure(): T  $work
     * @return T|array{}
     */
    private function phase(string $name, \Closure $work): array
    {
        try {
            return $work();
        } catch (\Throwable $failed) {
            $this->failures[] = $name.' failed: '.$failed->getMessage();
            report($failed);

            return [];
        }
    }

    /**
     * §8.8.9's two-phase collection, in the order the phases depend on.
     *
     * 🛑 The order is not arbitrary and is not alphabetical:
     *
     * 1. `discardFailed` first, and alone in needing no coordination. A failed
     *    build's objects are exempt from the floor and the quarantine both, so
     *    nothing else in this run can change the answer.
     * 2. `expire` before `sweep`, so a run reclaims the space it already owes
     *    before it moves more objects in. On an installation that is short of
     *    disk — which is why anybody looks at this command — the other order
     *    needs the peak of both at once.
     * 3. `mark` before `sweep`, so tonight's released candidates are gone
     *    before the sweep walks them. Marking cannot make anything sweepable in
     *    the same run: the dwell is measured from `marked_at`, so a row written
     *    a moment ago is ineligible by construction. Worth saying, because
     *    "mark then sweep" reads like a one-pass collector and is not one.
     *
     * @return array<string, array<string, mixed>>
     */
    private function collect(GarbageCollector $collector, bool $dryRun): array
    {
        return [
            'failed' => $collector->discardFailed($dryRun),
            'expired' => $collector->expire($dryRun),
            'marked' => $collector->mark($dryRun),
            'swept' => $collector->sweep($dryRun),
        ];
    }

    /**
     * Force-delete every declared soft-deletable model past the window.
     *
     * @return array<string, int> table => rows destroyed, in purge order
     */
    private function hardPurge(
        Carbon $cutoff,
        int $days,
        bool $dryRun,
        ArtifactReaper $reaper,
    ): array {
        $counts = [];

        foreach (Purgeable::MODELS as $class => $declared) {
            /*
             * No runtime check that this is a model: `Purgeable::MODELS` is a
             * typed constant, so Larastan already knows the seven keys and
             * fails the build if an eighth is not an Eloquent class. A guard
             * here would be dead code claiming to protect something.
             */
            $model = new $class;

            /** @var Collection<int, Model> $doomed */
            $doomed = $model->newQuery()
                ->onlyTrashed()
                ->where('deleted_at', '<', $cutoff)
                ->get();

            $counts[$model->getTable()] = $doomed->count();

            if ($dryRun || $doomed->isEmpty()) {
                continue;
            }

            /*
             * 🛑 Bytes before rows, for a version and for everything that
             * takes versions with it.
             *
             * A purged version leaves its build rows behind with no version
             * (the foreign key is SET NULL), and `ArtifactReaper` is the only
             * thing that knows where a build's bytes live. A project or an
             * organisation takes its versions by cascade, and so used to skip
             * this altogether (RM-516): the builds survived with no version,
             * the collector kept the newest three of them as retained copies
             * for ever, and the private documentation outlived the 30 days
             * the operator was told was its erasure floor.
             */
            /** @var list<string> $leaving */
            $leaving = $doomed->modelKeys();
            $versions = $this->versionsLeavingWith($class, $leaving);

            /*
             * 🛑 A component's builds too, and an organisation's whatever they
             * belong to (RM-643, §8.8.9). They go by cascade, and the collector
             * works only from build rows, so their files stayed in storage for
             * ever once the rows were gone.
             */
            $column = match ($class) {
                Component::class => 'component_id',
                Organisation::class => 'organisation_id',
                default => $versions === null ? null : 'project_version_id',
            };

            if ($column !== null) {
                // 🛑 Not the ones another project still serves (§8.7.9).
                $live = LiveBuilds::ids(exceptVersions: $versions ?? []);

                $reaper->discardAll(
                    Build::query()
                        ->whereIn($column, $column === 'project_version_id' ? ($versions ?? []) : $leaving)
                        ->cursor()
                        ->reject(static fn (Build $build): bool => isset($live[$build->id])),
                );
            }

            foreach ($doomed as $row) {
                try {
                    // One transaction per row, so one that cannot go keeps the others (RM-683).
                    DB::transaction(function () use ($row, $class, $declared, $days): void {
                        /*
                         * 🛑 The audit event is written BEFORE the row goes.
                         * Afterwards there would be nothing left to describe:
                         * §8.22.1 retains audit events past the data they
                         * describe, and that is only possible if the event exists
                         * while the subject still does.
                         */
                        Audit::record(
                            action: $declared['action'],
                            actorType: ActorType::System,
                            organisationId: $this->organisationIdOf($row),
                            subjectType: $this->subjectTypeOf($class),
                            subjectId: (string) $row->getKey(),
                            payload: ['recovery_window_days' => $days],
                        );

                        /*
                         * 🛑 RM-227 (§10.8): before the row goes, because the
                         * cascade that follows removes the rows naming its
                         * members and calls no code on the way.
                         */
                        // RM-685: a project's rows that name it by scope, which the cascade cannot reach.
                        if ($row->getTable() === 'projects') {
                            ProjectRemains::forget((string) $row->getKey(), (string) $row->getAttribute('organisation_id'));
                        }

                        if ($row->getTable() === 'organisations') {
                            app(RoleAssignments::class)->organisationPurged((string) $row->getKey());
                            // RM-683: its sign-in methods' credentials and identities first.
                            app(Bindings::class)->releaseOrganisation((string) $row->getKey());
                        }

                        $row->forceDelete();
                    });
                } catch (\Throwable $failed) {
                    $this->failures[] = sprintf('%s %s could not be purged: %s', $row->getTable(), bin2hex((string) $row->getKey()), $failed->getMessage());
                    report($failed);
                }
            }
        }

        return $counts;
    }

    /**
     * The versions a purge of these rows takes with it, deleted ones
     * included, or null when the model holds no versions.
     *
     * @param  class-string  $class
     * @param  list<string>  $leaving  raw 16-byte keys
     * @return list<string>|null raw 16 bytes each
     */
    private function versionsLeavingWith(string $class, array $leaving): ?array
    {
        $column = match ($class) {
            ProjectVersion::class => null,
            Project::class => 'project_id',
            Organisation::class => 'organisation_id',
            default => false,
        };

        if ($column === false) {
            return null;
        }

        if ($column === null) {
            return $leaving;
        }

        /** @var list<string> $ids */
        $ids = DB::table('project_versions')->whereIn($column, $leaving)->pluck('id')->all();

        return $ids;
    }

    /**
     * The tenant an audited row belongs to, where it belongs to one.
     *
     * `organisations` is the one model with no `organisation_id`: it IS the
     * organisation, so its own key is the answer.
     */
    private function organisationIdOf(Model $row): ?string
    {
        if ($row->getTable() === 'organisations') {
            return (string) $row->getKey();
        }

        $id = $row->getAttribute('organisation_id');

        return is_string($id) ? $id : null;
    }

    /** The audit subject type: the model's short name, lower-snake. */
    private function subjectTypeOf(string $class): string
    {
        $short = class_basename($class);

        return mb_strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $short));
    }

    /**
     * @param  array<string, int>  $purged
     * @param  array<string, array{class: string, deleted: int, incomplete: bool, detail: string}>  $swept
     * @param  array<string, array<string, mixed>>  $collected
     */
    private function render(
        Retention $retention,
        array $purged,
        array $swept,
        array $collected,
        Carbon $cutoff,
        int $days,
        bool $dryRun,
    ): int {
        /*
         * 🛑 Accounted by CLASS, not by table.
         *
         * §8.22.8's one owner per class is a claim about accountability for
         * the §20.3 table, and the table's rows are classes. Several classes share
         * a table and one class spans several, so a report that counted tables
         * would leave a class unaccounted for without saying which — which is
         * the exact gap the clause is about.
         */
        $owned = [];
        $delegated = [];
        $unswept = [];

        foreach (RetentionClass::cases() as $class) {
            $owner = $retention->owner($class);

            if ($owner === null) {
                $unswept[] = $class->value;

                continue;
            }

            if ($owner === $this->getName()) {
                $owned[] = $class->value;

                continue;
            }

            $delegated[$class->value] = $owner;
        }

        if ($this->option('json') === true) {
            $this->line((string) json_encode([
                'cutoff' => $cutoff->format('Y-m-d H:i:s'),
                'recovery_window_days' => $days,
                'dry_run' => $dryRun,

                /*
                 * These two keys stay beside `purged`. A machine-readable key is a
                 * published interface the moment anything reads it, and
                 * §8.19.7's stability promise covers this output.
                 */
                'projects' => $purged['projects'] ?? 0,
                'organisations' => $purged['organisations'] ?? 0,

                'purged' => $purged,
                'swept' => $swept,
                'garbage_collection' => $collected,
                'owned' => $owned,
                'delegated' => $delegated,
                'unswept' => $unswept,
            ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }

        $verb = $dryRun ? '<fg=yellow>would</>' : '<fg=green>done</> ';

        $this->newLine();
        $this->line(sprintf(
            '  %s  %d row%s past the %d-day recovery window.',
            $verb,
            array_sum($purged),
            array_sum($purged) === 1 ? '' : 's',
            $days,
        ));

        foreach ($purged as $table => $count) {
            if ($count > 0) {
                $this->line(sprintf('        %-32s %d', $table, $count));
            }
        }

        $this->newLine();
        $this->line(sprintf(
            '  <options=bold>tables swept here</> <fg=gray>(%d of %d retention classes)</>',
            count($owned),
            count(RetentionClass::cases()),
        ));

        foreach ($swept as $table => $result) {
            $this->line(sprintf(
                '        %-32s %5d  %s%s',
                $table,
                $result['deleted'],
                $result['detail'],
                $result['incomplete'] ? ' <fg=yellow>(incomplete: batch ceiling reached)</>' : '',
            ));
        }

        $this->renderCollection($collected);

        if ($delegated !== []) {
            $this->newLine();
            $this->line('  <options=bold>owned elsewhere</>');

            foreach ($delegated as $class => $owner) {
                $this->line(sprintf('        %-32s %s', $class, $owner));
            }
        }

        if ($unswept !== []) {
            $this->newLine();
            $this->line('  <fg=yellow>🛑 These have a retention period and nothing sweeps them:</>');

            foreach ($unswept as $class) {
                $this->line('        '.$class);
            }

            $this->line('        See config/retention.php for why, per class.');
        }

        $this->newLine();

        return self::SUCCESS;
    }

    /**
     * §8.8.9's collection, reported as four phases rather than one number.
     *
     * 🛑 Four lines because the four numbers answer four different questions,
     * and collapsing them would hide the one that matters. "Marked 40, swept 0"
     * is a healthy first night. "Marked 0, released 40" every night means
     * something is republishing what the collector keeps proposing. "Swept 0,
     * eligible 40" means the sweep is failing and the report would otherwise
     * look identical to a quiet night.
     *
     * @param  array<string, array<string, mixed>>  $collected
     */
    private function renderCollection(array $collected): void
    {
        $this->newLine();
        $this->line('  <options=bold>artifact collection</> <fg=gray>(two-phase, with quarantine)</>');

        $lines = [
            'failed discarded' => ['discarded', 'bytes', 'exempt from the floor and the quarantine'],
            'quarantine expired' => ['deleted', 'bytes', 'grace elapsed; destroyed'],
            'marked' => ['marked', null, 'phase one: observed unreferenced'],
            'swept' => ['swept', 'bytes', 'phase two: moved to quarantine'],
        ];

        foreach ($lines as $label => [$countKey, $bytesKey, $detail]) {
            $key = match ($label) {
                'failed discarded' => 'failed',
                'quarantine expired' => 'expired',
                'marked' => 'marked',
                default => 'swept',
            };

            $phase = $collected[$key] ?? [];
            $count = is_int($phase[$countKey] ?? null) ? $phase[$countKey] : 0;
            $bytes = $bytesKey !== null && is_int($phase[$bytesKey] ?? null) ? $phase[$bytesKey] : null;
            $released = is_int($phase['released'] ?? null) ? $phase['released'] : null;

            $this->line(sprintf(
                '        %-24s %5d  %s%s%s%s',
                $label,
                $count,
                $detail,
                $bytes !== null ? sprintf(' <fg=gray>(%s)</>', $this->humanBytes($bytes)) : '',
                $released !== null && $released > 0 ? sprintf(' <fg=cyan>%d released</>', $released) : '',
                ($phase['incomplete'] ?? false) === true ? ' <fg=yellow>(incomplete: ceiling reached)</>' : '',
            ));
        }

        $this->line(sprintf(
            '        %-24s %5d  %s',
            'theme asset files',
            is_int($collected['theme_assets']['deleted'] ?? null) ? $collected['theme_assets']['deleted'] : 0,
            'no theme_assets row names them; deleted',
        ));

        $orphans = $collected['orphans'] ?? [];
        $this->line(sprintf(
            '        %-24s %5d  %s',
            'orphaned build trees',
            is_int($orphans['found'] ?? null) ? $orphans['found'] : 0,
            sprintf(
                'no build row names them; %d quarantined, %d deleted after the grace',
                is_int($orphans['quarantined'] ?? null) ? $orphans['quarantined'] : 0,
                is_int($orphans['expired'] ?? null) ? $orphans['expired'] : 0,
            ),
        ));

        if (is_string($orphans['sweep'] ?? null)) {
            $this->line(sprintf(
                '        <fg=gray>orphans quarantined under: quarantine/%s — restore from here within the grace</>',
                $orphans['sweep'],
            ));
        }

        $sweep = $collected['swept']['sweep'] ?? null;

        if (is_string($sweep)) {
            $this->line(sprintf(
                '        <fg=gray>quarantine prefix: quarantine/%s — restore from here within the grace</>',
                $sweep,
            ));
        }
    }

    /** Bytes an operator can read at a glance. */
    private function humanBytes(int $bytes): string
    {
        $units = ['B', 'KiB', 'MiB', 'GiB', 'TiB'];
        $value = (float) $bytes;
        $unit = 0;

        while ($value >= 1024.0 && $unit < count($units) - 1) {
            $value /= 1024.0;
            $unit++;
        }

        return sprintf($unit === 0 ? '%d %s' : '%.1f %s', $value, $units[$unit]);
    }
}
