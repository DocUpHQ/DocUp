<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Organisations\Concerns;

use App\Auth\Capability;
use App\Branding\ThemeScope;
use App\Models\Organisation;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * The organisation theme screen's gate, shared by its three controllers
 * (RM-660). `organisation.update`, as on API v3, and a 404 without it, so
 * the screen confirms nothing to someone who may not brand the organisation.
 */
trait BrandsOrganisation
{
    /**
     * The person, and the organisation's rung, or a 404.
     *
     * @return array{0: User, 1: Organisation, 2: ThemeScope}
     */
    private function brandable(Request $request): array
    {
        $user = $request->user();
        $organisation = $request->attributes->get('organisation');

        abort_unless(
            $user instanceof User
                && $organisation instanceof Organisation
                && $user->can(Capability::OrganisationUpdate->value, $organisation->id),
            404,
        );

        return [$user, $organisation, ThemeScope::organisation((string) $organisation->id)];
    }
}
