<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Organisations;

use App\Http\Controllers\Organisations\Concerns\ManagesAgentClients;
use App\OAuth\RegisteredClients;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** §8.24.11's pre-registered clients, for the dashboard. */
final class AgentClientsController
{
    use ManagesAgentClients;

    /** @param  RegisteredClients  $clients  the one writer of them */
    public function __construct(private readonly RegisteredClients $clients) {}

    /** Register one. 🛑 A secret is flashed once, to the page that asked. */
    public function store(Request $request): RedirectResponse
    {
        [$organisation, $user] = $this->administrator($request);
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            // One to a line, as the form asks.
            'redirect_uris' => ['required', 'string', 'max:8192'],
            'confidential' => ['required', 'boolean'],
        ]);
        $redirects = array_values(array_filter(array_map(trim(...), explode("\n", (string) $validated['redirect_uris'])), static fn (string $line): bool => $line !== ''));

        try {
            $made = $this->clients->create($organisation, (string) $validated['name'], $redirects, (bool) $validated['confidential'], $user->id);
        } catch (\InvalidArgumentException) {
            return back()->withInput()->withErrors(['redirect_uris' => __('dashboard.organisation_agents.client_refused')]);
        }

        return $this->done('registered')->with('agents_client', [
            'name' => $made['client']->name,
            'client_id' => $made['client']->id,
            'secret' => $made['secret'],
        ]);
    }

    /** Remove one, and end its connections. */
    public function destroy(Request $request, string $organisationSlug, string $client): RedirectResponse
    {
        [$organisation, $user] = $this->administrator($request);
        abort_unless($this->clients->delete($organisation, $this->key($client), $user->id), 404);

        return $this->done('removed');
    }
}
