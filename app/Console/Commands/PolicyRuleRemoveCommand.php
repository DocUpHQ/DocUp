<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Access\ReaderPolicies;
use App\Auth\OrganisationContext;
use App\Console\Concerns\ResolvesCliSubjects;
use App\Support\Uuid;
use Illuminate\Console\Command;

/**
 * `docup:policy:rule-remove` — remove one rule from a project's reader policy
 * (RM-22). The removal moves the policy generation and the
 * authorisation epoch, so no cached decision outlives the rule.
 */
final class PolicyRuleRemoveCommand extends Command
{
    use ResolvesCliSubjects;

    protected $signature = 'docup:policy:rule-remove
        {project : The project, as its UUID, organisation/project or slug}
        {rule : The rule UUID}
        {--as= : The e-mail of the operator to record as the actor}';

    protected $description = 'Remove a rule from a project\'s reader policy (§8.12.9)';

    /** Remove a rule from a project's reader policy (§8.12.9). */
    public function handle(ReaderPolicies $policies, OrganisationContext $context): int
    {
        $project = $this->resolveProject($context, (string) $this->argument('project'));
        $actor = $this->actorId($this->option('as'));
        $id = Uuid::tryToBytes((string) $this->argument('rule'));

        if ($project === null || $actor === false) {
            return self::FAILURE;
        }

        if ($id === null || ! $policies->removeRule($project, $id, $actor)) {
            $this->components->error('no rule '.$this->argument('rule').' in '.$project->slug.'\'s policy');

            return self::FAILURE;
        }

        $this->components->info('rule removed');

        return self::SUCCESS;
    }
}
