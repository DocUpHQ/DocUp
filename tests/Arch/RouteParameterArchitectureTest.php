<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Arch;

use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Tests\TestCase;

/**
 * 🛑 An action under `o/{organisation}/…` takes the slug before anything else.
 *
 * Laravel hands route parameters to a controller action by POSITION once the
 * request is injected, so an action that declares `Project $project` straight
 * after the request receives the organisation's slug there and fails with a
 * TypeError: a 500 that reads like a type mistake rather than a routing one.
 * `ProjectController` learned this in its own docblock. Both of §8.12.20's
 * break-glass actions still had it until Phase 40 (C-17), so no window had
 * ever been opened or closed over HTTP; their tests called the service and
 * never the route, which is how a broken emergency control went unnoticed.
 *
 * Asserted over every route rather than in each controller's tests, because
 * the failure needs no logic to be wrong: one missing parameter, on an action
 * nobody exercised through the router.
 */
final class RouteParameterArchitectureTest extends TestCase
{
    public function test_every_organisation_scoped_action_takes_the_slug_first(): void
    {
        $checked = 0;
        $offenders = [];

        foreach ($this->app->make(Router::class)->getRoutes()->getRoutes() as $route) {
            $names = $route->parameterNames();

            if (count($names) < 2 || $names[0] !== 'organisation') {
                continue;
            }

            $action = $route->getActionName();

            if (! str_contains($action, '@')) {
                continue;
            }

            [$class, $method] = explode('@', $action, 2);

            if (! method_exists($class, $method)) {
                $offenders[] = $action.' does not exist';

                continue;
            }

            $checked++;
            $first = $this->firstRouteParameter(new \ReflectionMethod($class, $method));
            $type = $first?->getType();

            if (! $type instanceof \ReflectionNamedType || $type->getName() !== 'string') {
                $offenders[] = implode('|', $route->methods()).' '.$route->uri().' -> '.$action
                    .' takes '.($first === null ? 'nothing' : $type.' $'.$first->getName()).' where the slug arrives';
            }
        }

        $this->assertGreaterThan(0, $checked, 'no organisation-scoped action with a second parameter was found, so nothing was checked');

        $this->assertSame(
            [],
            $offenders,
            "These actions receive the organisation slug in a parameter typed for something else:\n"
            .implode("\n", $offenders),
        );
    }

    /** The first parameter the router fills from the URI: the request is injected, not routed. */
    private function firstRouteParameter(\ReflectionMethod $method): ?\ReflectionParameter
    {
        foreach ($method->getParameters() as $parameter) {
            $type = $parameter->getType();

            if ($type instanceof \ReflectionNamedType
                && ! $type->isBuiltin()
                && is_a($type->getName(), Request::class, true)) {
                continue;
            }

            return $parameter;
        }

        return null;
    }
}
