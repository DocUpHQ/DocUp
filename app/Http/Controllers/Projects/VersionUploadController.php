<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Projects;

use App\Artifacts\Exceptions\IngestRejected;
use App\Artifacts\IngestCaps;
use App\Artifacts\Publisher;
use App\Auth\Capability;
use App\Composition\CompositionRefused;
use App\Http\Controllers\Projects\Concerns\ResolvesProjectSubjects;
use App\Models\Project;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

/**
 * Uploading a built site to a version from the dashboard (§8.19.6, §17 P48
 * D2; RM-319).
 *
 * 🛑 §8.19.6's one path. The archive goes to {@see Publisher::publishUpload()},
 * the call the API's upload route and the build runner make, so §8.8.2's
 * validation, §8.8.10's quota and §8.8.4's compare-and-swap are the same for
 * a file somebody picked in a browser as for one a pipeline sent. This class
 * validates nothing about the archive's contents: a second check here would
 * be a second answer.
 *
 * `project.version.publish`, as the API's route asks, and not
 * `project.update`: §12.2 lets a person publish to a version without being
 * able to reconfigure the project.
 */
final class VersionUploadController
{
    use ResolvesProjectSubjects;

    /** @param  Publisher  $publisher  publication (§8.8.4) */
    public function __construct(private readonly Publisher $publisher) {}

    /**
     * Take the archive, publish it, and say what happened.
     *
     * 🛑 A build that lost the compare-and-swap is not an error (§8.8.4): its
     * artifacts are stored and it is in the build list. The page says it was
     * not published, in a notice, and does not mark the form as failed.
     *
     * @throws ValidationException when the archive is refused, carrying the
     *                             identifier the API would have answered
     */
    public function __invoke(Request $request, string $organisationSlug, Project $project, string $version): RedirectResponse
    {
        $actor = $this->authorised($request, $project, Capability::ProjectVersionPublish);
        $resolved = $this->versionOf($project, $version);

        // Against the archive ceiling, as the API's route does (§8.19.6).
        $request->validate([
            'archive' => ['required', 'file', 'max:'.(int) ceil(IngestCaps::fromConfig()->archiveBytes / 1024)],
        ]);

        $upload = $request->file('archive');
        $path = $upload instanceof UploadedFile ? $upload->getRealPath() : false;

        if ($path === false) {
            throw ValidationException::withMessages(['archive' => (string) __('dashboard.versions.upload_unreadable')]);
        }

        try {
            $outcome = $this->publisher->publishUpload($resolved, $path, $actor->id);
        } catch (IngestRejected|CompositionRefused $refused) {
            throw ValidationException::withMessages(['archive' => $refused->getMessage()]);
        }

        $message = match (true) {
            $outcome->published => 'dashboard.versions.upload_published',
            $outcome->awaitingApproval => 'dashboard.versions.upload_awaiting_approval',
            default => 'dashboard.versions.upload_stored',
        };

        return back()->with('status', (string) __($message, ['version' => $resolved->slug]));
    }
}
