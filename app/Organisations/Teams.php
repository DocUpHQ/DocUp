<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Organisations;

use App\Audit\ActorType;
use App\Audit\Audit;
use App\Auth\RoleResolver;
use App\Collections\CollectionAlias;
use App\Composition\MountPolicy;
use App\Models\Component;
use App\Models\ComponentGrant;
use App\Models\Team;
use App\Models\TeamMember;
use App\Models\User;
use App\Support\Invalidation;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Teams and their membership (§8.2.3, §8.19.1).
 *
 * 🛑 **A team is membership, not permission** — §12.1 says so in the sentence
 * that rejects `spatie/laravel-permission`'s teams mode, and this class holds
 * the line: it writes `teams` and `team_members` and never touches
 * `role_assignments`. Roles reach a person through §12.1's scope chain, and a
 * service that quietly assigned one here would make the capability matrix
 * unenumerable from code, which is the property §12.1 says auditors require.
 *
 * 🛑 **Except that membership is an input to one authorisation decision.**
 * {@see MountPolicy::permitsActor()} reads `team_members` to answer §8.7.8, so
 * adding somebody to a team does grant them something: permission to mount the
 * components that team owns. That is why {@see self::addMember()} refuses a
 * user with no role in the organisation, and why {@see self::delete()} refuses
 * a team that still owns components — the deletion would otherwise widen that
 * permission to the whole organisation with nothing recording it.
 *
 * 🛑 **And so a membership change is a privilege change.** §8.13.3 regenerates
 * the dashboard session identifier "on privilege change", so every write to
 * `team_members` here bumps the member's `permission_epoch` in the same
 * transaction (RM-79). Only the people's counters move, never a
 * project's: §12.3 reads no team, so no reader's level depends on one.
 */
final class Teams
{
    /** §10.8's trigger for this class's bumps, as `epoch.bumped` records it. */
    public const string MEMBERSHIP_CAUSE = 'team membership change';

    /** @param  RoleResolver  $roles  the roles a person holds, as one union over the scope chain */
    public function __construct(private readonly RoleResolver $roles) {}

    /**
     * Create a team.
     *
     * @param  string  $organisationId  raw 16 bytes
     * @param  string|null  $actorId  raw 16 bytes, or null for the system
     *
     * @throws TeamRefused
     */
    public function create(string $organisationId, string $name, string $slug, ?string $actorId = null): Team
    {
        /*
         * The same grammar an organisation slug answers to, for the reason
         * {@see Organisations::create()} gives: one question, one answer. A
         * team slug stands in the dashboard's own URLs.
         */
        if (! CollectionAlias::isUsable($slug, 'projects')) {
            throw TeamRefused::of(TeamRejection::SlugUnusable, $slug);
        }

        return DB::transaction(function () use ($organisationId, $name, $slug, $actorId): Team {
            $team = new Team;

            try {
                $team->forceFill([
                    'organisation_id' => $organisationId,
                    'name' => $name,
                    'slug' => $slug,
                ])->save();
            } catch (UniqueConstraintViolationException) {
                throw TeamRefused::of(TeamRejection::SlugTaken, $slug);
            }

            Audit::record(
                action: 'team.created',
                actorType: $actorId === null ? ActorType::System : ActorType::User,
                organisationId: $organisationId,
                actorId: $actorId,
                subjectType: 'team',
                subjectId: $team->id,
                // §8.22.5 (RM-520): the slug, never the name, which is free
                // text that may name a person and could never leave the chain.
                payload: ['slug' => $slug],
            );

            return $team;
        });
    }

    /**
     * Rename a team, or move its slug.
     *
     * @param  string|null  $actorId  raw 16 bytes, or null for the system
     *
     * @throws TeamRefused
     */
    public function rename(Team $team, ?string $name, ?string $slug, ?string $actorId = null): Team
    {
        if ($slug !== null && ! CollectionAlias::isUsable($slug, 'projects')) {
            throw TeamRefused::of(TeamRejection::SlugUnusable, $slug);
        }

        $before = ['name' => $team->name, 'slug' => $team->slug];

        return DB::transaction(function () use ($team, $name, $slug, $actorId, $before): Team {
            try {
                $team->forceFill(array_filter([
                    'name' => $name,
                    'slug' => $slug,
                ], static fn (?string $value): bool => $value !== null))->save();
            } catch (UniqueConstraintViolationException) {
                throw TeamRefused::of(TeamRejection::SlugTaken, (string) $slug);
            }

            Audit::record(
                action: 'team.updated',
                actorType: $actorId === null ? ActorType::System : ActorType::User,
                organisationId: $team->organisation_id,
                actorId: $actorId,
                subjectType: 'team',
                subjectId: $team->id,
                // §8.22.5 (RM-520): that the name changed, never what it says.
                payload: [
                    'before' => ['slug' => $before['slug']],
                    'after' => ['slug' => $team->slug],
                    'name_changed' => $before['name'] !== $team->name,
                ],
            );

            return $team;
        });
    }

