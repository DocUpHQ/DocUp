<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Api\Presenter;
use App\Branding\Assets\AssetIntake;
use App\Branding\Assets\AssetKind;
use App\Branding\ThemeScope;
use App\Branding\TokenRefused;
use App\Http\Controllers\Api\Concerns\ResolvesApiSubjects;
use App\Http\Controllers\Api\Concerns\ResolvesTokenActor;
use App\Models\ThemeAsset;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;

/**
 * §8.14.11's assets at organisation scope (RM-660): list and upload. An
 * asset here may be named by the organisation's theme and by every project
 * in it. The upload goes through {@see AssetIntake::accept()} and nothing
 * else, as on every other surface.
 */
final class OrganisationThemeAssetController
{
    use ResolvesApiSubjects;
    use ResolvesTokenActor;

    /** The organisation's own assets, newest first. */
    public function index(Request $request): JsonResponse
    {
        return new JsonResponse([
            'data' => array_map(
                static fn (ThemeAsset $asset): array => Presenter::themeAsset($asset),
                $this->scope($request)->assets(),
            ),
        ]);
    }

    /** @throws TokenRefused 422 when the file is refused */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            // The largest kind's cap, before the kind's own (RM-380).
            'file' => ['required', 'file', 'max:'.AssetIntake::largestCapKilobytes()],
            'kind' => ['required', 'string', Rule::enum(AssetKind::class)],
            'label' => ['required', 'string', 'min:1', 'max:120'],
        ]);

        $file = $validated['file'];
        $kind = AssetKind::from((string) $validated['kind']);

        // Measured before it is read: PHP takes a 1 GB body (RM-380).
        if ($file instanceof UploadedFile) {
            AssetIntake::assertWithinCap($kind, (int) $file->getSize());
        }

        $bytes = $file instanceof UploadedFile ? $file->get() : false;

        if (! is_string($bytes)) {
            return new JsonResponse(['error' => 'asset_unreadable'], 422);
        }

        $accepted = $this->scope($request)->upload($bytes, $kind, (string) $validated['label'], $this->actor($request));

        return new JsonResponse([
            'data' => Presenter::themeAsset($accepted->asset, $accepted->removed, $accepted->deduplicated),
        ], 201);
    }

    private function scope(Request $request): ThemeScope
    {
        return ThemeScope::organisation($this->organisationFromToken($request));
    }
}
