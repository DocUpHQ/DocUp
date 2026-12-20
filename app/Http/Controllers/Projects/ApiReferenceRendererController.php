<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Projects;

use App\Auth\Capability;
use App\Models\Project;
use App\Models\User;
use App\Projects\ApiReferenceSettings;
use App\Support\Uuid;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * 🛑 §8.23.4's per-reference override on the dashboard, "keyed by component
 * and reference name". Gated as {@see ApiReferencesController} is, and
 * written through the same service as API v3's route, which audits it.
 */
final class ApiReferenceRendererController
{
    /** Set or clear one reference's renderer; an empty value inherits the project's. */
    public function __invoke(
        Request $request,
        string $organisationSlug,
        Project $project,
        string $component,
        string $reference,
        ApiReferenceSettings $settings,
    ): RedirectResponse {
        $actor = $request->user();
        abort_unless($actor instanceof User && $actor->can(Capability::ProjectUpdate->value, $project), 404);

        $componentId = Uuid::tryToBytes($component);

        // Only a reference the project actually serves can be set, so a
        // guessed component of another project's cannot be written.
        $known = $componentId === null ? [] : array_filter(
            $settings->references($project),
            static fn (array $row): bool => $row['component'] === Uuid::toText($componentId) && $row['name'] === $reference,
        );
        abort_if($componentId === null || $known === [], 404);

        $validated = $request->validate([
            'renderer' => ['nullable', 'string', Rule::in(ApiReferenceSettings::RENDERERS)],
        ]);

        $renderer = $validated['renderer'] ?? null;
        $settings->setOverride($project, $componentId, $reference, is_string($renderer) ? $renderer : null, $actor->id);

        return back();
    }
}
