<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Api\Presenter;
use App\Http\Controllers\Api\Concerns\ResolvesApiSubjects;
use App\Models\RepositoryCredential;
use App\Source\Hosting\ListedRepository;
use App\Source\Hosting\ProviderHosting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The repositories an account can reach, a page at a time (§8.3.7).
 *
 * 🛑 "Names and descriptions MUST be treated as untrusted input." What arrives
 * here has been through {@see ListedRepository::read()}, and it is still
 * somebody else's text: a client that shows it escapes it.
 */
final class HostedRepositoryController
{
    use ResolvesApiSubjects;

    /** @param  ProviderHosting  $hosting  asks the provider's API */
    public function __construct(private readonly ProviderHosting $hosting) {}

    /** One page, with the cursor of the next and how many entries were left out. */
    public function index(Request $request, string $credential): JsonResponse
    {
        $validated = $request->validate([
            'owner' => ['sometimes', 'alpha_dash:ascii', 'max:128'],
            'cursor' => ['sometimes', 'string', 'max:16'],
        ]);

        $page = $this->hosting->repositories(
            $this->locate(RepositoryCredential::class, $credential),
            isset($validated['owner']) ? (string) $validated['owner'] : null,
            isset($validated['cursor']) ? (string) $validated['cursor'] : null,
        );

        return new JsonResponse([
            'data' => array_map(static fn (ListedRepository $r): array => Presenter::hostedRepository($r), $page->repositories),
            'next_cursor' => $page->next,
            'left_out' => $page->refused,
        ]);
    }
}
