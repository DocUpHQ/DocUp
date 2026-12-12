<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Auth\Exceptions\InheritanceChangeRefused;
use App\Auth\OrganisationContext;
use App\Auth\RoleInheritance;
use App\Console\Concerns\ResolvesCliSubjects;
use App\Models\Organisation;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * `docup:organisations:inheritance-approval` — whether a project's §8.2.9
 * inheritance change needs a second approver in this organisation (Phase 42,
 * RM-77 A-13). Off by default, because §8.2.9 makes dual approval optional
 * and a one-administrator organisation could otherwise never change the flag.
 */
final class OrganisationsInheritanceApprovalCommand extends Command
{
    use ResolvesCliSubjects;

    protected $signature = 'docup:organisations:inheritance-approval
        {organisation : The organisation, as its UUID or slug}
        {state : on or off}
        {--as= : The e-mail of the person changing it (required)}';

    protected $description = 'Require a second approver for role-inheritance changes (§8.2.9)';

    /** Require a second approver for role-inheritance changes (§8.2.9). */
    public function handle(RoleInheritance $inheritance, OrganisationContext $context): int
    {
        $email = $this->option('as');
        $actor = is_string($email) && $email !== '' ? $this->resolveUser($email) : null;
        $state = $this->argument('state');

        if (! $actor instanceof User || ! in_array($state, ['on', 'off'], true)) {
            $this->components->error('say on or off, and name the person changing it with --as');

            return self::FAILURE;
        }

        $organisation = $this->resolveOrganisation($context, (string) $this->argument('organisation'));

        if (! $organisation instanceof Organisation) {
            return self::FAILURE;
        }

        try {
            $inheritance->requireApproval($actor, $organisation, $state === 'on');
        } catch (InheritanceChangeRefused $refused) {
            $this->components->error($refused->getMessage());

            return self::FAILURE;
        }

        $this->components->info('a second approver is '.($state === 'on' ? 'now required' : 'no longer required'));

        return self::SUCCESS;
    }
}
