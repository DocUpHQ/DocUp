<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Concerns;

use App\Models\Organisation;
use App\Portability\ImportReport;

/**
 * What `docup:import` and `docup:import:rtd` share (RM-168): the organisation
 * an import writes into, and the report it ends with.
 *
 * Here rather than beside the commands for the reason
 * {@see ResolvesCliSubjects} is: every class under `App\Console\Commands` is
 * a final command, and a trait is neither.
 */
trait ReportsImports
{
    /**
     * The organisation named by `--organisation`, or the only one there is;
     * null, with the reason printed, otherwise.
     */
    protected function importOrganisation(): ?Organisation
    {
        $slug = $this->option('organisation');

        if (is_string($slug) && $slug !== '') {
            $organisation = Organisation::query()->where('slug', $slug)->first();

            if (! $organisation instanceof Organisation) {
                $this->error('No organisation with slug "'.$slug.'".');

                return null;
            }

            return $organisation;
        }

        $all = Organisation::query()->limit(2)->get();

        if ($all->count() === 1) {
            $only = $all->first();

            return $only instanceof Organisation ? $only : null;
        }

        /*
         * 🛑 Never a default when there is more than one. §8.2.1's context
         * throws rather than guessing a tenant, and an importer that picked
         * the first row would write somebody else's project into somebody
         * else's organisation — the one mistake in an import that cannot be
         * undone by deleting a project.
         */
        $this->error($all->isEmpty()
            ? 'No organisations exist yet. Create one first.'
            : 'More than one organisation exists; name one with --organisation.');

        return null;
    }

    /**
     * Print the report, or with `--json` emit it, and answer with the exit
     * code: failure while anything in it needs a person.
     *
     * @param  \Closure(array<string, mixed>): string  $describe  one project's
     *                                                            line, worded by
     *                                                            each importer from
     *                                                            its own facts
     */
    protected function renderImport(ImportReport $report, \Closure $describe): int
    {
        if ($this->option('json') === true) {
            $this->line((string) json_encode($report->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return $report->hasFindings() ? self::FAILURE : self::SUCCESS;
        }

        $this->line($report->dryRun
            ? '<fg=yellow>DRY RUN</> — nothing was written. Re-run with --commit.'
            : '<fg=green>COMMITTED</>');

        $this->line('source: '.$report->source);

        foreach ($report->projects() as $facts) {
            $this->line('  '.$describe($facts));
        }

        foreach ($report->collections() as $member) {
            $this->line('  /projects/'.$member['alias'].'/ → '.$member['project']);
        }

        foreach ($report->invitations() as $invited) {
            $this->line('  invited '.$invited['username'].' <'.$invited['email'].'> to '.$invited['project']
                .($invited['url'] === null ? ' (dry run: no link)' : '; send them this link (shown once): '.$invited['url']));
        }

        foreach ($report->findings() as $finding) {
            $this->line('  <fg=yellow>needs you</> '.$finding['subject'].': '.$finding['detail']);
        }

        return $report->hasFindings() ? self::FAILURE : self::SUCCESS;
    }
}
