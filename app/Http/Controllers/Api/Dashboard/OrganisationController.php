<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api\Dashboard;

use App\Api\Presenter;
use App\Auth\Capability;
use App\Auth\Exceptions\RoleGrantRefused;
use App\Auth\InstallationOwners;
use App\Models\User;
use App\Organisations\OrganisationFounding;
use App\Organisations\OrganisationRefused;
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
 * So the floor is satisfied by this endpoint, and what §8.19.7's CLI
 * contributes is **the owner rather than the organisation**: `docup:install`
 * grants `installation_owner` to the account it creates, and that account
 * creates the organisation here. Everything **inside** a tenant — which is
 * everything a tenant's own automation needs — is reachable with a token.
 *
 * 🛑 {@see InstallationOwners} is the one place that writes and counts the
 * role, and the doctor fails without one: with nothing granting it, this
 * endpoint would be reachable by nobody on a fresh installation while
 * `docup:doctor` reported it healthy. A provisioning script with no
 * terminal uses `docup:organisations:create` instead.
 *
 * 🛑 No `tenant` middleware and no organisation in the path: there is no tenant
 * yet. {@see Organisations::create()} spans organisations explicitly, because
 * §8.2.1's root table carries no `organisation_id` to filter on.
 */
final class OrganisationController
{
    /** @param  OrganisationFounding  $founding  creates a tenant and seats its first administrator (§8.2.1) */
    public function __construct(private readonly OrganisationFounding $founding) {}

    /**
     * Create an organisation, with the creator as its first administrator (§8.2.1).
     *
     * @throws OrganisationRefused when the slug is unusable or taken
     * @throws RoleGrantRefused when the grant is refused
     */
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
        $user = $request->user();

        abort_unless(
            $user instanceof User && $user->can(Capability::InstallationOrganisationCreate->value) === true,
            403,
        );

        $validated = $request->validate([
            'slug' => ['required', 'string', 'max:64'],
            'name' => ['required', 'string', 'min:1', 'max:255'],
            'default_timezone' => ['sometimes', 'string', 'timezone'],
        ]);

        /*
         * 🛑 With its first administrator, the creator (RM-321). This endpoint
         * used to create the organisation alone, which left an owner who used
         * it holding an organisation nobody could enter: installation roles
         * do not reach inside a tenant (§12.1), and `docup:organisations:create`
         * was the only path that seated anyone.
         */
        $organisation = $this->founding->found(
            founder: $user,
            administrator: $user,
            slug: (string) $validated['slug'],
            name: (string) $validated['name'],
            defaultTimezone: (string) ($validated['default_timezone'] ?? 'UTC'),
        );

        /*
         * 🛑 {@see Presenter::organisation()} and not a local shape, which is
         * what this controller carried until §8.19.1's contract walk compared
         * the two: a private `present()` here answered four fields while every
         * other organisation response answered seven, so a client that read
         * `mfa_required` from the **creation** response saw nothing and a
         * client that re-fetched the same organisation saw the truth.
         *
         * §8.13.4 says the two MFA fields are misleading apart, and the
         * endpoint where an operator first meets a new organisation is exactly
         * where that mattered. One presenter per resource, one call site —
         * `ArchitectureTest::test_no_api_controller_builds_a_resource_body_by_hand`
         * is the tripwire, because this was invisible to every other test.
         */
        return new JsonResponse(['data' => Presenter::organisation($organisation)], 201);
    }
}
