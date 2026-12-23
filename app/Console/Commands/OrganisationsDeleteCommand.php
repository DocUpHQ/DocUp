<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Auth\Capability;
use App\Auth\Deletions;
use App\Auth\OrganisationContext;
use App\Console\Concerns\ResolvesCliSubjects;
use App\Models\Organisation;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * `docup:organisations:delete` — delete an organisation, with §8.2.8's
 * consequences for every project in it (RM-787, B04-13).
 *
 * {@see Deletions::deleteOrganisation()} had no caller, though the
 * `organisation.delete` capability and the manual said an organisation could
 * be deleted. An operator removing a tenant was left with SQL, which skips the
 * hostname tombstones, the certificate revocation and the audit event this
 * method exists for. This runs it for a named person holding
 * `organisation.delete`, and says first what deletion does.
 */
final class OrganisationsDeleteCommand extends Command
{
    use ResolvesCliSubjects;

    protected $signature = 'docup:organisations:delete
        {organisation : The organisation, as slug or UUID}
        {--as= : The e-mail of the person deleting it (required)}
        {--force : Do not ask for confirmation}';

    protected $description = 'Delete an organisation: hostnames quarantined, certificates revoked, search purged';

    /** Delete an organisation, with every project's hostnames withdrawn first (§8.2.8). */
    public function handle(Deletions $deletions, OrganisationContext $context): int
    {
        $email = $this->option('as');
        $actor = is_string($email) && $email !== '' ? $this->resolveUser($email) : null;

        if (! $actor instanceof User) {
            $this->components->error('name the person deleting the organisation with --as (an existing account)');

            return self::FAILURE;
        }

        $organisation = $this->resolveOrganisation($context, (string) $this->argument('organisation'));

        if (! $organisation instanceof Organisation) {
            return self::FAILURE;
        }

        if ($actor->can(Capability::OrganisationDelete->value, $organisation->id) !== true) {
            $this->components->error('you may not delete this organisation (organisation.delete)');

            return self::FAILURE;
        }

        $this->line('Deleting '.$organisation->slug.' will:');
        $this->line('  - release every hostname its projects mount into a 90-day tombstone, and revoke its certificates');
        $this->line('  - remove its projects\' pages from search');
        $this->line('  - keep it restorable for '.Deletions::RECOVERY_WINDOW_DAYS.' days, then purge it');

        if ($this->option('force') !== true && ! $this->confirm('Delete '.$organisation->slug.'?')) {
            $this->components->warn('nothing deleted');

            return self::FAILURE;
        }

        $deletions->deleteOrganisation($organisation, $actor);

        $this->components->info($organisation->slug.' deleted');

        return self::SUCCESS;
    }
}
