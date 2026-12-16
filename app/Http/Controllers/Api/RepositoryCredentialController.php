<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Api\Presenter;
use App\Http\Controllers\Api\Concerns\ResolvesApiSubjects;
use App\Http\Controllers\Api\Concerns\ResolvesTokenActor;
use App\Models\RepositoryCredential;
use App\Source\Provider;
use App\Source\SourceAccounts;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The accounts DocUp reads private repositories with (§8.3.3).
 *
 * 🛑 A token goes in and never comes out: {@see Presenter::repositoryCredential()}
 * publishes which server it is for and nothing it was sealed from.
 */
final class RepositoryCredentialController
{
    use ResolvesApiSubjects;
    use ResolvesTokenActor;

    /** @param  SourceAccounts  $accounts  connects and removes accounts */
    public function __construct(private readonly SourceAccounts $accounts) {}

    /** The organisation's accounts, by name. */
    public function index(Request $request): JsonResponse
    {
        /** @var list<RepositoryCredential> $accounts */
        $accounts = array_values(RepositoryCredential::query()->orderBy('display_name')->get()->all());

        return new JsonResponse([
            'data' => array_map(static fn (RepositoryCredential $a): array => Presenter::repositoryCredential($a), $accounts),
        ]);
    }

    /** Connect an account (§8.3.3). */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate(SourceAccounts::rules());

        $account = $this->accounts->connect(
            organisationId: $this->organisationFromToken($request),
            provider: Provider::from((string) $validated['provider']),
            host: isset($validated['host']) ? (string) $validated['host'] : null,
            name: (string) $validated['name'],
            token: (string) $validated['token'],
            username: isset($validated['username']) ? (string) $validated['username'] : null,
            actorId: $this->actor($request),
        );

        return new JsonResponse(['data' => Presenter::repositoryCredential($account)], 201);
    }

    /** Remove an account and its token, unless a repository still uses it. */
    public function destroy(Request $request, string $credential): JsonResponse
    {
        $this->accounts->remove($this->locate(RepositoryCredential::class, $credential), $this->actor($request));

        return new JsonResponse(null, 204);
    }
}
