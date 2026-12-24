<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Installation;

use App\Branding\ThemeScope;
use App\Http\Controllers\Concerns\ServesThemeScreen;
use App\Http\Controllers\Installation\Concerns\BrandsInstallation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The installation theme screen's upload (RM-660): §8.14.11's intake at the
 * installation's rung, the only assets a sign-in page may show (§8.14.12).
 */
final class InstallationThemeAssetUploadController
{
    use BrandsInstallation;
    use ServesThemeScreen;

    /** Store one upload at the installation's rung, or say why it was refused. */
    public function __invoke(Request $request): RedirectResponse
    {
        $user = $this->installationAdmin($request);

        return $this->themeUpload($request, ThemeScope::installation(), $user);
    }
}
