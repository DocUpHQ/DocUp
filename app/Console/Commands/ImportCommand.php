<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Auth\OrganisationContext;
use App\Console\Concerns\KeepsJsonOutputClean;
use App\Console\Concerns\ReportsImports;
use App\Models\Organisation;
use App\Portability\BundleImporter;
use App\Portability\BundleOptions;
use App\Portability\BundleReader;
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
    use KeepsJsonOutputClean, ReportsImports;

    protected $signature = 'docup:import
        {from : The bundle directory}
        {--organisation= : The DocUp organisation slug to import into}
        {--preserve-ids : 🛑 Write the bundle\'s own UUIDs, refusing the import if any is taken}
        {--skip-digest-check : Read a bundle whose MANIFEST.sha256 no longer matches}
        {--commit : Actually write. Without it nothing is kept}
        {--json : Machine-readable output}';

    protected $description = 'Import a portable bundle, re-keying identifiers that are already taken';

    /** Import a portable bundle with the §8.21.3 collision policy. */
    public function handle(OrganisationContext $context, BundleImporter $importer): int
    {
        $from = (string) $this->argument('from');

        $context->spanAllOrganisations();

        $organisation = $this->importOrganisation();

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

        return $this->renderImport($report, $this->describeProject(...));
    }

    /** 🛑 False means stop; the message has already been printed. */
    private function digestsAgree(string $from): bool
    {
        if ($this->option('skip-digest-check') === true) {
            $this->warnAsidePlain('Skipping the digest check: this bundle\'s contents are not what its MANIFEST.sha256 claims, '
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

    /**
     * One project's line in the report: what it became, and how many versions.
     *
     * @param  array<string, mixed>  $facts
     */
    private function describeProject(array $facts): string
    {
        return (is_string($facts['project'] ?? null) ? $facts['project'] : '?')
            .' ('.(is_int($facts['versions'] ?? null) ? $facts['versions'] : 0).' versions)';
    }
}
