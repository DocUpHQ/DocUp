<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Api\Presenter;
use App\Branding\CascadeLevel;
use App\Branding\ThemeDelivery;
use App\Branding\ThemeRevisions;
use App\Branding\ThemeTarget;
use App\Http\Controllers\Api\Concerns\ResolvesApiSubjects;
use App\Models\Project;
use App\Support\Uuid;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 🛑 §8.14.6's preview, on one version (RM-19 D1-01).
 *
 * > "Theme revisions MUST support **draft and preview before publish**."
 *
 * The answer is the `branding` object a reader of that version would receive
 * in `/_/addons` if the revision were live: the same delivery, the same
 * compile and a real stylesheet URL ({@see ThemeDelivery::previewOf()}), so a
 * preview cannot diverge from what publication will deliver. Every other rung
 * of §8.14.1's cascade stays as published, which is what makes it a preview of
 * THIS revision rather than of a hypothetical theme.
 *
 * Nothing a reader receives changes: the revision is not published, and the
 * content-addressed stylesheet it may write is unreachable from any payload
 * until it is.
 */
final class ThemeRevisionPreviewController
{
    use ResolvesApiSubjects;

    /** Preview a theme revision on one version before it is published (§8.14.6). */
    public function __invoke(Request $request, string $project, string $themeRevision): JsonResponse
    {
        $resolved = $this->locate(Project::class, $project);
        $id = Uuid::tryToBytes($themeRevision);
        $revision = $id === null
            ? null
            : ThemeRevisions::make($resolved->organisation_id, $resolved->id)
                ->revisionAt(CascadeLevel::Project, $resolved->id, $id);

        if ($revision === null) {
            throw $this->notFound();
        }

        $validated = $request->validate([
            'version' => ['sometimes', 'string', 'max:255'],
        ]);

        // A version of THIS project, by slug or id, or 404: the trait resolves
        // the pair so a slug can never reach another project's version.
        $version = isset($validated['version']) && is_string($validated['version'])
            ? $this->locateVersion($project, $validated['version'])
            : null;

        $delivered = ThemeDelivery::make(
            organisationId: $resolved->organisation_id,
            projectId: $resolved->id,
        )->previewOf(new ThemeTarget(
            organisationId: $resolved->organisation_id,
            projectId: $resolved->id,
            mountId: null,
            versionId: $version?->id,
        ), $revision);

        return new JsonResponse(['data' => Presenter::themePreview($revision, $version, $delivered)]);
    }
}
