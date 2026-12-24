<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Installation;

use App\Branding\CredentialPageBranding;
use App\Branding\ThemeScope;
use App\Http\Controllers\Concerns\ServesThemeScreen;
use App\Http\Controllers\Installation\Concerns\BrandsInstallation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Response;

/**
 * 🛑 §8.14.1's installation rung, on the dashboard (RM-660): the theme every
 * organisation and project starts from, and the only branding a page that
 * takes a credential shows (§8.14.12, {@see CredentialPageBranding}).
 *
 * Without it the sign-in pages could only ever show DocUp's own defaults.
 * The screen is {@see ServesThemeScreen}, the project theme screen's own.
 */
final class InstallationThemeController
{
    use BrandsInstallation;
    use ServesThemeScreen;

    /** The screen, with a preview when `?preview=<revision>` names one. */
    public function show(Request $request): Response
    {
        $this->installationAdmin($request);

        return $this->themeScreen($request, ThemeScope::installation(), 'Installation/Theme', []);
    }

    /** Save a draft from the editor's JSON, then show its preview. */
    public function store(Request $request): RedirectResponse
    {
        $user = $this->installationAdmin($request);

        return $this->themeDraft($request, ThemeScope::installation(), $user, route('dashboard.installation.theme'));
    }
}
