<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Auth\Exceptions\InheritanceChangeRefused;
use App\Auth\OrganisationContext;
use App\Auth\RoleInheritance;
use App\Console\Concerns\ResolvesCliSubjects;
use App\Models\Project;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * `docup:projects:inheritance` — §8.2.9's opt-out from organisation role
 * inheritance, and its second approval (RM-77 A-13).
 *
 * `off` removes every organisation-scope role from the project, the
 * organisation's administrators included; `on` restores them. When the
 * organisation requires a second approver the change becomes a request, and
 * `--approve=<request>` is how a different person applies it.
 */
final class ProjectsInheritanceCommand extends Command
{
    use ResolvesCliSubjects;

    protected $signature = 'docup:projects:inheritance
        {project : The project, as organisation/project or UUID}
        {state? : on or off}
        {--approve= : Approve a pending request, by the id the request printed}
        {--as= : The e-mail of the person making or approving the change (required)}';

    protected $description = 'Opt a project out of organisation role inheritance, or back in (§8.2.9)';

    /** Opt a project out of organisation role inheritance, or back in (§8.2.9). */
    public function handle(RoleInheritance $inheritance, OrganisationContext $context): int
    {
        $email = $this->option('as');
        $actor = is_string($email) && $email !== '' ? $this->resolveUser($email) : null;

        if (! $actor instanceof User) {
            $this->components->error('name the person making the change with --as (an existing account)');

            return self::FAILURE;
        }

        $project = $this->resolveProject($context, (string) $this->argument('project'));

        if (! $project instanceof Project) {
            return self::FAILURE;
        }

        $context->for($project->organisation_id);

        try {
            $approve = $this->option('approve');

            if (is_string($approve) && $approve !== '') {
                $project = $inheritance->approve($actor, strtolower($approve));
                $this->components->info('approved: role inheritance is now '.($project->inherit_organisation_roles ? 'on' : 'off'));

                return self::SUCCESS;
            }

            $state = $this->argument('state');

            if (! in_array($state, ['on', 'off'], true)) {
                $this->components->error('say on or off, or approve a request with --approve');

                return self::FAILURE;
            }

            $outcome = $inheritance->change($actor, $project, $state === 'on');
        } catch (InheritanceChangeRefused $refused) {
            $this->components->error($refused->getMessage());

            return self::FAILURE;
        }

        match ($outcome['state']) {
            'unchanged' => $this->components->info('role inheritance is already '.$state),
            'applied' => $this->components->info('role inheritance is now '.$state),
            'requested' => $this->components->warn('this organisation requires a second approver. Request '
                .$outcome['request'].' waits '.RoleInheritance::REQUEST_DAYS.' days for someone else to run: '
                .'docup:projects:inheritance '.$this->argument('project').' --approve='.$outcome['request'].' --as=<their e-mail>'),
        };

        return self::SUCCESS;
    }
}