    /**
     * Delete a team.
     *
     * 🛑 Refused while the team owns a component or holds a grant. See
     * {@see TeamRejection::StillOwnsComponents} for the consequence the
     * refusal exists to prevent — `ON DELETE SET NULL` on
     * `components.owner_team_id` turns a team-owned component into an
     * organisation-owned one, which no team may mount without a grant
     * (B-03), so ownership would change with nothing in the audit
     * chain to say so.
     *
     * The team is soft-deleted (the model carries `SoftDeletes`), so the row
     * survives for the audit log's benefit. That is also why the refusal
     * matters rather than being belt-and-braces: a soft delete fires no
     * database-level `SET NULL`, so an installation could carry a deleted team
     * that is still the authorising owner of components — and the hard delete
     * that eventually prunes it would be the moment the permission widened,
     * long after anybody connected the two acts.
     *
     * @param  string|null  $actorId  raw 16 bytes, or null for the system
     *
     * @throws TeamRefused
     */
    public function delete(Team $team, ?string $actorId = null): void
    {
        $owned = Component::query()->where('owner_team_id', $team->id)->count();

        if ($owned > 0) {
            throw TeamRefused::of(TeamRejection::StillOwnsComponents, (string) $owned);
        }

        $grants = ComponentGrant::query()->where('team_id', $team->id)->count();

        if ($grants > 0) {
            throw TeamRefused::of(TeamRejection::StillHoldsGrants, (string) $grants);
        }

        DB::transaction(function () use ($team, $actorId): void {
            /*
             * Read before the delete: every member loses the team's
             * permissions, so every member's session is regenerated.
             */
            $members = [];

            foreach (TeamMember::query()->where('team_id', $team->id)->pluck('user_id') as $userId) {
                if (is_string($userId)) {
                    $members[] = $userId;
                }
            }

            TeamMember::query()->where('team_id', $team->id)->delete();

            Invalidation::bumpPermission(
                cause: self::MEMBERSHIP_CAUSE,
                userIds: $members,
                organisationId: $team->organisation_id,
                actorId: $actorId,
            );

            $team->delete();

            Audit::record(
                action: 'team.deleted',
                actorType: $actorId === null ? ActorType::System : ActorType::User,
                organisationId: $team->organisation_id,
                actorId: $actorId,
                subjectType: 'team',
                subjectId: $team->id,
                payload: ['slug' => $team->slug],
            );
        });
    }

    /**
     * Add a user to a team.
     *
     * 🛑 Refused unless the user already holds a role reaching this
     * organisation. {@see TeamRejection::UserNotInOrganisation} says why: users
     * are installation-scoped, so a user id is not evidence of belonging, and
     * membership is read by {@see MountPolicy::permitsActor()}.
     *
     * @param  string|null  $actorId  raw 16 bytes, or null for the system
     *
     * @throws TeamRefused
     */
    public function addMember(Team $team, User $user, ?string $actorId = null): TeamMember
    {
        if ($this->roles->rolesAnywhere($user, $team->organisation_id) === []) {
            throw TeamRefused::of(TeamRejection::UserNotInOrganisation);
        }

        return DB::transaction(function () use ($team, $user, $actorId): TeamMember {
            $member = new TeamMember;

            try {
                $member->forceFill([
                    'organisation_id' => $team->organisation_id,
                    'team_id' => $team->id,
                    'user_id' => $user->id,
                ])->save();
            } catch (UniqueConstraintViolationException) {
                throw TeamRefused::of(TeamRejection::AlreadyMember);
            }

            Invalidation::bumpPermission(
                cause: self::MEMBERSHIP_CAUSE,
                userIds: [$user->id],
                organisationId: $team->organisation_id,
                actorId: $actorId,
            );

            Audit::record(
                action: 'team.member_added',
                actorType: $actorId === null ? ActorType::System : ActorType::User,
                organisationId: $team->organisation_id,
                actorId: $actorId,
                subjectType: 'team',
                subjectId: $team->id,
                payload: ['user_id' => bin2hex($user->id)],
            );

            return $member;
        });
    }

    /**
     * Take a user out of every team (RM-498), each through
     * {@see self::removeMember()} so each is audited.
     *
     * @return int the number of memberships removed
     */
    public function removeFromAll(User $user, ?string $actorId = null): int
    {
        $memberships = TeamMember::query()->withoutGlobalScopes()->where('user_id', $user->id)->get();

        foreach ($memberships as $member) {
            $this->removeMember($member, $actorId);
        }

        return $memberships->count();
    }

    /**
     * Remove a user from a team.
     *
     * Never refused for emptiness: a team with no members is a valid state
     * (§8.2.3 names no minimum), and refusing the last removal would mean the
     * only way to empty a team is to delete it — which {@see self::delete()}
     * refuses while it owns anything. The two refusals together would make a
     * team with one member and one component unmaintainable.
     *
     * @param  string|null  $actorId  raw 16 bytes, or null for the system
     */
    public function removeMember(TeamMember $member, ?string $actorId = null): void
    {
        DB::transaction(function () use ($member, $actorId): void {
            $member->delete();

            Invalidation::bumpPermission(
                cause: self::MEMBERSHIP_CAUSE,
                userIds: [$member->user_id],
                organisationId: $member->organisation_id,
                actorId: $actorId,
            );

            Audit::record(
                action: 'team.member_removed',
                actorType: $actorId === null ? ActorType::System : ActorType::User,
                organisationId: $member->organisation_id,
                actorId: $actorId,
                subjectType: 'team',
                subjectId: $member->team_id,
                payload: ['user_id' => bin2hex($member->user_id)],
            );
        });
    }
}
