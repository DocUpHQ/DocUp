<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Projects;

use App\Http\Controllers\Projects\Concerns\AuthorisesAccessConfiguration;
use App\Models\Project;
use App\Readers\ReaderSessions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Sign every reader of a project out, from the Access screen (§8.12.15,
 * RM-373).
 *
 * For an operator who learns that a private project leaked: every reader
 * session on it ends at once, through the API's own
 * {@see ReaderSessions::revokeProject()}, audited as
 * `reader.session.revoked_all`. Readers may sign in again, so the page puts
 * this beside the bindings and the reader policy that decide whether they can.
 */
final class AccessReaderSessionsController
{
    use AuthorisesAccessConfiguration;

    /** End every reader session on the project. */
    public function __invoke(Request $request, string $organisationSlug, Project $project, ReaderSessions $sessions): RedirectResponse
    {
        $actor = $this->authoriseAccess($request, $project);

        $sessions->revokeProject($project, 'operator_revoke', $actor->id);

        return back()->with('status', 'readers-signed-out');
    }
}
