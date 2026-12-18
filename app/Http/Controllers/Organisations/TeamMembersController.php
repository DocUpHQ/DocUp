<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Organisations;

use App\Http\Controllers\Organisations\Concerns\ManagesTeams;
use App\Models\TeamMember;
use App\Models\User;
use App\Organisations\TeamRefused;
use App\Organisations\TeamRejection;
use App\Organisations\Teams;
use App\Projects\RefusalWording;
use App\Support\Uuid;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Who is in a team (§8.2.3, §17 P48 D3; RM-320).
 *
 * Through {@see Teams}, as `/api/v3/teams/{team}/members` is: only somebody
 * with a role in this organisation can join, and the refusal says so in the
 * API's words (§8.19.1).
 */
final class TeamMembersController
{
    use ManagesTeams;

    /** @param  Teams  $teams  adds and removes members (§8.2.3) */
    public function __construct(private readonly Teams $teams) {}

    /**
     * Add a person to the team.
     *
     * @throws NotFoundHttpException when the person may not manage teams here, or there is no such team
     */
    public function store(Request $request, string $organisationSlug, string $team): RedirectResponse
    {
        [$actor] = $this->teamsHolder($request);
        $found = $this->team($team);

        $validated = $request->validate(['user' => ['required', 'uuid']]);

        $person = User::query()->find(Uuid::toBytes((string) $validated['user']));

        try {
            // Nobody by that identifier is refused exactly as somebody from
            // another organisation is, so the form tells nobody which
            // identifiers belong to a person somewhere on the installation.
            if (! $person instanceof User) {
                throw TeamRefused::of(TeamRejection::UserNotInOrganisation);
            }

            $this->teams->addMember($found, $person, $actor->id);
        } catch (TeamRefused $refused) {
            return back()->withErrors(['team' => RefusalWording::team($refused->identifier())]);
        }

        return back()->with('status', 'added');
    }

    /**
     * Take a person out of the team.
     *
     * @throws NotFoundHttpException when the person may not manage teams here, or the membership is not this team's
     */
    public function destroy(Request $request, string $organisationSlug, string $team, string $member): RedirectResponse
    {
        [$actor] = $this->teamsHolder($request);
        $found = $this->team($team);

        $id = Uuid::tryToBytes($member);
        $membership = $id === null ? null : TeamMember::query()->whereKey($id)->where('team_id', $found->id)->first();
        abort_unless($membership instanceof TeamMember, 404);

        $this->teams->removeMember($membership, $actor->id);

        return back()->with('status', 'removed');
    }
}
