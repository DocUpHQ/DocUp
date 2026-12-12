<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Api\Presenter;
use App\Branding\CascadeLevel;
use App\Branding\ThemeRevisions;
use App\Http\Controllers\Api\Concerns\ResolvesApiSubjects;
use App\Http\Controllers\Api\Concerns\ResolvesTokenActor;
use App\Models\Project;
use App\Support\Uuid;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Publish a project's draft theme revision, superseding the live one (§8.14.6;
 * Phase 42, RM-26).
 *
 * 🛑 §8.14.5's gate is in {@see ThemeRevisions::publish()}:
 * below 3:1 the publication is refused (422 `contrast_too_low`) unless the
 * operator overrides it **with a reason**, and the override is audited and
 * recorded on the row for as long as the revision is live.
 */
final class ThemeRevisionPublicationController
{
    use ResolvesApiSubjects;
    use ResolvesTokenActor;

    /** Publish the draft theme revision, superseding the live one (§8.14.6). */
    public function __invoke(Request $request, string $project, string $themeRevision): JsonResponse
    {
        $resolved = $this->locate(Project::class, $project);
        // Bound to this project's assets, as the dashboard binds it.
        $revisions = ThemeRevisions::make($resolved->organisation_id, $resolved->id);
        $id = Uuid::tryToBytes($themeRevision);
        $revision = $id === null ? null : $revisions->revisionAt(CascadeLevel::Project, $resolved->id, $id);

        if ($revision === null) {
            throw $this->notFound();
        }

        $validated = $request->validate([
            'override_contrast' => ['sometimes', 'boolean'],
            'reason' => ['sometimes', 'string', 'max:500'],
        ]);

        $published = $revisions->publish(
            revision: $revision,
            actorId: $this->actor($request),
            override: (bool) ($validated['override_contrast'] ?? false),
            reason: (string) ($validated['reason'] ?? ''),
        );

        return new JsonResponse(['data' => Presenter::themeRevision($published)]);
    }
}
