<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Auth\Exceptions\RoleGrantRefused;
use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Auth\RoleGrants;
use App\Console\Concerns\ResolvesCliSubjects;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * `docup:roles:revoke` — take a directly held role away (§8.13.1; Phase 42,
 * RM-131 C-11).
 *
 * 🛑 **The same authority as a grant**, checked by {@see RoleGrants}: who
 * may give a role may take it away, and nobody else. The installation's
 * last owner cannot be revoked, because nobody else could then create an
 * organisation (§12). This is how §8.13.2's combination is resolved: grant
 * `installation_security_admin` to a second person, then revoke it here.
 */
final class RolesRevokeCommand extends Command
{
    use ResolvesCliSubjects;

    protected $signature = 'docup:roles:revoke
        {email : Who loses the role}
        {role : The role, e.g. installation_security_admin, org_admin, project_maintainer}
        {--organisation= : For an organisation role: the organisation, as its UUID or slug}
        {--project= : For a project role: the project, as organisation/project or UUID}
        {--as= : The e-mail of the person revoking it (required)}';

    protected $description = 'Revoke a directly held role (§8.13.1)';

    /** Revoke a directly held role (§8.13.1). */
    public function handle(RoleGrants $grants, OrganisationContext $context): int
    {
        $resolved = $this->resolveGrant($context);

        if ($resolved === null) {
            return self::FAILURE;
        }

        [$actor, $subject, $role, $organisation, $project] = $resolved;

        try {
            $grants->revoke($actor, $subject, $role, $organisation, $project);
        } catch (RoleGrantRefused $refused) {
            $this->components->error($refused->getMessage());

            return self::FAILURE;
        }

        $this->components->info($role->value.' revoked');

        return self::SUCCESS;
    }

    /**
     * @return array{0: User, 1: User, 2: Role, 3: Organisation|null, 4: Project|null}|null
     */
    private function resolveGrant(OrganisationContext $context): ?array
    {
        $role = Role::tryFrom((string) $this->argument('role'));
        $actorEmail = $this->option('as');
        $actor = is_string($actorEmail) && $actorEmail !== '' ? $this->resolveUser($actorEmail) : null;
        $subject = $this->resolveUser((string) $this->argument('email'));

        if ($role === null) {
            $this->components->error('no role "'.$this->argument('role').'"');

            return null;
        }

        if (! $actor instanceof User) {
            $this->components->error('name the person revoking the role with --as (an existing account)');

            return null;
        }

        if (! $subject instanceof User) {
            $this->components->error('no account for '.$this->argument('email'));

            return null;
        }

        $organisation = null;
        $project = null;

        $organisationOption = $this->option('organisation');
        if (is_string($organisationOption) && $organisationOption !== '') {
            $organisation = $this->resolveOrganisation($context, $organisationOption);
            if (! $organisation instanceof Organisation) {
                return null;
            }
        }

        $projectOption = $this->option('project');
        if (is_string($projectOption) && $projectOption !== '') {
            $project = $this->resolveProject($context, $projectOption);
            if (! $project instanceof Project) {
                return null;
            }
        }

        return [$actor, $subject, $role, $organisation, $project];
    }
}
