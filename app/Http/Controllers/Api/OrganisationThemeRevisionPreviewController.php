<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Api\Presenter;
use App\Branding\ThemeScope;
use App\Http\Controllers\Api\Concerns\ResolvesApiSubjects;
use App\Http\Controllers\Api\Concerns\ResolvesTokenActor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * §8.14.6's preview at organisation scope (RM-660): the branding the
 * organisation's rung resolves to with this revision in place, before it is
 * published. It changes nothing a reader receives.
 */
final class OrganisationThemeRevisionPreviewController
{
    use ResolvesApiSubjects;
    use ResolvesTokenActor;

    /** The organisation's rung as this revision would make it, or 404 for another rung's revision. */
    public function __invoke(Request $request, string $themeRevision): JsonResponse
    {
        $scope = ThemeScope::organisation($this->organisationFromToken($request));
        $revision = $scope->find($themeRevision);

        if ($revision === null) {
            throw $this->notFound();
        }

        $delivered = $scope->delivery()->previewOf($scope->target(), $revision);

        return new JsonResponse(['data' => Presenter::themePreview($revision, null, $delivered)]);
    }
}
