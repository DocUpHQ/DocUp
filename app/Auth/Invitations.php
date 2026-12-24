<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Auth;

use App\Audit\ActorType;
use App\Audit\Audit;
use App\Auth\Exceptions\InvitationRejected;
use App\Models\Invitation;
use App\Models\Organisation;
use App\Models\RoleAssignment;
use App\Models\User;
use App\Notifications\NotificationEvent;
use App\Notifications\Notifications;
use App\Support\SecretToken;
use App\Support\Uuid;
use Illuminate\Support\Facades\DB;

/**
 * Issues and accepts invitations (§8.2.4).
 *
 * §8.2.4: single-use, hashed, email-bound, 14-day expiry, with the role
 * assignment pre-staged and MFA enrolment forced on acceptance where policy
 * demands it.
 *
 * The sole creator of {@see Invitation} rows, which is why that model has no
 * `$fillable`: an invitation carries a pre-staged role, so a mass-assignable
 * `role` column would be privilege escalation one careless controller away.
 */
final class Invitations
{
    /** §8.2.4 fixes this at 14 days. */
    public const EXPIRY_DAYS = 14;

    /**
     * A default rather than a required argument, because `RtdImporter`
     * defaults its own constructor argument to `new Invitations`.
     *
     * @param  RoleAssignments  $assignments  grants the invited role when an invitation is accepted
     * @param  RoleResolver  $roles  what the inviter holds, which bounds what they may invite to
     */
    public function __construct(
        private readonly RoleAssignments $assignments = new RoleAssignments,
        private readonly RoleResolver $roles = new RoleResolver,
    ) {}

    /**
     * Issue an invitation and return the **plaintext code**, once.
     *
     * 🛑 The code is returned and never stored. Only its SHA-256 hash reaches
     * the database (§9.1.4), so a stolen dump yields no usable invitations and
     * the code cannot be recovered to be re-sent — re-sending means issuing a
     * new one, which is the correct behaviour for a single-use credential
     * anyway.
     *
     * @return array{0: Invitation, 1: string} the record and the plaintext code
     */
    public function issue(
        Organisation $organisation,
        string $email,
        Role $role,
        User $invitedBy,
        Scope $scope = Scope::Organisation,
        ?string $scopeId = null,
    ): array {
        /*
         * Only an organisation-scope invitation may leave its subject out,
         * which is the organisation itself. A project invitation with no
         * project used to fall back to the organisation's id here, and was
         * then refused as a grant the inviter may not make: the wrong reason
         * (RM-320). It is now refused as what it is, a scope with no subject.
         */
        $scopeId = match ($scope) {
            Scope::Installation => null,
            Scope::Organisation => $scopeId ?? $organisation->id,
            default => $scopeId,
        };

        if ($scope->requiresSubjectId() && $scopeId === null) {
            throw InvitationRejected::scopeNeedsSubject($scope);
        }

        /*
         * 🛑 RM-189 (S1-15): checked here, inside the service, before any HTTP
         * surface reaches it. An invitation is a role grant waiting for an
         * address, so it needs what a grant needs: the role at the scope it
         * belongs to (a `project_writer` "at organisation scope" is a grant no
         * screen could ever explain), and an inviter who may make that grant.
         */
        if ($role->scope() !== $scope) {
            throw InvitationRejected::roleOutsideItsScope($role, $scope);
        }

        if (! $this->mayGrant($invitedBy, $organisation, $scope, $scopeId)) {
            throw InvitationRejected::inviterMayNotGrant($role);
        }

        $code = SecretToken::generate('docup_inv');

        $issued = DB::transaction(function () use ($organisation, $email, $role, $invitedBy, $scope, $scopeId, $code): array {
            $invitation = new Invitation;

            $invitation->forceFill([
                'id' => Uuid::v7(),
                'organisation_id' => $organisation->id,
                'email' => mb_strtolower(trim($email)),
                'token_hash' => SecretToken::hash($code),
                'token_hash_prefix' => SecretToken::prefix($code),
                'role' => $role->value,
                'scope_type' => $scope->value,
                'scope_id' => $scopeId,
                'invited_by' => $invitedBy->id,
                'expires_at' => now()->addDays(self::EXPIRY_DAYS),
            ])->save();

            // §8.22.4: the mutation and its audit row in one transaction.
            // 🛑 §8.22.5: the email does NOT go in the payload. It is personal
            // data, the payload is hashed, and a hashed email can never be
            // erased — the whole point of actor_labels being separate.
            Audit::record(
                action: 'organisation.invitation.issued',
                actorType: ActorType::User,
                organisationId: $organisation->id,
                actorId: $invitedBy->id,
                subjectType: 'invitation',
                subjectId: $invitation->id,
                payload: ['role' => $role->value, 'scope' => $scope->value],
            );

            return [$invitation, $code];
        });

        /*
         * §8.18.1 (RM-192): an invitation is access about to be granted, so
         * the organisation's owners hear of it. 🛑 The role and nothing else:
         * the address is personal data (§8.22.5), and the code is a
         * credential.
         *
         * 🛑 After the commit, which a rollback discards. A dry-run import
         * rolls back the invitations it issues, and the owners were mailed
         * about each one anyway, on every rehearsal (RM-804, B33-15).
         */
        $organisationId = $organisation->id;

        DB::afterCommit(static fn () => app(Notifications::class)->dispatch(
            event: NotificationEvent::MemberInvited,
            organisationId: $organisationId,
            data: ['role' => $role->value],
        ));

        return $issued;
    }

