<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Organisations;

use App\Branding\ThemeLocks;
use App\Http\Controllers\Concerns\ServesThemeScreen;
use App\Http\Controllers\Organisations\Concerns\BrandsOrganisation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Response;

/**
 * 🛑 §8.14.1's organisation rung, on the dashboard (RM-660): the colours,
 * logo and locks every project in the organisation inherits.
 *
 * The screen is {@see ServesThemeScreen}, the project theme screen's own, so
 * a draft is validated, a publish refused below 3:1 and an upload re-encoded
 * exactly as there. A lock published here binds every project beneath it, at
 * write time and when the theme is resolved ({@see ThemeLocks}).
 */
final class OrganisationThemeController
{
    use BrandsOrganisation;
    use ServesThemeScreen;

    /**
     * The screen, with a preview when `?preview=<revision>` names one.
     *
     * @param  string  $organisationSlug  bound by ResolveOrganisation
     */
    public function show(Request $request, string $organisationSlug): Response
    {
        [, $organisation, $scope] = $this->brandable($request);

        return $this->themeScreen($request, $scope, 'Organisations/Theme', [
            'organisation' => ['slug' => (string) $organisation->slug, 'name' => (string) $organisation->name],
        ]);
    }

    /**
     * Save a draft from the editor's JSON, then show its preview.
     *
     * @param  string  $organisationSlug  bound by ResolveOrganisation
     */
    public function store(Request $request, string $organisationSlug): RedirectResponse
    {
        [$user, $organisation, $scope] = $this->brandable($request);

        // Back by the route table, never by the request's own URL.
        return $this->themeDraft($request, $scope, $user, route('organisations.theme', ['organisation' => (string) $organisation->slug]));
    }
}
