<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Auth;

use App\Audit\ActorType;
use App\Audit\Audit;
use App\Models\RoleAssignment;
use App\Models\User;
use App\Support\Uuid;
use Illuminate\Database\Eloquent\Builder;

/**
 * Who owns this installation — asked and answered in one place.
 *
 * ## 🛑 Why this class exists at all
 *
 * §12 gives `installation.organisation.create` to `installation_owner` alone,
 * and §8.13.6 forbids **any** bearer token from holding an installation-scope
 * administrative capability, "validated at mint". Those two sentences together
 * mean the first organisation on an installation can only be created by a
 * signed-in installation owner.
 *
 * Phase 33 found that nothing in `app/` had ever written such a row.
 * `docup:install` created a `users` row and stopped, so a correctly installed
 * DocUp had an administrator who could not create the first organisation
 * through the dashboard, through the API, or at all — while `docup:doctor`
 * reported the installation healthy. It was invisible because every test that
 * needed the role inserted it directly, which is this phase's recurring shape:
 * a control exercised only where it is also staged.
 *
 * ## One declaration, two readers
 *
 * `docup:install` writes the row and `docup:doctor` reports its absence, and
 * both ask this class rather than the table. The alternative — a query in the
 * installer and a second query in the doctor — is two definitions of "owned",
 * and the one that drifts is the one in the check nobody reads until something
 * is already wrong.
 */
final class InstallationOwners
{
    /** Does anybody own this installation? */
    public function exist(): bool
    {
        return $this->count() > 0;
    }

    /** How many users hold the installation-owner role. */
    public function count(): int
    {
        return $this->query()->count();
    }

    /**
     * Grant the installation-owner role, idempotently.
     *
     * 🛑 Idempotent because `docup:install` is idempotent by design — an
     * operator re-running it after a half-finished first attempt is normal, and
     * §8.1.8's command says so in its own docblock. A second grant would leave
     * two rows that §8.13.7's reconciliation and every revocation path then
     * have to agree about.
     *
     * @param  string  $via  What created the grant, for the audit payload.
     */
    public function grant(User $user, string $via): RoleAssignment
    {
        $existing = $this->query()->where('subject_id', $user->id)->first();

        if ($existing instanceof RoleAssignment) {
            return $existing;
        }

        $assignment = new RoleAssignment;

        $assignment->forceFill([
            'id' => Uuid::v7(),
            /* §10.1: an installation-scope grant carries no organisation. */
            'organisation_id' => null,
            'subject_type' => 'user',
            'subject_id' => $user->id,
            'scope_type' => Scope::Installation->value,
            'scope_id' => null,
            'role' => Role::InstallationOwner->value,
            /*
             * 🛑 `manual`, and the value matters. §8.13.7's directory
             * reconciliation strips only the rows it owns, so a grant marked
             * `scim` or `oidc` would be removed the first time a sync ran and
             * found no matching group — taking the installation's only owner
             * with it.
             */
            'source' => 'manual',
        ])->save();

        Audit::record(
            action: 'installation.owner.granted',
            actorType: ActorType::System,
            subjectType: 'role_assignment',
            subjectId: $assignment->id,
            payload: ['role' => Role::InstallationOwner->value, 'via' => $via],
        );

        return $assignment;
    }

    /** @return Builder<RoleAssignment> */
    private function query(): Builder
    {
        return RoleAssignment::query()
            ->where('scope_type', Scope::Installation->value)
            ->where('role', Role::InstallationOwner->value)
            ->where('subject_type', 'user');
    }
}
