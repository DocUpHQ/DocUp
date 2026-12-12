<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Projects;

use App\Auth\Providers\Bindings;
use App\Http\Controllers\Projects\Concerns\AuthorisesAccessConfiguration;
use App\Models\Project;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Run a binding's probe from the Access screen (§8.12.19's automated half;
 * Phase 42, RM-2). The verdict is recorded on the binding and shown with it.
 */
final class AccessBindingProbeController
{
    use AuthorisesAccessConfiguration;

    /** Probe a binding from the Access screen, and record the verdict on it (§8.12.19). */
    public function __invoke(Request $request, string $organisationSlug, Project $project, string $binding, Bindings $bindings): RedirectResponse
    {
        $this->authoriseAccess($request, $project);
        $row = $bindings->rowForProject($project, $binding) ?? abort(404);

        $result = $bindings->probe((string) $row->id);

        return back()->with('status', $result->passed ? 'binding-probe-passed' : 'binding-probe-failed');
    }
}
