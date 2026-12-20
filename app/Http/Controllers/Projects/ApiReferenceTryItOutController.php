<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Projects;

use App\Auth\Capability;
use App\Models\Project;
use App\Models\User;
use App\Projects\ApiReferenceSettings;
use App\Projects\TryItOutOrigins;
use App\Support\Uuid;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * 🛑 §8.23.7's "Try it out" allowlist on the dashboard, through the same
 * service and validation as API v3's route. Gated on `project.update`, like
 * the renderer, and a refused origin comes back as the page's error.
 */
final class ApiReferenceTryItOutController
{
    /** Replace one reference's allowlist; an empty list turns "Try it out" off. */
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
        $known = $componentId === null ? [] : array_filter(
            $settings->references($project),
            static fn (array $row): bool => $row['component'] === Uuid::toText($componentId) && $row['name'] === $reference,
        );
        abort_if($componentId === null || $known === [], 404);

        $validated = $request->validate([
            'origins' => ['present', 'array', 'max:'.TryItOutOrigins::MAX],
            'origins.*' => ['string', 'max:300'],
        ]);

        try {
            $settings->setTryItOut($project, $componentId, $reference, array_values((array) $validated['origins']), $actor->id);
        } catch (\InvalidArgumentException $refused) {
            return back()->withErrors(['origins' => $refused->getMessage()]);
        }

        return back();
    }
}
