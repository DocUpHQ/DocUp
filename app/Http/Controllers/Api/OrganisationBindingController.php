<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Api\Presenter;
use App\Auth\Providers\Bindings;
use App\Http\Controllers\Api\Concerns\ResolvesApiSubjects;
use App\Http\Controllers\Api\Concerns\ResolvesBindingRow;
use App\Http\Controllers\Api\Concerns\ResolvesTokenActor;
use App\Support\Uuid;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The token's organisation's own authentication bindings (§8.12.3, RM-372).
 *
 * §8.12.3 scopes a binding at installation, organisation or project level, and
 * every path that created one said `project`, so an organisation could not
 * sign its readers in to all of its projects with one identity provider. These
 * routes are the project family's (`ProjectBindingController`) at organisation
 * scope, and the probe, transition, secrets and test-login routes are shared
 * through {@see ResolvesBindingRow}.
 *
 * 🛑 Writes need `organisation.update`: an organisation-wide binding decides
 * who can sign in to every project the organisation has. Installation-scoped
 * bindings are not reachable here at all, because no token may hold an
 * installation-administrative capability (§8.13.6); `docup:auth:create
 * --scope=installation` creates them.
 */
final class OrganisationBindingController
{
    use ResolvesApiSubjects;
    use ResolvesBindingRow;
    use ResolvesTokenActor;

    /** @param  Bindings  $bindings  the one writer of `auth_provider_bindings` */
    public function __construct(private readonly Bindings $bindings) {}

    /** The organisation's own bindings, oldest first. */
    public function index(Request $request): JsonResponse
    {
        return new JsonResponse([
            'data' => array_map(
                static fn (\stdClass $row): array => Presenter::binding($row),
                $this->bindings->rowsForOrganisation($this->organisationFromToken($request)),
            ),
        ]);
    }

    /** Create an organisation-wide binding, in draft. */
    public function store(Request $request): JsonResponse
    {
        $organisation = $this->organisationFromToken($request);

        $validated = $request->validate([
            'type' => ['required', 'string', 'max:64'],
            'name' => ['required', 'string', 'max:120'],
            'config' => ['sometimes', 'array'],
            'secrets' => ['sometimes', 'array'],
            'secrets.*' => ['string'],
        ]);

        $id = $this->bindings->create(
            scopeType: 'organisation',
            scopeId: $organisation,
            type: (string) $validated['type'],
            name: (string) $validated['name'],
            config: $validated['config'] ?? [],
            secrets: $validated['secrets'] ?? [],
            organisationId: $organisation,
            actorId: $this->actor($request),
        );

        $row = $this->bindings->rowForOrganisation($organisation, Uuid::toText($id)) ?? throw $this->notFound();

        return new JsonResponse(['data' => Presenter::binding($row)], 201);
    }

    /** One of the organisation's own bindings. */
    public function show(Request $request): JsonResponse
    {
        return new JsonResponse(['data' => Presenter::binding($this->bindingRow($request))]);
    }

    /** Delete one of the organisation's own bindings. */
    public function destroy(Request $request): JsonResponse
    {
        $this->bindings->delete((string) $this->bindingRow($request)->id, $this->actor($request));

        return new JsonResponse(null, 204);
    }
}
