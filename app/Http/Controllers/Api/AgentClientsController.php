<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Api\Presenter;
use App\Http\Controllers\Api\Concerns\ResolvesAgentOrganisation;
use App\OAuth\RegisteredClients;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** §8.24.11's pre-registered clients, over API v3 (§8.19.1). */
final class AgentClientsController
{
    use ResolvesAgentOrganisation;

    /** @param  RegisteredClients  $clients  the one writer of them */
    public function __construct(private readonly RegisteredClients $clients) {}

    /** The organisation's registered clients. */
    public function index(Request $request): JsonResponse
    {
        return new JsonResponse(['data' => array_map(Presenter::agentClient(...), $this->clients->all($this->organisationOf($request)))]);
    }

    /** Register one. 🛑 `secret` is in this response and in no other. */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'redirect_uris' => ['required', 'array', 'min:1', 'max:20'],
            'redirect_uris.*' => ['required', 'string', 'max:2048'],
            'confidential' => ['sometimes', 'boolean'],
        ]);
        $organisation = $this->organisationOf($request);

        try {
            $made = $this->clients->create($organisation, (string) $validated['name'], array_values(array_map(strval(...), (array) $validated['redirect_uris'])), (bool) ($validated['confidential'] ?? false), $this->actor($request));
        } catch (\InvalidArgumentException $refused) {
            return new JsonResponse(['message' => $refused->getMessage(), 'errors' => ['redirect_uris' => [$refused->getMessage()]]], 422);
        }

        foreach ($this->clients->all($organisation) as $client) {
            if ($client['id'] === $made['id']) {
                return new JsonResponse(['data' => Presenter::agentClient($client), 'secret' => $made['secret']], 201);
            }
        }

        abort(404);
    }

    /** Remove one, and end its connections. */
    public function destroy(Request $request, string $client): Response
    {
        abort_unless($this->clients->delete($this->organisationOf($request), $this->key($client), $this->actor($request)), 404);

        return new Response('', 204);
    }
}
