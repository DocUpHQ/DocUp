<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Organisations;

use App\Http\Controllers\Concerns\ServesThemeScreen;
use App\Http\Controllers\Organisations\Concerns\BrandsOrganisation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The organisation theme screen's upload (RM-660): §8.14.11's intake, at
 * the organisation's rung, so every project in it may name the asset.
 */
final class OrganisationThemeAssetUploadController
{
    use BrandsOrganisation;
    use ServesThemeScreen;

    /**
     * @param  string  $organisationSlug  bound by ResolveOrganisation
     */
    public function __invoke(Request $request, string $organisationSlug): RedirectResponse
    {
        [$user, , $scope] = $this->brandable($request);

        return $this->themeUpload($request, $scope, $user);
    }
}
