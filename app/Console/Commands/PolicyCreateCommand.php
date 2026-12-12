<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Access\ReaderPolicies;
use App\Auth\OrganisationContext;
use App\Console\Concerns\ResolvesCliSubjects;
use Illuminate\Console\Command;

/**
 * `docup:policy:create` — give a project its reader policy (§8.12.9; Phase
 * 42, RM-22). Fail closed and default deny by construction; a project that
 * already has one keeps it, so the command can be re-run.
 */
final class PolicyCreateCommand extends Command
{
    use ResolvesCliSubjects;

    protected $signature = 'docup:policy:create
        {project : The project, as its UUID, organisation/project or slug}
        {--network-only : Allow a rule to admit on network position alone (§8.12.11)}
        {--as= : The e-mail of the operator to record as the actor}';

    protected $description = 'Give a project a reader policy (§8.12.9)';

    /** Give a project a reader policy (§8.12.9). */
    public function handle(ReaderPolicies $policies, OrganisationContext $context): int
    {
        $project = $this->resolveProject($context, (string) $this->argument('project'));
        $actor = $this->actorId($this->option('as'));

        if ($project === null || $actor === false) {
            return self::FAILURE;
        }

        if ($policies->policyRow($project) !== null) {
            $this->components->info($project->slug.' already has a reader policy');

            return self::SUCCESS;
        }

        $policies->createFor(
            project: $project,
            allowNetworkOnlyAccess: (bool) $this->option('network-only'),
            actorId: $actor,
        );

        $this->components->info($project->slug.' has a reader policy: no rules yet, so every reader is refused');

        return self::SUCCESS;
    }
}
