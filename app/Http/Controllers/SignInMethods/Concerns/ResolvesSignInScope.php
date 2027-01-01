<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\SignInMethods\Concerns;

use App\Auth\Capability;
use App\Auth\Providers\Bindings;
use App\Models\Organisation;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * Which scope a sign-in method request is for, and whether its person may act
 * there (RM-411). Decided by the route the request came in on: an
 * organisation route carries the organisation `ResolveOrganisation` found,
 * the installation's carries none. Nothing the request sends can choose.
 *
 * Expects `$this->bindings` (a {@see Bindings}).
 */
trait ResolvesSignInScope
{
    /**
     * The scope this request is for, from its route, and who may act at it.
     *
     * @param  bool  $write  whether the request changes anything; reading and writing share the capability
     * @return array{0: 'installation'|'organisation', 1: Organisation|null, 2: User}
     */
    private function scope(Request $request, bool $write = false): array
    {
        $user = $request->user();
        $organisation = $request->attributes->get('organisation');

        if ($organisation instanceof Organisation) {
            abort_unless($user instanceof User && $user->can(Capability::OrganisationUpdate->value, $organisation->id), 404);

            return ['organisation', $organisation, $user];
        }

        abort_unless($user instanceof User && $user->can(Capability::InstallationIdpManage->value), 404);

        return ['installation', null, $user];
    }

    /** The method the route names, at this scope only; another scope's is not found. */
    private function row(Request $request): \stdClass
    {
        $binding = $request->route('binding');
        $reference = is_string($binding) ? $binding : '';
        $organisation = $request->attributes->get('organisation');

        $row = $organisation instanceof Organisation
            ? $this->bindings->rowForOrganisation((string) $organisation->id, $reference)
            : $this->bindings->rowForInstallation($reference);

        return $row ?? abort(404);
    }

    /** The page's own address, which is also where a test login returns. */
    private function base(?Organisation $organisation): string
    {
        return $organisation === null
            ? route('dashboard.installation.sign-in-methods', absolute: false)
            : route('organisations.sign-in-methods', ['organisation' => (string) $organisation->slug], absolute: false);
    }
}
