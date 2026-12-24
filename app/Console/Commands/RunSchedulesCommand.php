<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Auth\OrganisationContext;
use App\Automation\CronSchedule;
use App\Builds\VersionBuildRequests;
use App\Console\Concerns\KeepsJsonOutputClean;
use App\Models\BuildSchedule;
use App\Models\Project;
use App\Models\ProjectVersion;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * `docup:schedules:run` — §8.5.3's "native per-version cron schedule".
 *
 * Runs every minute from the scheduler and fires whatever is due. The cron
 * arithmetic and §8.22.13's DST semantics live in
 * {@see CronSchedule}; this command is the part that reads
 * the database, so that the semantics can be tested without a clock and the
 * clock can be tested without a database.
 *
 * 🛑 **Due is `next_run_at <= now`, not "the expression matches this
 * minute".** A scheduler that was down for ten minutes would otherwise skip
 * every schedule it missed, silently, and the operator's nightly build
 * would simply not have happened — which is the failure a nightly build
 * exists to prevent. Reading a stored instant means a late tick still fires
 * once.
 */
final class RunSchedulesCommand extends Command
{
    use KeepsJsonOutputClean;

    protected $signature = 'docup:schedules:run
        {--dry-run : Report what would fire without firing it}
        {--json : Machine-readable output}';

    protected $description = 'Fire the build schedules that are due';

    /** Fire the §8.5.3 build schedules that are due. */
    public function handle(OrganisationContext $context, VersionBuildRequests $requests): int
    {
        $dryRun = $this->option('dry-run') === true;
        $now = CarbonImmutable::now();

        /*
         * Installation-wide by declaration. Schedules belong to every
         * tenant and §8.2.1's context throws rather than defaulting, so a
         * command that spans tenants says so.
         */
        $context->spanAllOrganisations();

        /** @var list<BuildSchedule> $due */
        $due = array_values(
            BuildSchedule::query()
                ->where('enabled', true)
                ->whereNotNull('next_run_at')
                ->where('next_run_at', '<=', $now)
                ->orderBy('next_run_at')
                ->get()
                ->all(),
        );

        $fired = 0;
        $skipped = 0;

        $failed = 0;

        foreach ($due as $schedule) {
            $version = $this->versionFor($schedule);

            if (! $version instanceof ProjectVersion && $dryRun) {
                // 🛑 A dry run moves nothing on: it advanced this schedule, and the evidence went (RM-802, B26-14).
                $this->line('would skip: '.bin2hex($schedule->id).' (no version to build)');
                $skipped++;

                continue;
            }

            if (! $version instanceof ProjectVersion) {
                /*
                 * A schedule whose version is gone, or whose project has no
                 * default version. Advanced rather than left due, so it
                 * does not re-appear in this query every minute for ever —
                 * and left enabled, because §8.6.14 re-points the default
                 * pointer and the schedule should start working again when
                 * it does.
                 */
                $schedule->advance($now);
                $skipped++;

                continue;
            }

            if ($dryRun) {
                $this->line('would fire: '.bin2hex($schedule->id).' -> '.$version->slug);
                $fired++;

                continue;
            }

            /*
             * 🛑 One schedule's failure is that schedule's: reported, and the
             * rest still fire. An exception stopped the run, and every
             * schedule after it waited for the next minute's, which stopped
             * at the same place (RM-802, B26-11).
             */
            try {
                // The governor stops webhooks only, so the components of one version are all queued or none is.
                if (! $requests->requestBuild($version, 'schedule')->isTerminal()) {
                    $fired++;
                } else {
                    $skipped++;
                }
            } catch (\Throwable $failure) {
                report($failure);
                $this->warnAside('schedule '.bin2hex($schedule->id).' failed: '.$failure->getMessage());
                $failed++;
            }

            $schedule->advance($now);
        }

        if ($this->option('json') === true) {
            $this->line((string) json_encode([
                'due' => count($due),
                'fired' => $fired,
                'skipped' => $skipped,
                'failed' => $failed,
            ], JSON_THROW_ON_ERROR));

            return $failed === 0 ? self::SUCCESS : self::FAILURE;
        }

        $this->info(sprintf('%d due, %d fired, %d skipped, %d failed', count($due), $fired, $skipped, $failed));

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * The version a schedule builds.
     *
     * 🛑 A null `project_version_id` means "the default version", resolved
     * at fire time rather than written down. §8.6.14 re-points the default
     * pointer automatically when its target is deleted or deactivated, and
     * a schedule that had captured the old id would go on building a
     * version nobody reads.
     */
    private function versionFor(BuildSchedule $schedule): ?ProjectVersion
    {
        if ($schedule->project_version_id !== null) {
            $version = $schedule->version;

            // A deleted project's version is gone with it (RM-802, B26-12).
            return $version instanceof ProjectVersion && $version->project !== null ? $version : null;
        }

        $project = $schedule->project;

        if (! $project instanceof Project || $project->default_version_id === null) {
            return null;
        }

        return ProjectVersion::query()->find($project->default_version_id);
    }
}
