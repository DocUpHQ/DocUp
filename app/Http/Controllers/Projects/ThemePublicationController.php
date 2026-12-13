<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Projects;

use App\Branding\ThemeRevisions;
use App\Branding\TokenRefused;
use App\Http\Controllers\Projects\Concerns\ResolvesThemeSubjects;
use App\Models\Project;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * 🛑 The theme screen's publish (Phase 43, RM-19 D1-01): §8.14.6's
 * publication, with §8.14.5's override when it is asked for.
 *
 * The refusal below 3:1 and the audit of an override are
 * {@see ThemeRevisions::publish()}'s, the same call API v3's
 * publish makes, so the dashboard cannot publish what the API would refuse.
 */
final class ThemePublicationController
{
    use ResolvesThemeSubjects;

    /**
     * @param  string  $organisationSlug  bound by ResolveOrganisation
     */
    public function __invoke(Request $request, string $organisationSlug, Project $project, string $revision): RedirectResponse
    {
        $actor = $this->authorise($request, $project);
        $revisions = $this->revisionsFor($project);
        $found = $this->revisionOf($revisions, $project, $revision);

        $validated = $request->validate([
            'override_contrast' => ['sometimes', 'boolean'],
            // §8.14.5: "an override with no reason is not an override".
            'reason' => ['required_if_accepted:override_contrast', 'nullable', 'string', 'max:500'],
        ]);

        try {
            $revisions->publish(
                revision: $found,
                actorId: $actor->id,
                override: (bool) ($validated['override_contrast'] ?? false),
                reason: (string) ($validated['reason'] ?? ''),
            );
        } catch (TokenRefused $refused) {
            return back()->withErrors(['publish' => $refused->identifier().': '.$refused->userMessage()]);
        }

        return back()->with('status', (string) __('dashboard.theme.published', ['number' => $found->revision_number]));
    }
}
