<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Organisations\Concerns;

use App\Auth\Capability;
use App\Models\Domain;
use App\Models\Organisation;
use App\Models\User;
use App\Support\Uuid;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Who may see and change an organisation's domains, and which domain was
 * named (§8.10, §17 P48 D3; RM-320).
 *
 * Shared by the domains page and its DNS check, so both answer the same way
 * to the same wrong reference.
 */
trait ManagesOrganisationDomains
{
    /**
     * The person and the organisation, when the person holds `$needs` here.
     *
     * 🛑 §8.2.2: 404, not 403, so the page tells nobody that the
     * organisation's domains exist.
     *
     * @param  Request  $request  the signed-in request
     * @param  Capability  $needs  what the action needs, at organisation scope
     * @return array{0: User, 1: Organisation}
     *
     * @throws NotFoundHttpException when the person does not hold it
     */
    private function domainsHolder(Request $request, Capability $needs): array
    {
        $actor = $request->user();
        $organisation = $request->attributes->get('organisation');

        abort_unless(
            $actor instanceof User
                && $organisation instanceof Organisation
                && $actor->can($needs->value, $organisation->id) === true,
            404,
        );

        return [$actor, $organisation];
    }

    /**
     * One of the organisation's own domains, by its identifier.
     *
     * 🛑 The address DocUp gives a project is not the organisation's to
     * release or re-check: it is how a project is reached while its own
     * domain waits for DNS. It answers 404 here, as a domain elsewhere does.
     *
     * @param  string  $reference  the domain's identifier from the address
     *
     * @throws NotFoundHttpException when there is no such domain of the organisation's own
     */
    private function ownDomain(string $reference): Domain
    {
        $id = Uuid::tryToBytes($reference);

        $domain = $id === null ? null : Domain::query()
            ->whereKey($id)
            ->where('kind', '!=', 'default_subdomain')
            ->first();

        abort_unless($domain instanceof Domain, 404);

        return $domain;
    }
}
