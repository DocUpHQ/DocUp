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
 * The organisation theme screen's publish (RM-660), with §8.14.5's
 * override when it is asked for, through the call every surface makes.
 */
final class OrganisationThemePublicationController
{
    use BrandsOrganisation;
    use ServesThemeScreen;

    /**
     * @param  string  $organisationSlug  bound by ResolveOrganisation
     * @param  string  $revision  a revision of this organisation's rung, or 404
     */
    public function __invoke(Request $request, string $organisationSlug, string $revision): RedirectResponse
    {
        [$user, , $scope] = $this->brandable($request);

        return $this->themePublish($request, $scope, $user, $revision);
    }
}
