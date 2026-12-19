<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Dashboard\OrganisationDirectory;
use App\Models\Organisation;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * RM-329: where signing in lands.
 *
 * The organisation the person last worked in, or the only one they have;
 * the list of organisations only when there is a real choice to make. The
 * list itself stays at `/dashboard`, which the organisation switcher's "All
 * organisations" opens, so the choice is always one click away.
 */
final readonly class DashboardLandingController
{
    /** @param  OrganisationDirectory  $directory  the organisations a person may open */
    public function __construct(private OrganisationDirectory $directory) {}

    /**
     * Redirect to the person's default organisation, or to the list.
     *
     * @throws HttpException when nobody is signed in (404)
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $user = $request->user();

        abort_unless($user instanceof User, 404);

        $slug = self::defaultFor($user, $this->directory->visibleTo($user));

        return $slug === null
            ? redirect()->route('dashboard')
            : redirect()->to('/o/'.rawurlencode($slug));
    }

    /**
     * The organisation to land in, from the ones the person can open now.
     *
     * 🛑 Only from that list: a remembered organisation whose role has since
     * been taken away must not be opened, so it is matched against what the
     * person can see today and never trusted on its own.
     *
     * @param  list<array{slug: string, name: string}>  $visible
     */
    private static function defaultFor(User $user, array $visible): ?string
    {
        $last = $user->last_organisation_id;

        if (is_string($last)) {
            $slug = Organisation::query()->whereKey($last)->value('slug');

            foreach ($visible as $organisation) {
                if ($organisation['slug'] === $slug) {
                    return $organisation['slug'];
                }
            }
        }

        return count($visible) === 1 ? $visible[0]['slug'] : null;
    }
}
