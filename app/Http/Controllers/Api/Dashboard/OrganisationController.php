<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api\Dashboard;

use App\Auth\Capability;
use App\Models\Organisation;
use App\Organisations\Organisations;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Creating an organisation — the one §8.19.1 resource a bearer token cannot
 * reach.
 *
 * 🛑 **Session-authenticated on purpose, and it is the reason Phase 33's exit
 * criterion is amended rather than met as written.** The criterion asks that
 * "a script creates an organisation … using **only** the API", and
 * `installation.organisation.create` is installation-scope administrative
 * capability, which §8.13.6 forbids any token from holding — "validated at
 * mint", with the reason that such a credential only has to leak once to hand
 * over the whole installation. Reclassifying the capability to make the
 * criterion pass would be lowering a gate to make a phase pass, which rule 4
 * of CLAUDE.md names outright.
 *
 * So the floor is satisfied by the two credentials that may hold it: this
 * endpoint, for the dashboard, and §8.19.7's CLI, for a provisioning script on
 * the host. Everything **inside** a tenant — which is everything a tenant's
 * own automation needs — is reachable with a token.
 *
 * 🛑 No `tenant` middleware and no organisation in the path: there is no tenant
 * yet. {@see Organisations::create()} spans organisations explicitly, because
 * §8.2.1's root table carries no `organisation_id` to filter on.
 */
final class OrganisationController
{
    public function __construct(private readonly Organisations $organisations) {}

    /** Create an organisation (§8.2.1). */
    public function store(Request $request): JsonResponse
    {
        /*
         * 🛑 The installation capability, asked of the live session rather than
         * of a token. `Gate` is §8.13.1's "exposed only through the framework
         * gate and policy layer", and the check is `abort_unless(..., 403)`
         * rather than 404: §8.2.2's "404, never 403" is about concealing
         * whether another tenant's row exists, and there is no row here to
         * conceal — answering 404 would tell an administrator that the
         * endpoint does not exist.
         */
        abort_unless(
            $request->user()?->can(Capability::InstallationOrganisationCreate->value) === true,
            403,
        );

        $validated = $request->validate([
            'slug' => ['required', 'string', 'max:64'],
            'name' => ['required', 'string', 'min:1', 'max:255'],
            'default_timezone' => ['sometimes', 'string', 'timezone'],
        ]);

        $organisation = $this->organisations->create(
            slug: (string) $validated['slug'],
            name: (string) $validated['name'],
            defaultTimezone: (string) ($validated['default_timezone'] ?? 'UTC'),
            actorId: $request->user()->id,
        );

        return new JsonResponse(['data' => $this->present($organisation)], 201);
    }

    /** @return array<string, mixed> */
    private function present(Organisation $organisation): array
    {
        return [
            'id' => $organisation->uuid,
            'name' => $organisation->name,
            'slug' => $organisation->slug,
            'default_timezone' => $organisation->default_timezone,
            'created_at' => $organisation->created_at?->toJSON(),
        ];
    }
}
