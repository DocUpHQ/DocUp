<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Api\Presenter;
use App\Branding\ThemeScope;
use App\Branding\TokenRefused;
use App\Http\Controllers\Api\Concerns\ResolvesApiSubjects;
use App\Http\Controllers\Api\Concerns\ResolvesTokenActor;
use App\Models\ThemeRevision;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * §8.19.1's "theme revisions" at organisation scope (RM-660): list, draft
 * and read the theme every project in the token's organisation inherits.
 *
 * 🛑 The rung is the token's own organisation and nothing else: there is no
 * organisation in the path to name another. Every rule is in the services
 * {@see ThemeScope} reaches, which the project routes and the dashboard
 * reach too, so a draft is validated and a lock checked exactly as there.
 */
final class OrganisationThemeRevisionController
{
    use ResolvesApiSubjects;
    use ResolvesTokenActor;

    /** The organisation's theme revisions, oldest first (§8.14.6). */
    public function index(Request $request): JsonResponse
    {
        return new JsonResponse([
            'data' => array_map(
                static fn (ThemeRevision $revision): array => Presenter::themeRevision($revision),
                $this->scope($request)->all(),
            ),
        ]);
    }

    /**
     * Save a draft. It affects no reader until it is published.
     *
     * Unlike the dashboard, what is sent is the whole revision: locks, chrome
     * and email slots left out are empty, as on the project route.
     *
     * @throws TokenRefused 422 with §8.14.2's reason code
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'tokens' => ['present', 'array'],
            'locks' => ['sometimes', 'array'],
            'chrome' => ['sometimes', 'array'],
            'email' => ['sometimes', 'array'],
        ]);

        /** @var array<array-key, mixed> $tokens */
        $tokens = $validated['tokens'];
        /** @var array<array-key, mixed> $locks */
        $locks = $validated['locks'] ?? [];
        /** @var array<array-key, mixed> $chrome */
        $chrome = $validated['chrome'] ?? [];
        /** @var array<array-key, mixed> $email */
        $email = $validated['email'] ?? [];

        $revision = $this->scope($request)->draft(
            tokens: $tokens,
            actorId: $this->actor($request),
            locks: $locks,
            chrome: $chrome,
            email: $email,
        );

        return new JsonResponse(['data' => Presenter::themeRevision($revision)], 201);
    }

    /** One of the organisation's theme revisions, or 404. */
    public function show(Request $request, string $themeRevision): JsonResponse
    {
        $revision = $this->scope($request)->find($themeRevision);

        if ($revision === null) {
            throw $this->notFound();
        }

        return new JsonResponse(['data' => Presenter::themeRevision($revision)]);
    }

    private function scope(Request $request): ThemeScope
    {
        return ThemeScope::organisation($this->organisationFromToken($request));
    }
}
