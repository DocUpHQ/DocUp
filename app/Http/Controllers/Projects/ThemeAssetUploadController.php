<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Projects;

use App\Branding\Assets\AssetIntake;
use App\Branding\Assets\AssetKind;
use App\Branding\CascadeLevel;
use App\Branding\TokenRefused;
use App\Http\Controllers\Projects\Concerns\ResolvesThemeSubjects;
use App\Models\Project;
use App\Support\Uuid;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;

/**
 * 🛑 The theme screen's upload (RM-19 D1-01): §8.14.11's intake.
 *
 * Through {@see AssetIntake::accept()} and nothing else, as API v3's upload
 * is, so an upload is sniffed, re-encoded or sanitised, and stored by content
 * hash on both surfaces alike. The file's own name is never read.
 */
final class ThemeAssetUploadController
{
    use ResolvesThemeSubjects;

    /**
     * @param  string  $organisationSlug  bound by ResolveOrganisation
     */
    public function __invoke(Request $request, string $organisationSlug, Project $project): RedirectResponse
    {
        $actor = $this->authorise($request, $project);

        $validated = $request->validate([
            'file' => ['required', 'file'],
            'kind' => ['required', 'string', Rule::enum(AssetKind::class)],
            'label' => ['required', 'string', 'min:1', 'max:120'],
        ]);

        $file = $validated['file'];
        $kind = AssetKind::from((string) $validated['kind']);

        try {
            // Measured before it is read: PHP takes a 1 GB body (RM-380).
            if ($file instanceof UploadedFile) {
                AssetIntake::assertWithinCap($kind, (int) $file->getSize());
            }

            $bytes = $file instanceof UploadedFile ? $file->get() : false;

            if (! is_string($bytes)) {
                return back()->withErrors(['file' => (string) __('dashboard.theme.unreadable')]);
            }

            $accepted = AssetIntake::make()->accept(
                bytes: $bytes,
                kind: $kind,
                label: (string) $validated['label'],
                scope: CascadeLevel::Project,
                scopeId: $project->id,
                organisationId: $project->organisation_id,
                actorId: $actor->id,
            );
        } catch (TokenRefused $refused) {
            return back()->withErrors(['file' => $refused->identifier().': '.$refused->userMessage()]);
        }

        /*
         * 🛑 The value a token takes is the asset's id, and `asset:<id>` in a
         * font stack (RM-659, §8.14.7). The page said to use the content hash,
         * which the grammar refuses, and showed the id nowhere.
         */
        $id = Uuid::toText($accepted->asset->id);

        return back()->with('status', (string) __('dashboard.theme.uploaded', [
            'value' => $kind === AssetKind::Font ? 'asset:'.$id : $id,
        ]));
    }
}
