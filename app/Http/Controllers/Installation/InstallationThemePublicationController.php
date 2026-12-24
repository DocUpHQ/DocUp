<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Installation;

use App\Branding\ResolvedFrameAncestors;
use App\Branding\ThemeScope;
use App\Http\Controllers\Concerns\ServesThemeScreen;
use App\Http\Controllers\Installation\Concerns\BrandsInstallation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The installation theme screen's publish (RM-660). Publishing here
 * reconciles `frame-ancestors` for every project on the installation
 * ({@see ResolvedFrameAncestors}), in the request.
 */
final class InstallationThemePublicationController
{
    use BrandsInstallation;
    use ServesThemeScreen;

    /** @param  string  $revision  a revision of the installation's rung, or 404 */
    public function __invoke(Request $request, string $revision): RedirectResponse
    {
        $user = $this->installationAdmin($request);

        return $this->themePublish($request, ThemeScope::installation(), $user, $revision);
    }
}
