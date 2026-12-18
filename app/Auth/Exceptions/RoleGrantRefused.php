<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Auth\Exceptions;

use App\Auth\Role;
use App\Support\Refusal;

/**
 * A role grant or revocation refused, with the sentence an operator reads
 * (RM-131).
 */
final class RoleGrantRefused extends \RuntimeException implements Refusal
{
    private function __construct(
        /*
         * The whole `role.<reason>` identifier, spelled out at each factory
         * rather than joined here, so every one is a literal a reader, grep
         * and the abuse corpus's coverage check can find (§9.4).
         */
        private readonly string $refusal,
        string $message,
    ) {
        parent::__construct($message);
    }

    /**
     * The actor may not grant or revoke this role at this scope.
     */
    public static function mayNotGrant(Role $role): self
    {
        return new self('role.may_not_grant', "You may not grant or revoke the [{$role->value}] role here.");
    }

    /**
     * The role is held at project or organisation scope, and the command
     * named neither.
     */
    public static function needsScope(Role $role): self
    {
        return new self('role.needs_scope', "The [{$role->value}] role is held at [{$role->scope()->value}] scope; name the "
            .($role->scope()->value === 'project' ? 'project with --project' : 'organisation with --organisation').'.');
    }

    /**
     * 🛑 §12's bootstrap: `installation.organisation.create` belongs to the
     * owner alone, so revoking the last one leaves an installation nobody can
     * extend. The doctor fails on that state; this refuses to create it.
     */
    public static function lastOwner(): self
    {
        return new self('role.last_owner', 'That is the installation\'s last owner; grant the role to someone else first.');
    }

    /**
     * 🛑 The organisation's last administrator. Revoking it would leave the
     * organisation with nobody inside it who may grant a role, change a
     * domain or invite anybody, recoverable only by the installation's
     * owner. Grant the role to somebody else first.
     */
    public static function lastOrganisationAdministrator(): self
    {
        return new self('role.last_organisation_administrator', 'That is the organisation\'s last administrator; grant the role to someone else first.');
    }

    /**
     * The person does not hold the role being revoked.
     */
    public static function notHeld(Role $role): self
    {
        return new self('role.not_held', "That person does not hold the [{$role->value}] role there.");
    }

    /**
     * §8.19.1's stable identifier, `role.<reason>`.
     */
    public function identifier(): string
    {
        return $this->refusal;
    }
}
