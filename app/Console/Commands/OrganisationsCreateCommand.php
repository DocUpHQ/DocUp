<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Auth\Capability;
use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Auth\RoleGrants;
use App\Console\Concerns\ResolvesCliSubjects;
use App\Models\User;
use App\Organisations\OrganisationRefused;
use App\Organisations\Organisations;
use App\Support\Uuid;
use Illuminate\Console\Command;

/**
 * `docup:organisations:create` — the first organisation, from a terminal or a
 * provisioning script (RM-22 O-01).
 *
 * The dashboard's endpoint is session-only, because §8.13.6 forbids a token
 * holding `installation.organisation.create`; that left a script with no
 * terminal no way to create a tenant, which `OrganisationController`'s note
 * owed to a later phase. The person is named with `--as` and must hold the
 * capability, exactly as they would in the dashboard.
 *
 * 🛑 **The organisation gets an administrator.** {@see Organisations::create()}
 * grants nobody anything, so an organisation created by the installation's
 * owner had no member: the owner holds installation roles, which do not reach
 * inside a tenant (§12.1, no `Gate::before`). `--admin` names who becomes its
 * `org_admin`, defaulting to the creator, through {@see RoleGrants} so the
 * grant is authorised and audited like any other.
 */
final class OrganisationsCreateCommand extends Command
{
    use ResolvesCliSubjects;

    protected $signature = 'docup:organisations:create
        {slug : The organisation\'s slug}
        {name : Its display name}
        {--timezone=UTC : Its default time zone}
        {--admin= : Who becomes its org_admin (an existing account); the creator when omitted}
        {--as= : The e-mail of the person creating it (required; needs installation.organisation.create)}
        {--json : Machine-readable output}';

    protected $description = 'Create an organisation and its first administrator (§8.2.1)';

    /** Create an organisation and its first administrator (§8.2.1). */
    public function handle(Organisations $organisations, RoleGrants $grants, OrganisationContext $context): int
    {
        $email = $this->option('as');
        $actor = is_string($email) && $email !== '' ? $this->resolveUser($email) : null;

        if (! $actor instanceof User) {
            $this->components->error('name the person creating the organisation with --as (an existing account)');

            return self::FAILURE;
        }

        if ($actor->can(Capability::InstallationOrganisationCreate->value) !== true) {
            $this->components->error('you may not create organisations (installation.organisation.create)');

            return self::FAILURE;
        }

        $adminEmail = $this->option('admin');
        $admin = is_string($adminEmail) && $adminEmail !== '' ? $this->resolveUser($adminEmail) : $actor;

        if (! $admin instanceof User) {
            $this->components->error('no account for '.$adminEmail.'; invite them with docup:users:invite after creating the organisation');

            return self::FAILURE;
        }

        $timezone = $this->option('timezone');

        try {
            $organisation = $organisations->create(
                slug: (string) $this->argument('slug'),
                name: (string) $this->argument('name'),
                defaultTimezone: is_string($timezone) && $timezone !== '' ? $timezone : 'UTC',
                actorId: $actor->id,
            );
        } catch (OrganisationRefused $refused) {
            $this->components->error($refused->getMessage());

            return self::FAILURE;
        }

        $context->for($organisation->id);
        $grants->grantFirstAdministrator($actor, $admin, $organisation);

        if ($this->option('json') === true) {
            $this->emitJson([
                'organisation' => Uuid::toText($organisation->id),
                'slug' => $organisation->slug,
                'admin' => $admin->email,
                'role' => Role::OrgAdmin->value,
            ]);

            return self::SUCCESS;
        }

        $this->components->info($organisation->slug.' created; '.$admin->email.' is its org_admin');

        return self::SUCCESS;
    }
}
