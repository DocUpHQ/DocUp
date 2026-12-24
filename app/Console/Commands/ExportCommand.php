<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Auth\OrganisationContext;
use App\Console\Concerns\ResolvesCliSubjects;
use App\Models\Project;
use App\Operations\OperatorAudit;
use App\Portability\BundleExporter;
use App\Portability\PortabilityRefused;
use App\Portability\StaticExporter;
use Illuminate\Console\Command;

/**
 * `docup:export` — §8.21.3's portable bundle and §8.21.4's exit path.
 *
 * > §8.21.4: "An **exit path** MUST exist: export every project's HTML tree as
 * > a plain static bundle. This is a procurement question and a credibility
 * > claim for an Apache-2.0 product."
 *
 * ## 🛑 Two modes, one command, because they answer one question
 *
 * `--project=<slug>` writes a bundle `docup:import` reads back; `--static`
 * writes a tree that needs no DocUp at all. They share the artifact walk
 * ({@see BundleExporter::filesOf()}) and the containment-checked writer, which
 * is why they are one command rather than two that drift.
 *
 * `--static` with no `--project` exports **every** project, which is what
 * §8.21.4 asks for in those words — "every project's HTML tree". An operator
 * leaving does not want to type a loop.
 *
 * 🛑 A non-public version is skipped unless `--include-private` is given, and
 * the manifest names the ones it skipped. A static tree enforces no access
 * control, so exporting a `restricted` version by default would turn §12.3
 * into a folder anybody with the archive can read.
 */
final class ExportCommand extends Command
{
    use ResolvesCliSubjects;

    protected $signature = 'docup:export
        {--project=* : organisation/project, a project UUID, or a slug only one organisation uses. Repeatable with --static, where omitting it means every project}
        {--to= : The destination directory, which must exist and be empty or hold a previous bundle}
        {--static : Write a browsable HTML tree that works with no DocUp present}
        {--no-artifacts : Bundle the metadata only, for a staging rehearsal}
        {--include-private : 🛑 Include non-public versions in a static tree, which enforces nothing}
        {--json : Machine-readable output}';

    protected $description = 'Export a portable bundle or a static HTML tree';

    /** Export a portable bundle or a static HTML tree (§8.21.3, §8.21.4). */
    public function handle(
        OrganisationContext $context,
        BundleExporter $bundles,
        StaticExporter $static,
    ): int {
        $to = $this->option('to');

        if (! is_string($to) || $to === '') {
            $this->error('--to=<directory> is required.');

            return self::FAILURE;
        }

        $context->spanAllOrganisations();

        $projects = $this->projects($context);

        if ($projects === null) {
            return self::FAILURE;
        }

        if ($projects === []) {
            $this->error('No matching projects.');

            return self::FAILURE;
        }

        // 🛑 A bundle is one project, refused rather than trimmed (RM-636).
        if ($this->option('static') !== true && count($projects) !== 1) {
            $this->error('A bundle holds one project; name one --project, or use --static for several.');

            return self::FAILURE;
        }

        // §8.22.4: recorded before anything is written.
        OperatorAudit::record('installation.exported', 'projects', [
            'format' => $this->option('static') === true ? 'static' : 'bundle',
            'projects' => count($projects),
            'include_private' => $this->option('include-private') === true,
        ]);

        try {
            $result = $this->option('static') === true
                ? $static->export($projects, $to, $this->option('include-private') === true)
                : $this->exportBundles($bundles, $projects, $to);
        } catch (PortabilityRefused $refused) {
            $this->error($refused->identifier().': '.$refused->getMessage());

            return self::FAILURE;
        }

        // 🛑 Files the store did not have fail the export, named in the descriptor (RM-804, B33-22).
        $missing = $result['missing_files'] ?? [];
        $outcome = is_array($missing) && $missing !== [] ? self::FAILURE : self::SUCCESS;

        if ($this->option('json') === true) {
            $this->line((string) json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return $outcome;
        }

        $this->line('wrote '.$to);
        $this->line((string) json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        if ($outcome === self::FAILURE) {
            $this->error(count($missing).' file(s) the builds list are missing from the store, named under missing_files.');
        }

        return $outcome;
    }

    /**
     * 🛑 One project per bundle, and more than one is refused.
     *
     * A bundle's descriptor names a project, and `docup:import` reads
     * `projects.json` as that project plus the members it needs. A
     * multi-project bundle would need a second format with a second set of
     * collision rules, which is a thing to design rather than to fall into by
     * accepting a repeated flag.
     *
     * @param  list<Project>  $projects
     * @return array<string, mixed>
     *
     * @throws PortabilityRefused
     */
    private function exportBundles(BundleExporter $bundles, array $projects, string $to): array
    {
        return $bundles->export($projects[0], $to, $this->option('no-artifacts') !== true);
    }

    /**
     * The projects named, each resolved to exactly one; every project for a
     * static export that names none; null when a name is refused, the reason
     * already printed.
     *
     * 🛑 By `organisation/project`, UUID, or a slug only one organisation uses
     * (RM-636, §8.21.3). Slugs are unique per organisation only, and a bare
     * slug matched every organisation's project of that name: the database
     * chose which one a customer was handed, private versions and all.
     *
     * @return list<Project>|null
     */
    private function projects(OrganisationContext $context): ?array
    {
        /*
         * A repeated option is always an array, so no `is_array` guard here:
         * Larastan calls that check already-narrowed, and it is right.
         */
        $references = array_values(array_filter(
            array_map(
                static fn (?string $value): string => $value === null ? '' : trim($value),
                $this->option('project'),
            ),
            static fn (string $value): bool => $value !== '',
        ));

        if ($references === []) {
            if ($this->option('static') !== true) {
                /*
                 * 🛑 A bundle needs a named project; only the static tree has a
                 * meaningful "all". Defaulting a bundle to the first project
                 * would write somebody else's data to the operator's directory.
                 */
                $this->error('--project=<organisation/project> is required unless --static is given.');

                return null;
            }

            /** @var list<Project> */
            return array_values(Project::query()->orderBy('slug')->get()->all());
        }

        $projects = [];

        foreach ($references as $reference) {
            $project = $this->resolveProject($context, $reference);

            // resolveProject() declares the project's organisation; an export spans them all.
            $context->spanAllOrganisations();

            if (! $project instanceof Project) {
                return null;
            }

            $projects[$project->getKey()] = $project;
        }

        return array_values($projects);
    }
}
