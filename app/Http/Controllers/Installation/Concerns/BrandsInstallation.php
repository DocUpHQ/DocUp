<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Installation\Concerns;

use App\Auth\Capability;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * The installation theme screen's gate (RM-660): `installation.settings.update`,
 * or a 404. Session only, because §8.13.6 forbids a bearer token holding an
 * installation-administrative capability; that is why this rung has no API.
 */
trait BrandsInstallation
{
    /** The installation administrator making the request, or a 404 for anyone else. */
    private function installationAdmin(Request $request): User
    {
        $user = $request->user();

        abort_unless($user instanceof User && $user->can(Capability::InstallationSettingsUpdate->value), 404);

        return $user;
    }
}
