<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Auth\Exceptions\InvitationRejected;
use App\Auth\Invitations;
use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Auth\Scope;
use App\Console\Concerns\ResolvesCliSubjects;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * `docup:users:invite` — invite a person into an organisation or project with
 * a role, and print the link they accept it at (§8.2.4; Phase 42, O-01,
 * RM-22).
 *
 * Until Phase 42 an invitation could be issued but never accepted — the
 * acceptance had no route — so an installation could never gain a second
 * administrator by supported means.
 *
 * 🛑 **The inviter is a person, and their authority is checked.** `--as`
 * names who is inviting, and {@see Invitations::issue()} refuses a role at
 * the wrong scope or one the inviter may not grant (RM-189, S1-15), exactly
 * as it would through the dashboard. The command adds no authority of its
 * own: running on the host is not a role.
 *
 * 🛑 **The link is printed once.** Only the code's hash is stored; the link
 * is bound to the invited address, so forwarding it to anyone else gets them
 * nothing (§8.2.4).
 */
final class UsersInviteCommand extends Command
{
    use ResolvesCliSubjects;

    protected $signature = 'docup:users:invite
        {email : Who is invited}
        {organisation : The organisation, as its UUID or slug}
        {role : The role, e.g. org_admin, org_member, project_admin, project_reader}
        {--project= : For a project role: the project, as organisation/project or UUID}
        {--as= : The e-mail of the person inviting (required)}
        {--json : Machine-readable output}';

    protected $description = 'Invite a person with a role and print the link to accept it (§8.2.4)';

    /** Invite a person with a role and print the link to accept it (§8.2.4). */
    public function handle(Invitations $invitations, OrganisationContext $context): int
    {
        $inviterEmail = $this->option('as');
        $inviter = is_string($inviterEmail) && $inviterEmail !== '' ? $this->resolveUser($inviterEmail) : null;
        $role = Role::tryFrom((string) $this->argument('role'));

        if (! $inviter instanceof User || $role === null) {
            $this->components->error($role === null ? 'no role "'.$this->argument('role').'"' : 'name the person inviting with --as');

            return self::INVALID;
        }

        $organisation = $this->resolveOrganisation($context, (string) $this->argument('organisation'));

        if ($organisation === null) {
            return self::FAILURE;
        }

        $scopeId = null;
        $projectReference = $this->option('project');

        if ($role->scope() === Scope::Project) {
            $project = is_string($projectReference) && $projectReference !== ''
                ? $this->resolveProject($context, $projectReference)
                : null;

            if ($project === null || $project->organisation_id !== $organisation->id) {
                $this->components->error('a project role needs --project, naming a project in '.$organisation->slug);

                return self::INVALID;
            }

            $scopeId = $project->id;
        }

        try {
            [$invitation, $code] = $invitations->issue(
                organisation: $organisation,
                email: (string) $this->argument('email'),
                role: $role,
                invitedBy: $inviter,
                scope: $role->scope(),
                scopeId: $scopeId,
            );
        } catch (InvitationRejected $rejected) {
            $this->components->error($rejected->getMessage());

            return self::FAILURE;
        }

        $url = route('invitations.show', ['code' => $code]);

        if ($this->option('json')) {
            $this->emitJson(['url' => $url, 'expires_at' => $invitation->expires_at?->toJSON()]);

            return self::SUCCESS;
        }

        $this->components->info($invitation->email.' is invited as '.$role->value);
        $this->line('  send them this link (shown once): '.$url);

        return self::SUCCESS;
    }
}
