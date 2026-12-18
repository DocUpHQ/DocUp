<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Organisations\Concerns;

use App\Auth\Capability;
use App\Models\Organisation;
use App\Models\Team;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * What the team pages share (§8.2.3; RM-320): who may see them, who may
 * change them, and which team the address names.
 *
 * The same split as the API: `organisation.view` reads teams, and
 * `organisation.team.manage` changes them (§8.19.1).
 */
trait ManagesTeams
{
    /**
     * The person and the organisation; a 404 unless they may `$needs` here (§8.2.2).
     *
     * @return array{0: User, 1: Organisation}
     */
    private function teamsHolder(Request $request, Capability $needs = Capability::OrganisationTeamManage): array
    {
        $user = $request->user();
        $organisation = $request->attributes->get('organisation');

        abort_unless(
            $user instanceof User
                && $organisation instanceof Organisation
                && $user->can($needs->value, $organisation->id),
            404,
        );

        return [$user, $organisation];
    }

    /**
     * The team the address names, in this organisation (the tenant scope
     * keeps the lookup inside it), or a 404.
     */
    private function team(string $slug): Team
    {
        $team = Team::query()->where('slug', $slug)->first();

        abort_unless($team instanceof Team, 404);

        return $team;
    }
}
