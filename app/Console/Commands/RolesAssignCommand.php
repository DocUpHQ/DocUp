<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Auth\Exceptions\RoleGrantRefused;
use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Auth\RoleGrants;
use App\Auth\SeparationOfDuty;
use App\Console\Concerns\KeepsJsonOutputClean;
use App\Console\Concerns\ResolvesCliSubjects;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use App\Support\Uuid;
use Illuminate\Console\Command;

/**
 * `docup:roles:assign` — grant a role to an existing account (§8.13.1;
 * RM-131 C-11, RM-22 O-01).
 *
 * 🛑 **The grantor is a person, and their authority is checked** by
 * {@see RoleGrants}, as an invitation's is: running on the host is not a
 * role. Granting one of §8.13.2's separated roles to someone who holds the
 * other succeeds and says so, because a single-operator installation must
 * be able to hold both; the doctor keeps saying so until it is resolved.
 */
final class RolesAssignCommand extends Command
{
    use KeepsJsonOutputClean, ResolvesCliSubjects;

    protected $signature = 'docup:roles:assign
        {email : Who receives the role (an existing account)}
        {role : The role, e.g. installation_security_admin, org_admin, project_maintainer}
        {--organisation= : For an organisation role: the organisation, as its UUID or slug}
        {--project= : For a project role: the project, as organisation/project or UUID}
        {--as= : The e-mail of the person granting it (required)}
        {--json : Machine-readable output}';

    protected $description = 'Grant a role to an existing account';

    /** Grant a role to an existing account (§8.13.1). */
    public function handle(RoleGrants $grants, SeparationOfDuty $duty, OrganisationContext $context): int
    {
        $resolved = $this->resolveGrant($context);

        if ($resolved === null) {
            return self::FAILURE;
        }

        [$actor, $subject, $role, $organisation, $project] = $resolved;

        try {
            $assignment = $grants->assign($actor, $subject, $role, $organisation, $project);
        } catch (RoleGrantRefused $refused) {
            $this->components->error($refused->getMessage());

            return self::FAILURE;
        }

        $combined = SeparationOfDuty::separatedFrom($role) !== null && $duty->holdsBoth($subject);

        if ($this->option('json') === true) {
            $this->emitJson([
                'role' => $role->value,
                'scope' => $role->scope()->value,
                'assignment' => Uuid::toText($assignment->id),
                'separation_of_duty' => $combined ? 'combined' : 'separate',
            ]);

            return self::SUCCESS;
        }

        $this->components->info($role->value.' granted');

        if ($combined) {
            $this->warnAside('this person now holds both installation_owner and installation_security_admin, '
                .'which SPEC 8.13.2 separates. docup:doctor will report it until one is held by someone else.');
        }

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
            $this->components->error('name the person granting the role with --as (an existing account)');

            return null;
        }

        if (! $subject instanceof User) {
            $this->components->error('no account for '.$this->argument('email').'; invite them with docup:users:invite instead');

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