    /**
     * The open invitation a code names, or null — without accepting it.
     *
     * The acceptance page needs to say what is being accepted, and
     * whether the invited address already has an account, before the person
     * decides. A lookup, not a claim: nothing is stamped, and a spent,
     * revoked or expired invitation answers null exactly like an unknown code,
     * so the page cannot be used to learn which codes once existed.
     */
    public function peek(string $code): ?Invitation
    {
        $invitation = Invitation::query()
            ->where('token_hash_prefix', SecretToken::prefix($code))
            ->get()
            ->first(fn (Invitation $candidate): bool => SecretToken::matches($code, $candidate->token_hash));

        return $invitation instanceof Invitation && $invitation->isOpen() ? $invitation : null;
    }

    /**
     * Accept an invitation, creating the pre-staged role assignment.
     *
     * 🛑 Email-bound (§8.2.4): the accepting user's address must match. Without
     * that check an invitation code is a bearer token for a role — forward the
     * email to anyone and they hold it. The comparison is case-insensitive
     * because addresses are stored lowercased, and `hash_equals` because it is
     * still a credential comparison.
     *
     * @throws InvitationRejected
     */
    public function accept(string $code, User $user): RoleAssignment
    {
        $invitation = Invitation::query()
            ->where('token_hash_prefix', SecretToken::prefix($code))
            ->get()
            ->first(fn (Invitation $candidate): bool => SecretToken::matches($code, $candidate->token_hash));

        if (! $invitation instanceof Invitation) {
            throw InvitationRejected::unknownCode();
        }

        if (! $invitation->isOpen()) {
            throw InvitationRejected::notOpen($invitation);
        }

        if (! hash_equals($invitation->email, mb_strtolower(trim($user->email)))) {
            throw InvitationRejected::wrongRecipient();
        }

        return DB::transaction(function () use ($invitation, $user): RoleAssignment {
            /*
             * 🛑 RM-189: re-read under a row lock. Two acceptances of one code
             * racing past the check above would each grant the role; the
             * second now waits, then finds the invitation accepted.
             */
            $invitation = Invitation::query()->whereKey($invitation->id)->lockForUpdate()->first();

            if (! $invitation instanceof Invitation || ! $invitation->isOpen()) {
                throw $invitation instanceof Invitation ? InvitationRejected::notOpen($invitation) : InvitationRejected::unknownCode();
            }

            /*
             * Through the table's one writer, so the grant bumps
             * `permission_epoch` (RM-79): the newcomer's readers are
             * re-decided on their next request, as a revoke would be.
             */
            $assignment = $this->assignments->grant(
                user: $user,
                role: $invitation->role,
                scope: $invitation->scope_type,
                scopeId: $invitation->scope_id,
                organisationId: $invitation->organisation_id,
                // §10.1: recorded so §8.13.7 reconciliation can tell which rows
                // it owns. An invite-sourced grant must not be stripped by IdP
                // reconciliation that only manages its own.
                source: 'invite',
                actorId: $user->id,
            );

            // 🛑 Single-use (§8.2.4): stamped inside the same transaction as the
            // grant. Stamped afterwards, a crash between the two would leave a
            // live invitation that had already granted its role — reusable, and
            // granting again each time.
            $invitation->forceFill(['accepted_at' => now()])->save();

            Audit::record(
                action: 'organisation.invitation.accepted',
                actorType: ActorType::User,
                organisationId: $invitation->organisation_id,
                actorId: $user->id,
                subjectType: 'role_assignment',
                subjectId: $assignment->id,
                payload: [
                    'role' => $invitation->role->value,
                    'scope' => $invitation->scope_type->value,
                    'mfa_required' => $invitation->forcesMfaEnrolment(),
                ],
            );

            return $assignment;
        });
    }

    /** Revoke an unaccepted invitation. */
    public function revoke(Invitation $invitation, User $actor): void
    {
        DB::transaction(function () use ($invitation, $actor): void {
            $invitation->forceFill(['revoked_at' => now()])->save();

            Audit::record(
                action: 'organisation.invitation.revoked',
                actorType: ActorType::User,
                organisationId: $invitation->organisation_id,
                actorId: $actor->id,
                subjectType: 'invitation',
                subjectId: $invitation->id,
            );
        });
    }

    /**
     * The grant authority, from the one place it is defined: an invitation is
     * a deferred grant, so it must be refused exactly where a direct grant
     * would be (RM-189; {@see RoleGrants::mayGrant()}).
     */
    private function mayGrant(User $inviter, Organisation $organisation, Scope $scope, ?string $scopeId): bool
    {
        return (new RoleGrants($this->assignments, $this->roles))
            ->mayGrant($inviter, $scope, $organisation->id, $scopeId);
    }
}
