<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Dashboard;

use App\Models\User;
use App\OAuth\ConnectedAgents;
use App\Support\Uuid;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** §8.24.13: "A DocUp user's Account page MUST list their connected agents … and revoke any." */
final readonly class AccountAgentsController
{
    /** @param  ConnectedAgents  $agents  the person's connections */
    public function __construct(private ConnectedAgents $agents) {}

    /** Disconnect one of the signed-in person's own agents. */
    public function destroy(Request $request, string $connection): RedirectResponse
    {
        $user = $request->user();
        $id = Uuid::tryToBytes($connection);
        abort_unless($user instanceof User && $id !== null && $this->agents->revokeOwn($user->id, $id), 404);

        return back()->with('status', 'agent-disconnected');
    }
}
