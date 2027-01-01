<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Api\Presenter;
use App\Auth\Providers\BindingRefused;
use App\Auth\Providers\Bindings;
use App\Auth\Providers\Federation\GroupMappings;
use App\Auth\Scope;
use App\Http\Controllers\Api\Concerns\ResolvesApiSubjects;
use App\Http\Controllers\Api\Concerns\ResolvesBindingRow;
use App\Http\Controllers\Api\Concerns\ResolvesTokenActor;
use App\Support\Uuid;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/**
 * §8.13.7's group mappings of a project's or an organisation's sign-in method
 * (RM-817), as `docup:auth:map-group` makes them.
 *
 * 🛑 Through {@see GroupMappings::map()} and {@see GroupMappings::unmap()}
 * only, so the rules live in one place: §8.12.5's refusal of a dashboard role
 * on a project-scoped method, a role's scope inside the method's own
 * organisation, and, since RM-817, a reader group counting in that one
 * organisation and no other. Each change is audited and moves the
 * authorisation epoch, so it takes effect from the next request.
 *
 * An installation-wide method is not reachable here: the binding routes
 * resolve a project's or an organisation's own methods, and an
 * installation-wide one is an installation owner's, from the command line.
 */
final class GroupMappingController
{
    use ResolvesApiSubjects;
    use ResolvesBindingRow;
    use ResolvesTokenActor;

    /**
     * @param  Bindings  $bindings  resolves the method the route names
     * @param  GroupMappings  $mappings  the only writer of `provider_group_mappings`
     */
    public function __construct(
        private readonly Bindings $bindings,
        private readonly GroupMappings $mappings,
    ) {}

    /** The method's mappings. */
    public function index(Request $request): JsonResponse
    {
        $binding = (string) $this->bindingRow($request)->id;

        return new JsonResponse(['data' => array_map(
            static fn (array $row): array => Presenter::groupMapping($binding, $row),
            $this->mappings->listFor($binding),
        )]);
    }

    /**
     * Map a provider group to a reader group, or to a dashboard role at a scope.
     *
     * @throws BindingRefused 422 `binding.*` when §8.12.5 or the organisation rule refuses it
     */
    public function store(Request $request): JsonResponse
    {
        $binding = (string) $this->bindingRow($request)->id;

        $validated = $request->validate([
            'provider_group' => ['required', 'string', 'max:255'],
            'reader_group' => ['required_without:role', 'prohibits:role', 'string', 'max:64'],
            'role' => ['required_without:reader_group', 'string', 'max:64'],
            'scope' => ['required_with:role', 'prohibits:reader_group', Rule::enum(Scope::class)],
            'scope_id' => ['nullable', 'uuid'],
        ]);

        $isRole = isset($validated['role']);
        $scopeId = isset($validated['scope_id']) ? Uuid::toBytes((string) $validated['scope_id']) : null;

        $id = $this->mappings->map(
            bindingId: $binding,
            providerGroup: (string) $validated['provider_group'],
            target: $isRole ? 'role' : 'group',
            targetValue: (string) ($isRole ? $validated['role'] : $validated['reader_group']),
            scope: $isRole ? Scope::from((string) $validated['scope']) : null,
            scopeId: $scopeId,
            actorId: $this->actor($request),
        );

        foreach ($this->mappings->listFor($binding) as $row) {
            if ($row['id'] === $id) {
                return new JsonResponse(['data' => Presenter::groupMapping($binding, $row)], 201);
            }
        }

        throw $this->notFound();
    }

    /** Remove one of the method's mappings; another method's is not found. */
    public function destroy(Request $request): Response
    {
        $binding = (string) $this->bindingRow($request)->id;
        // Read by name: the route's other parameters come first in a positional argument list.
        $mapping = $request->route('mapping');
        $id = is_string($mapping) ? Uuid::tryToBytes($mapping) : null;

        // 🛑 Only a mapping of the method the route names: an id from another is a 404, never a removal.
        if ($id === null || ! $this->mappings->belongsTo($id, $binding)) {
            throw $this->notFound();
        }

        $this->mappings->unmap($id, $this->actor($request));

        return new Response('', 204);
    }
}
