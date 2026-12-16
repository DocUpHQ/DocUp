<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Api\Presenter;
use App\Http\Controllers\Api\Concerns\ResolvesApiSubjects;
use App\Models\RepositoryCredential;
use App\Source\Hosting\ProviderHosting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The organisations, workspaces or projects an account can reach (§8.3.7). */
final class HostedOwnerController
{
    use ResolvesApiSubjects;

    /** @param  ProviderHosting  $hosting  asks the provider's API */
    public function __construct(private readonly ProviderHosting $hosting) {}

    /** Their names, as the repository listing accepts them. */
    public function index(Request $request, string $credential): JsonResponse
    {
        $owners = $this->hosting->owners($this->locate(RepositoryCredential::class, $credential));

        return new JsonResponse([
            'data' => array_map(static fn (string $name): array => Presenter::hostedOwner($name), $owners),
        ]);
    }
}
