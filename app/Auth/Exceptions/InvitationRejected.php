<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Auth\Exceptions;

use App\Auth\Role;
use App\Auth\Scope;
use App\Models\Invitation;
use App\Support\Refusal;

/**
 * An invitation could not be issued or accepted (§8.2.4).
 *
 * 🛑 The messages are deliberately uneven, and that unevenness is the design.
 * An administrator issuing an invitation gets a precise reason. Someone
 * presenting a code gets as little as possible: {@see self::unknownCode()} and
 * {@see self::wrongRecipient()} are worded identically, because distinguishing
 * them tells an attacker holding a leaked code whether it is live and whose
 * address it is bound to — turning a useless string into a target.
 */
final class InvitationRejected extends \RuntimeException implements Refusal
{
    private function __construct(
        /*
         * The whole `invitation.<reason>` identifier, spelled out at each
         * factory, as {@see RoleGrantRefused} spells its own.
         */
        private readonly string $refusal,
        string $message,
    ) {
        parent::__construct($message);
    }

    /**
     * §8.19.1's stable identifier, `invitation.<reason>`.
     *
     * 🛑 An unknown code and a code for somebody else share one identifier,
     * `invitation.code_invalid`, for the reason the class note gives.
     */
    public function identifier(): string
    {
        return $this->refusal;
    }

    /**
     * A code that names no invitation. Worded as {@see self::wrongRecipient()}
     * is, so the answer cannot confirm that a guessed code exists.
     */
    public static function unknownCode(): self
    {
        return new self('invitation.code_invalid', 'That invitation is not valid.');
    }

    /**
     * A real code presented by someone it was not sent to. Worded as an unknown
     * code is, so it tells the presenter nothing the code did not.
     */
    public static function wrongRecipient(): self
    {
        // Identical wording and identifier to unknownCode() on purpose. See the class note.
        return new self('invitation.code_invalid', 'That invitation is not valid.');
    }

    /** Safe to be specific: the holder has already proved they have the code. */
    public static function notOpen(Invitation $invitation): self
    {
        $reason = match (true) {
            $invitation->accepted_at !== null => 'has already been accepted',
            $invitation->revoked_at !== null => 'was revoked',
            default => 'has expired',
        };

        return new self('invitation.not_open', "That invitation {$reason}.");
    }

    /** RM-189: a role is granted only at the scope it belongs to. */
    public static function roleOutsideItsScope(Role $role, Scope $scope): self
    {
        return new self(
            'invitation.role_outside_its_scope',
            "The [{$role->value}] role is granted at [{$role->scope()->value}] scope, not [{$scope->value}].",
        );
    }

    /** RM-189: inviting someone with a role is granting it. */
    public static function inviterMayNotGrant(Role $role): self
    {
        return new self('invitation.inviter_may_not_grant', "You may not grant the [{$role->value}] role here.");
    }

    /** An invitation at a scope that needs a subject, an organisation or a project, and names none. */
    public static function scopeNeedsSubject(Scope $scope): self
    {
        return new self(
            'invitation.scope_needs_subject',
            "An invitation at [{$scope->value}] scope must name the thing it grants access to.",
        );
    }
}
