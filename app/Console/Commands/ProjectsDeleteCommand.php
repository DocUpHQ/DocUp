<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Auth\Capability;
use App\Auth\Deletions;
use App\Auth\OrganisationContext;
use App\Console\Concerns\ResolvesCliSubjects;
use App\Models\Project;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * `docup:projects:delete` — delete a project, with §8.2.8's consequences
 * (RM-77 A-13).
 *
 * {@see Deletions} had no caller: the only way to delete a project was the
 * database. This runs it for a named person holding `project.delete`, and
 * states what deletion does before it does it, because two of the
 * consequences cannot be undone by a restore — the slug is reserved for ever
 * and the hostnames go to §8.10.9's tombstone, reclaimable by this
 * organisation only.
 */
final class ProjectsDeleteCommand extends Command
{
    use ResolvesCliSubjects;

    protected $signature = 'docup:projects:delete
        {project : The project, as organisation/project or UUID}
        {--as= : The e-mail of the person deleting it (required)}
        {--force : Do not ask for confirmation}';

    protected $description = 'Delete a project: slug reserved, hostnames quarantined, certificates revoked, search purged (§8.2.8)';

    /**
     * Delete a project: slug reserved, hostnames quarantined, certificates revoked, search purged
     * (§8.2.8).
     */
    public function handle(Deletions $deletions, OrganisationContext $context): int
    {
        $email = $this->option('as');
        $actor = is_string($email) && $email !== '' ? $this->resolveUser($email) : null;

        if (! $actor instanceof User) {
            $this->components->error('name the person deleting the project with --as (an existing account)');

            return self::FAILURE;
        }

        $project = $this->resolveProject($context, (string) $this->argument('project'));

        if (! $project instanceof Project) {
            return self::FAILURE;
        }

        if ($actor->can(Capability::ProjectDelete->value, $project) !== true) {
            $this->components->error('you may not delete this project (project.delete)');

            return self::FAILURE;
        }

        $this->line('Deleting '.$project->slug.' will:');
        $this->line('  - reserve the slug for ever (SPEC 8.2.8)');
        $this->line('  - release every hostname no other project mounts into a 90-day tombstone, and revoke its certificates');
        $this->line('  - remove its pages from search');
        $this->line('  - keep it restorable for '.Deletions::RECOVERY_WINDOW_DAYS.' days, then purge it');

        if ($this->option('force') !== true && ! $this->confirm('Delete '.$project->slug.'?')) {
            $this->components->warn('nothing deleted');

            return self::FAILURE;
        }

        $context->for($project->organisation_id);
        $deletions->deleteProject($project, $actor);

        $this->components->info($project->slug.' deleted');

        return self::SUCCESS;
    }
}
