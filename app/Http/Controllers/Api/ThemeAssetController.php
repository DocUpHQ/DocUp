<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Api\Presenter;
use App\Branding\Assets\AssetIntake;
use App\Branding\Assets\AssetKind;
use App\Branding\CascadeLevel;
use App\Branding\TokenRefused;
use App\Http\Controllers\Api\Concerns\ResolvesApiSubjects;
use App\Http\Controllers\Api\Concerns\ResolvesTokenActor;
use App\Models\Project;
use App\Models\ThemeAsset;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;

/**
 * §8.14.11's asset upload at project scope (RM-19 D1-01).
 *
 * 🛑 **Every rule lives in {@see AssetIntake}**: the byte cap before parsing,
 * the content sniff, the re-encode or the SVG sanitiser, and the content
 * address over DocUp's own output. This controller adds the scope and nothing
 * else. The uploaded filename is never read: the operator's `label` names the
 * asset, because a filename is attacker-chosen text (§8.14.11).
 *
 * The response names the asset by its content hash, which is the value an
 * asset token takes in a theme revision.
 */
final class ThemeAssetController
{
    use ResolvesApiSubjects;
    use ResolvesTokenActor;

    /** A project's uploaded theme assets (§8.14.11). */
    public function index(Request $request, string $project): JsonResponse
    {
        $resolved = $this->locate(Project::class, $project);

        $assets = ThemeAsset::query()
            ->where('scope_type', CascadeLevel::Project->value)
            ->where('scope_id', $resolved->id)
            ->orderBy('id')
            ->get();

        return new JsonResponse([
            'data' => $assets->map(static fn (ThemeAsset $asset): array => Presenter::themeAsset($asset))->all(),
        ]);
    }

    /**
     * @throws TokenRefused 422 with §8.14.2's reason code
     */
    public function store(Request $request, string $project): JsonResponse
    {
        $resolved = $this->locate(Project::class, $project);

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

        $accepted = AssetIntake::make()->accept(
            bytes: $bytes,
            kind: $kind,
            label: (string) $validated['label'],
            scope: CascadeLevel::Project,
            scopeId: $resolved->id,
            organisationId: $resolved->organisation_id,
            actorId: $this->actor($request),
        );

        /*
         * 201 even when the bytes were already stored, with `deduplicated`
         * saying so: the request succeeded in leaving the asset stored, and
         * one success status keeps the published contract to one answer.
         * `removed` is what the sanitiser did not copy, so an operator learns
         * their SVG lost an `onload` rather than wondering why it changed.
         */
        return new JsonResponse([
            'data' => Presenter::themeAsset($accepted->asset, $accepted->removed, $accepted->deduplicated),
        ], 201);
    }
}
