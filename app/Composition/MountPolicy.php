<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Composition;

use App\Auth\AccessLevel;
use App\Models\Component;
use App\Models\ComponentGrant;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\TeamMember;

/**
 * §8.7.7's ceiling and §8.7.8's grant — the two questions asked before any
 * mount exists.
 *
 * 🛑 A pure policy, with no writes. It is separate from {@see Mounts}
 * because §8.7.7 asks the ceiling question in **three** places and they must
 * agree:
 *
 *   1. "validated when a mount is created" — {@see Mounts::attach()};
 *   2. "denormalised into the published manifest" — the publisher's
 *      `min_access_snapshot`;
 *   3. "**re-evaluated on every request after mount matching**" — the
 *      serving path.
 *
 * Three call sites and one implementation, because three implementations of
 * a confidentiality rule is three chances to disagree, and the one that
 * disagrees in the permissive direction is a disclosure. Loosening a ceiling
 * asks the same comparison once more, over every existing mount
 * ({@see self::declassifies()}, from {@see Components::setMinAccess()}).
 */
final readonly class MountPolicy
{
    /**
     * 🛑 §8.7.7: may this component be mounted on this version at all?
     *
     * > "Mounting a component whose ceiling is stricter than the target
     * > version's effective visibility MUST be **refused, not warned**."
     *
     * "Effective visibility" is the **maximum order of project and version
     * visibility**, which §12.3's own table spells out — a public version of
     * a members-only project is members-only, because the project is a
     * ceiling too. Taking the version's alone would let a public version
     * inside a private project mount anything.
     */
    public function permitsMount(Component $component, ProjectVersion $version, ?Project $project = null): bool
    {
        return ! $component->min_access->stricter($this->effectiveVisibility($version, $project));
    }

    /**
     * The visibility a mount is measured against.
     *
     * 🛑 The stricter of the project's and the version's, never one of
     * them. §12.3: "effective visibility is the maximum order of project and
     * version visibility."
     */
    public function effectiveVisibility(ProjectVersion $version, ?Project $project = null): AccessLevel
    {
        $project ??= $version->project;

        $versionLevel = $version->visibility;

        if (! $project instanceof Project) {
            /*
             * A version with no project cannot be reasoned about, so the
             * strictest answer is the only safe one. This is unreachable
             * through the application — the foreign key is NOT NULL — and
             * is here because "unreachable" is a claim about today's code
             * and `restricted` costs nothing if it is wrong.
             */
            return AccessLevel::Restricted;
        }

        return $versionLevel->stricter($project->visibility) ? $versionLevel : $project->visibility;
    }

    /**
     * 🛑 §8.7.7: would changing a mount's ceiling from `$from` to `$to`
     * widen who may read it inside this version?
     *
     * > "Loosening a ceiling MUST be a separate audited action that
     * > re-validates every existing mount and unpublishes any version it
     * > would declassify."
     *
     * A reader inside a mount needs the stricter of the version's effective
     * visibility and the mount's ceiling — §12.3 asks both, and the ceiling
     * is the one re-evaluated "after mount matching". So the ceiling decides
     * anything only where it is stricter than the version, and that is
     * exactly where loosening it declassifies.
     *
     * Phase 13 held that this could never happen, because every mount was
     * validated against the ceiling when it was made (B-01). That is true
     * only while the version's visibility stands still, and §18.23 records
     * it not standing still: a version flipped to public after its mounts
     * were made is protected inside each stricter mount by the ceiling
     * ALONE, and loosening that ceiling is what lets the next publication
     * serve the mount to everybody the version admits.
     *
     * Here, beside {@see self::permitsMount()}, because it is the same
     * comparison asked from the other side, and two implementations of it
     * would be two chances to disagree.
     */
    public function declassifies(
        AccessLevel $from,
        AccessLevel $to,
        ProjectVersion $version,
        ?Project $project = null,
    ): bool {
        $effective = $this->effectiveVisibility($version, $project);

        return $this->stricterOf($from, $effective)->stricter($this->stricterOf($to, $effective));
    }

    /**
     * 🛑 §8.7.8: "Mounting a component a team does not own MUST require an
     * explicit `component_grants` row. Mounting is not implicitly
     * organisation-wide."
     *
     * Two ways to be permitted, and nothing else:
     *
     *   1. The actor is in the **owning team**. Owning is the permission.
     *   2. An explicit `component_grants` row names a team the actor is in.
     *
     * 🛑 **An organisation-owned component (`owner_team_id` null) is owned by
     * no team, so every team needs a grant for it.** Phase 13 read null the
     * other way — nobody's team owns it, so nobody needs a grant — and that
     * made every team-less component mountable by any project admin in the
     * organisation: "implicitly organisation-wide", the one reading §8.7.8
     * rules out by name (B-03). The ceiling was then all that stood between
     * such a component and a public project. Existing mounts are untouched,
     * because the grant is asked when a mount is made and at no other time;
     * what changes is that the next mount needs a grant, which
     * {@see ComponentGrants::grant()} accepts for a team-less component for
     * exactly this reason.
     *
     * 🛑 A null actor is the SYSTEM, and the system is permitted. The caller
     * that relies on it is `docup:dogfood`, which an operator runs on the
     * host to mount the manual's own components — not a project admin
     * reaching for somebody else's, which is the population §8.7.8 is about.
     * The publisher's degenerate path is deliberately NOT such a caller: it
     * refuses the system any component the project has never mounted rather
     * than asking here (`Publisher::degenerateComponentFor()`).
     *
     * 🛑 **Locking reads.** {@see Mounts::attach()} asks this inside the
     * transaction that writes the mount, and these reads hold the membership
     * and grant rows they find until it commits — so a grant revoked, or an
     * actor removed from the team, cannot land between this answer and the
     * insert it permits. A locking read also sees the latest committed rows
     * rather than the transaction's snapshot, which is the half that makes a
     * revocation that committed first visible here at all. Outside a
     * transaction the locks end with the statement and cost nothing.
     *
     * @param  string|null  $actorId  raw 16 bytes, or null for the system
     */
    public function permitsActor(Component $component, ?string $actorId): bool
    {
        if ($actorId === null) {
            return true;
        }

        $teams = TeamMember::query()
            ->where('user_id', $actorId)
            ->sharedLock()
            ->pluck('team_id')
            ->all();

        if ($component->owner_team_id !== null && in_array($component->owner_team_id, $teams, true)) {
            return true;
        }

        if ($teams === []) {
            return false;
        }

        /*
         * `first()` rather than `exists()`: the framework wraps an `exists()`
         * in `select exists(…)`, which would put the locking clause inside a
         * subquery, and a lock that might not be taken is not one to rely on.
         */
        return ComponentGrant::query()
            ->where('component_id', $component->id)
            ->where('capability', 'mount')
            ->whereIn('team_id', $teams)
            ->sharedLock()
            ->first() instanceof ComponentGrant;
    }

    /** The stricter of two levels on §12.3's lattice; either, when they are equal. */
    private function stricterOf(AccessLevel $a, AccessLevel $b): AccessLevel
    {
        return $a->stricter($b) ? $a : $b;
    }
}
