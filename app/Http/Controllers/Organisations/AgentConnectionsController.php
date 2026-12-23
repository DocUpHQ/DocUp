<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Organisations;

use App\Http\Controllers\Organisations\Concerns\ManagesAgentClients;
use App\OAuth\ConnectedAgents;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** §8.24.13: an administrator "sees and revokes every grant in the organisation". */
final class AgentConnectionsController
{
    use ManagesAgentClients;

    /** @param  ConnectedAgents  $agents  the organisation's connections */
    public function __construct(private readonly ConnectedAgents $agents) {}

    /** End one. */
    public function destroy(Request $request, string $organisationSlug, string $connection): RedirectResponse
    {
        [$organisation, $user] = $this->administrator($request);
        abort_unless($this->agents->revokeIn($organisation, $this->key($connection), $user->id), 404);

        return $this->done('disconnected');
    }
}
