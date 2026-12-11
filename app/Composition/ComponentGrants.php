<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Composition;

use App\Audit\ActorType;
use App\Audit\Audit;
use App\Models\Component;
use App\Models\ComponentGrant;
use App\Models\Team;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * §8.7.8's cross-team mounting permission, as a write path (§8.19.1).
 *
 * > "Mounting a component a team does not own MUST require an explicit
 * > `component_grants` row. Mounting is not implicitly organisation-wide."
 *
 * 🛑 **This class decides nothing about mounting.** {@see MountPolicy} is the
 * one reader of these rows and the sole answer to "may this actor mount this
 * component"; everything here is bookkeeping about consent. The separation is
 * the point: a service that both granted and evaluated permission would be a
 * place where a convenience method could quietly answer its own question.
 *
 * 🛑 **The grantee is a team, never a user** — the reason is on
 * {@see ComponentGrant} and it is about evidence: a grant to a person is a
 * grant that leaves with them, and afterwards nobody can say whether the
 * mounts it authorised were ever authorised at all.
 */
final class ComponentGrants
{
    /**
     * What `component_grants.capability` can hold today.
     *
     * 🛑 Read from here rather than from the model, and published with the
     * refusal, because the shipped column is `enum('mount')` while §10's
     * schema names `mount` and `admin`. A controller that accepted `admin`
     * would produce a MySQL truncation error at write time — a 500 for an
     * operator who read the specification.
     */
    public const CAPABILITIES = ['mount'];

    /**
     * Grant a team permission to mount a component.
     *
     * @param  string|null  $actorId  raw 16 bytes, or null for the system
     *
     * @throws CompositionRefused
     */
    public function grant(
        Component $component,
        string $teamId,
        string $capability = 'mount',
        ?string $actorId = null,
    ): ComponentGrant {
        if (! in_array($capability, self::CAPABILITIES, true)) {
            throw CompositionRefused::of(CompositionRejection::GrantCapabilityUnknown, $capability);
        }

        /*
         * 🛑 The team is looked up through the tenancy scope rather than
         * trusted from the request, so a grant cannot name another
         * organisation's team. `component_grants` carries its own
         * `organisation_id` and the foreign keys would accept the row.
         *
         * Through the model's own route binding, so "identifier or slug" is
         * decided once per model (ADR 0006) and a reference that is not a
         * canonical UUID is a refusal rather than a query that silently
         * matches nothing.
         */
        $team = (new Team)->resolveRouteBinding($teamId);

        if (! $team instanceof Team) {
            throw CompositionRefused::of(CompositionRejection::GrantTeamUnknown);
        }

        /*
         * 🛑 An organisation-owned component takes a grant like any other
         * (B-03). Phase 13 refused one as pointless, because it read a null
         * owner as "every project admin may already mount it" — and §8.7.8
         * forbids exactly that: "Mounting is not implicitly
         * organisation-wide." A component no team owns is a component every
         * team needs a grant for, so this row is now the only way to mount
         * one at all ({@see MountPolicy::permitsActor()}).
         */
        if ($component->owner_team_id === $team->id) {
            throw CompositionRefused::of(CompositionRejection::GrantToOwningTeam, $team->slug);
        }

        return DB::transaction(function () use ($component, $team, $capability, $actorId): ComponentGrant {
            $grant = new ComponentGrant;

            try {
                $grant->forceFill([
                    'organisation_id' => $component->organisation_id,
                    'component_id' => $component->id,
                    'team_id' => $team->id,
                    'capability' => $capability,
                    'granted_by' => $actorId,
                ])->save();
            } catch (UniqueConstraintViolationException) {
                throw CompositionRefused::of(CompositionRejection::GrantExists, $team->slug);
            }

            Audit::record(
                action: 'component.grant_created',
                actorType: $actorId === null ? ActorType::System : ActorType::User,
                organisationId: $component->organisation_id,
                actorId: $actorId,
                subjectType: 'component',
                subjectId: $component->id,
                payload: [
                    'team' => $team->slug,
                    'capability' => $capability,
                ],
            );

            return $grant;
        });
    }

    /**
     * Revoke a grant.
     *
     * 🛑 Existing mounts are deliberately left standing. §8.7.7's ceiling is
     * what governs whether a mount may serve, and it is re-evaluated on every
     * composition; a revocation that tore down live documentation would make
     * the audited act of withdrawing consent indistinguishable from an outage,
     * and an operator correcting a mistaken grant would take a reader-facing
     * site down to do it. What a revocation guarantees is that the next mount
     * needs permission again.
     *
     * @param  string|null  $actorId  raw 16 bytes, or null for the system
     */
    public function revoke(ComponentGrant $grant, ?string $actorId = null): void
    {
        DB::transaction(function () use ($grant, $actorId): void {
            $grant->delete();

            Audit::record(
                action: 'component.grant_revoked',
                actorType: $actorId === null ? ActorType::System : ActorType::User,
                organisationId: $grant->organisation_id,
                actorId: $actorId,
                subjectType: 'component',
                subjectId: $grant->component_id,
                payload: [
                    'team_id' => bin2hex($grant->team_id),
                    'capability' => $grant->capability,
                ],
            );
        });
    }
}
