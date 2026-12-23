<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Organisations\Concerns;

use App\Auth\Capability;
use App\Models\Organisation;
use App\Models\User;
use App\Support\Uuid;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Who may change an organisation's AI applications, asked the same way by each controller (§8.24.13). */
trait ManagesAgentClients
{
    /** @return array{Organisation, User} 404 for anybody else (§8.12.23) */
    private function administrator(Request $request): array
    {
        $organisation = $request->attributes->get('organisation');
        $user = $request->user();

        abort_unless(
            $organisation instanceof Organisation && $user instanceof User
                && $user->can(Capability::OrganisationUpdate->value, $organisation->id) === true,
            404,
        );

        return [$organisation, $user];
    }

    /** A route's identifier as raw bytes, or a 404. */
    private function key(string $id): string
    {
        return Uuid::tryToBytes($id) ?? abort(404);
    }

    /** Back to the page, saying what happened. */
    private function done(string $status): RedirectResponse
    {
        return back()->with('agents_status', $status);
    }
}
