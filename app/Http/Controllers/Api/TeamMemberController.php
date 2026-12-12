<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Api\Presenter;
use App\Http\Controllers\Api\Concerns\ResolvesApiSubjects;
use App\Http\Controllers\Api\Concerns\ResolvesTokenActor;
use App\Models\Team;
use App\Models\TeamMember;
use App\Models\User;
use App\Organisations\Teams;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Team membership (§8.2.3, §8.19.1).
 *
 * 🛑 **The member is named by user identifier, never by email.** An endpoint
 * that accepted an address would have to decide what to do when no user has it,
 * and the useful-looking answer — create or invite — is §8.2.3's invitation
 * flow with its own capability (`organisation.member.invite`), its own audit
 * event and its own expiry. Folding it in here would let
 * `organisation.team.manage` mint installation users.
 */
final class TeamMemberController
{
    use ResolvesApiSubjects;
    use ResolvesTokenActor;

    /** @param  Teams  $teams  teams and their membership (§8.2.3) */
    public function __construct(private readonly Teams $teams) {}

    /** A team's members (§8.2.3). */
    public function index(Request $request, string $team): JsonResponse
    {
        $resolved = $this->locate(Team::class, $team);

        /** @var list<TeamMember> $members */
        $members = array_values(
            TeamMember::query()
                ->where('team_id', $resolved->id)
                ->orderBy('created_at')
                ->get()
                ->all(),
        );

        /*
         * One query for the users rather than a relation per row: a team of two
         * hundred people would otherwise be two hundred and one queries, and
         * `User` is installation-scoped so the ids are the only link.
         */
        $users = User::query()
            ->whereIn('id', array_map(static fn (TeamMember $m): string => $m->user_id, $members))
            ->get()
            ->keyBy(static fn (User $u): string => bin2hex($u->id));

        return new JsonResponse([
            'data' => array_map(
                static fn (TeamMember $m): array => Presenter::teamMember(
                    $m,
                    $users->get(bin2hex($m->user_id)),
                ),
                $members,
            ),
        ]);
    }

    /** Add a user to a team, named by identifier (§8.2.3). */
    public function store(Request $request, string $team): JsonResponse
    {
        $validated = $request->validate([
            'user_id' => ['required', 'string', 'max:36'],
        ]);

        $resolved = $this->locate(Team::class, $team);
        $user = $this->locate(User::class, (string) $validated['user_id']);

        $member = $this->teams->addMember($resolved, $user, $this->actor($request));

        return new JsonResponse(['data' => Presenter::teamMember($member, $user)], 201);
    }

    /** Take a member out of a team (§8.2.3). */
    public function destroy(Request $request, string $team, string $member): JsonResponse
    {
        $resolved = $this->locate(Team::class, $team);

        $this->teams->removeMember(
            $this->locateWithin(TeamMember::class, $member, 'team_id', $resolved->id),
            $this->actor($request),
        );

        return new JsonResponse(null, 204);
    }
}
