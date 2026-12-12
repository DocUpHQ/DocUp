<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Auth\Exceptions;

use App\Auth\Role;
use App\Support\Refusal;

/**
 * A role grant or revocation refused, with the sentence an operator reads
 * (Phase 42, RM-131).
 */
final class RoleGrantRefused extends \RuntimeException implements Refusal
{
    private function __construct(
        /** The second half of the `role.<reason>` identifier. */
        public readonly string $reason,
        string $message,
    ) {
        parent::__construct($message);
    }

    /**
     * The actor may not grant or revoke this role at this scope.
     */
    public static function mayNotGrant(Role $role): self
    {
        return new self('may_not_grant', "You may not grant or revoke the [{$role->value}] role here.");
    }

    /**
     * The role is held at project or organisation scope, and the command
     * named neither.
     */
    public static function needsScope(Role $role): self
    {
        return new self('needs_scope', "The [{$role->value}] role is held at [{$role->scope()->value}] scope; name the "
            .($role->scope()->value === 'project' ? 'project with --project' : 'organisation with --organisation').'.');
    }

    /**
     * 🛑 §12's bootstrap: `installation.organisation.create` belongs to the
     * owner alone, so revoking the last one leaves an installation nobody can
     * extend. The doctor fails on that state; this refuses to create it.
     */
    public static function lastOwner(): self
    {
        return new self('last_owner', 'That is the installation\'s last owner; grant the role to someone else first.');
    }

    /**
     * The person does not hold the role being revoked.
     */
    public static function notHeld(Role $role): self
    {
        return new self('not_held', "That person does not hold the [{$role->value}] role there.");
    }

    /**
     * §8.19.1's stable identifier, `role.<reason>`.
     */
    public function identifier(): string
    {
        return 'role.'.$this->reason;
    }
}
