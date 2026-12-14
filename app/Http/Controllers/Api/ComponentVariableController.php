<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Api\Presenter;
use App\Builds\ComponentVariables;
use App\Http\Controllers\Api\Concerns\ResolvesApiSubjects;
use App\Http\Controllers\Api\Concerns\ResolvesTokenActor;
use App\Models\Component;
use App\Models\ComponentVariable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * §8.5.25's build environment variables (§8.19.1).
 *
 * 🛑 **A secret's value is never in a response, including the response to the
 * request that set it.** §8.5.25 says "never returned by any API or UI", and
 * {@see Presenter::componentVariable()} is where that is implemented — there is
 * no `?reveal=1`, no write-echo and no "confirm what you typed". The caller
 * already has the value; everybody else asking for it is the case the
 * requirement is about.
 *
 * 🛑 **`PUT`, not `POST`.** The resource is identified by `(component, name)`,
 * so setting it twice with the same body has to be the same as setting it once
 * — a CI step that re-applies a component's configuration on every run is the
 * normal use, and `POST` would have made that a growing pile of rows or a
 * 409 nobody can act on.
 */
final class ComponentVariableController
{
    use ResolvesApiSubjects;
    use ResolvesTokenActor;

    /** @param  ComponentVariables  $variables  the write path for component variables (§8.5.25) */
    public function __construct(private readonly ComponentVariables $variables) {}

    /** A component's build variables. A secret's value is never shown (§8.5.25). */
    public function index(Request $request, string $component): JsonResponse
    {
        $resolved = $this->locate(Component::class, $component);

        /** @var list<ComponentVariable> $variables */
        $variables = array_values(
            ComponentVariable::query()
                ->where('component_id', $resolved->id)
                ->orderBy('name')
                ->get()
                ->all(),
        );

        return new JsonResponse([
            'data' => array_map(
                static fn (ComponentVariable $v): array => Presenter::componentVariable($v),
                $variables,
            ),
            // The service's own reader, not a second read of the same
            // configuration keys: see `ComponentVariables::limits()`.
            'limits' => ComponentVariables::limits(),
        ]);
    }

    /** Set a component's build variable, creating it when it is new (§8.5.25). */
    public function update(Request $request, string $component, string $name): JsonResponse
    {
        $validated = $request->validate([
            /*
             * Nullable rather than required: §8.5.25's `public` flag can be
             * re-asserted without re-sending the value, and
             * {@see ComponentVariables::set()} refuses the one case where that
             * would declassify a secret.
             */
            'value' => ['sometimes', 'nullable', 'string'],
            'public' => ['required', 'boolean'],
        ]);

        $variable = $this->variables->set(
            component: $this->locate(Component::class, $component),
            name: $name,
            value: array_key_exists('value', $validated) && $validated['value'] !== null
                ? (string) $validated['value']
                : null,
            isPublic: (bool) $validated['public'],
            actorId: $this->actor($request),
        );

        return new JsonResponse(['data' => Presenter::componentVariable($variable)]);
    }

    /** Delete one of a component's build variables (§8.5.25). */
    public function destroy(Request $request, string $component, string $name): JsonResponse
    {
        $resolved = $this->locate(Component::class, $component);

        $variable = ComponentVariable::query()
            ->where('component_id', $resolved->id)
            ->where('name', $name)
            ->first();

        if (! $variable instanceof ComponentVariable) {
            throw $this->notFound();
        }

        $this->variables->forget($variable, $this->actor($request));

        return new JsonResponse(null, 204);
    }
}
