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
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * §8.14.6's publish at organisation scope (RM-660), refused below 3:1
 * unless overridden with a reason (§8.14.5), by the call every surface
 * makes. A publish here restyles every project in the organisation and
 * reconciles their `frame-ancestors` in the request.
 */
final class OrganisationThemeRevisionPublicationController
{
    use ResolvesApiSubjects;
    use ResolvesTokenActor;

    /** @throws TokenRefused 422 below 3:1 without an override and a reason */
    public function __invoke(Request $request, string $themeRevision): JsonResponse
    {
        $scope = ThemeScope::organisation($this->organisationFromToken($request));
        $revision = $scope->find($themeRevision);

        if ($revision === null) {
            throw $this->notFound();
        }

        $validated = $request->validate([
            'override_contrast' => ['sometimes', 'boolean'],
            'reason' => ['sometimes', 'string', 'max:500'],
        ]);

        $published = $scope->revisions()->publish(
            revision: $revision,
            actorId: $this->actor($request),
            override: (bool) ($validated['override_contrast'] ?? false),
            reason: (string) ($validated['reason'] ?? ''),
        );

        return new JsonResponse(['data' => Presenter::themeRevision($published)]);
    }
}
