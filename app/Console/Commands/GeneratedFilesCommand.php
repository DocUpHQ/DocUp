<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Auth\OrganisationContext;
use App\Models\Project;
use App\Seo\GeneratedArtifacts;
use App\Seo\RegenerateAfterAuthorisation;
use App\Support\Uuid;
use Illuminate\Console\Command;

/**
 * Rebuild §8.11.6's four generated files for every domain mount (Phase 40,
 * RM-243).
 *
 * A publish rebuilds them, and so does every change to who may read a project
 * ({@see RegenerateAfterAuthorisation}). This command is for the one
 * case neither covers: an installation upgraded across the migration that
 * added `domain_mounts.generated_authz_epoch`. Every mount generated before it
 * carries stamp 0, and the serving path refuses a copy stamped with an epoch
 * the project has since left — so a project whose access has ever changed
 * serves no `sitemap.xml` until something rebuilds it.
 *
 * 🛑 That refusal is deliberate and this command does not weaken it. The
 * alternative was to stamp every existing copy as current during the
 * migration, which would have trusted exactly the copies RM-243 exists to
 * distrust: a project made private before the upgrade would have kept
 * advertising its pages. Rebuilding is the only way to make a copy current.
 */
final class GeneratedFilesCommand extends Command
{
    protected $signature = 'docup:generated-files
        {--project= : Limit to one project, by slug or UUID}';

    protected $description = 'Rebuild robots.txt, sitemap.xml, llms.txt and llms-full.txt for every domain mount (§8.11.6)';

    /**
     * Rebuild each matching project's files and report the mounts written.
     *
     * @return int `self::SUCCESS`, or `self::FAILURE` when `--project` names nothing
     */
    public function handle(GeneratedArtifacts $artifacts, OrganisationContext $context): int
    {
        $projects = $this->projects($context);
        $named = $this->option('project');

        if ($projects === []) {
            if (is_string($named) && $named !== '') {
                $this->components->error('No project matches '.$named.'.');

                return self::FAILURE;
            }

            $this->components->warn('No projects.');

            return self::SUCCESS;
        }

        $mounts = 0;

        foreach ($projects as $project) {
            /*
             * Across tenants, as the pointer flip does: a command has no
             * organisation of its own, and the rebuild reads the project's
             * versions and mounts under the organisation global scope.
             */
            $written = $context->acrossAllOrganisations(
                static fn (): array => $artifacts->regenerate($project),
            );

            $mounts += count($written);
            $this->line(sprintf('  %-40s %d mount(s)', (string) $project->slug, count($written)));
        }

        $this->newLine();
        $this->line(sprintf('  %d project(s), %d mount(s) rebuilt', count($projects), $mounts));

        return self::SUCCESS;
    }

    /**
     * Every project, or the one `--project` names.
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
}
