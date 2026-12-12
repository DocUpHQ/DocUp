<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Auth\Exceptions;

use App\Auth\Role;

/**
 * A role grant or revocation refused, with the sentence an operator reads
 * (Phase 42, RM-131).
 */
final class RoleGrantRefused extends \RuntimeException
{
    public static function mayNotGrant(Role $role): self
    {
        return new self("You may not grant or revoke the [{$role->value}] role here.");
    }

    public static function needsScope(Role $role): self
    {
        return new self("The [{$role->value}] role is held at [{$role->scope()->value}] scope; name the "
            .($role->scope()->value === 'project' ? 'project with --project' : 'organisation with --organisation').'.');
    }

    /**
     * 🛑 §12's bootstrap: `installation.organisation.create` belongs to the
     * owner alone, so revoking the last one leaves an installation nobody can
     * extend. The doctor fails on that state; this refuses to create it.
     */
    public static function lastOwner(): self
    {
        return new self('That is the installation\'s last owner; grant the role to someone else first.');
    }

    public static function notHeld(Role $role): self
    {
        return new self("That person does not hold the [{$role->value}] role there.");
    }
}
