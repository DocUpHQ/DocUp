<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Organisations\Concerns;

use App\Auth\Capability;
use App\Models\Organisation;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * Who may see and change an organisation's repositories on the dashboard: the
 * capability the API's own routes ask for (§8.19.1).
 *
 * A person without it gets 404, as every other dashboard page answers. The
 * page names private repositories nobody has connected to DocUp.
 */
trait AuthorisesRepositories
{
    /** @return array{0: User, 1: Organisation} */
    private function authoriseRepositories(Request $request): array
    {
        $actor = $request->user();
        $organisation = $request->attributes->get('organisation');

        abort_unless(
            $actor instanceof User
                && $organisation instanceof Organisation
                && $actor->can(Capability::OrganisationRepositoryManage->value, $organisation->id),
            404,
        );

        return [$actor, $organisation];
    }
}
