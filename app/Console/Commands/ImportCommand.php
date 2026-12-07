<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Auth\OrganisationContext;
use App\Models\Organisation;
use App\Portability\BundleImporter;
use App\Portability\BundleOptions;
use App\Portability\BundleReader;
use App\Portability\ImportReport;
use App\Portability\PortabilityRefused;
use Illuminate\Console\Command;

/**
 * `docup:import` — §8.21.3's other half, reading what `docup:export` wrote.
 *
 * 🛑 **`--commit` writes; the bare command does not**, for the reason on
 * {@see BundleOptions}. And 🛑 **the digests are checked before anything is
 * read**: a truncated transfer is the failure a bundle is most likely to
 * arrive with, and it is invisible at import time — the JSON parses, the
 * project is created, and an operator finds out when somebody reads a page
 * that is half a file. `--skip-digest-check` exists for a bundle an operator
 * has deliberately edited, and says so in the report.
 */
final class ImportCommand extends Command
{
    protected $signature = 'docup:import
        {from : The bundle directory}
        {--organisation= : The DocUp organisation slug to import into}
        {--preserve-ids : 🛑 Write the bundle\'s own UUIDs, refusing the import if any is taken}
        {--skip-digest-check : Read a bundle whose MANIFEST.sha256 no longer matches}
        {--commit : Actually write. Without it nothing is kept}
        {--json : Machine-readable output}';

    protected $description = 'Import a portable bundle with the SPEC 8.21.3 collision policy';

    public function handle(OrganisationContext $context, BundleImporter $importer): int
    {
        $from = (string) $this->argument('from');

        $context->spanAllOrganisations();

        $organisation = $this->organisation();

        if (! $organisation instanceof Organisation) {
            return self::FAILURE;
        }

        try {
            if (! $this->digestsAgree($from)) {
                return self::FAILURE;
            }

            $context->for($organisation->id);

            $report = $importer->import($organisation, $from, new BundleOptions(
                dryRun: $this->option('commit') !== true,
                preserveIds: $this->option('preserve-ids') === true,
            ));
        } catch (PortabilityRefused $refused) {
            $this->error($refused->identifier().': '.$refused->getMessage());

            return self::FAILURE;
        }

        return $this->render($report);
    }

    /** 🛑 False means stop; the message has already been printed. */
    private function digestsAgree(string $from): bool
    {
        if ($this->option('skip-digest-check') === true) {
            $this->warn('Skipping the digest check: this bundle\'s contents are not what its MANIFEST.sha256 claims, '
                .'or have not been checked.');

            return true;
        }

        $mismatched = (new BundleReader($from))->mismatchedDigests();

        if ($mismatched === []) {
            return true;
        }

        $this->error('These files do not match MANIFEST.sha256, so the bundle is damaged or edited:');

        foreach ($mismatched as $path) {
            $this->line('  '.$path);
        }

        $this->line('Re-transfer it, or pass --skip-digest-check if you edited it deliberately.');

        return false;
    }

    private function render(ImportReport $report): int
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
            $this->line('  '.(is_string($facts['project'] ?? null) ? $facts['project'] : '?')
                .' ('.(is_int($facts['versions'] ?? null) ? $facts['versions'] : 0).' versions)');
        }

        foreach ($report->collections() as $member) {
            $this->line('  /projects/'.$member['alias'].'/ → '.$member['project']);
        }

        foreach ($report->findings() as $finding) {
            $this->line('  <fg=yellow>needs you</> '.$finding['subject'].': '.$finding['detail']);
        }

        return $report->hasFindings() ? self::FAILURE : self::SUCCESS;
    }

    /** The organisation named by `--organisation`, or the only one there is. */
    private function organisation(): ?Organisation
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

        // 🛑 Never a default when there is more than one, for the reason on
        // ImportRtdCommand: writing a bundle into the wrong tenant is the one
        // mistake here that deleting a project does not undo.
        $this->error($all->isEmpty()
            ? 'No organisations exist yet. Create one first.'
            : 'More than one organisation exists; name one with --organisation.');

        return null;
    }
}
