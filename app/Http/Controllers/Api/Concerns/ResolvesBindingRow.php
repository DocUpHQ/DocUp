<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api\Concerns;

use App\Auth\Providers\Bindings;
use App\Models\Project;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;

/**
 * The binding a lifecycle route names, in the scope its path names (RM-372).
 *
 * The probe, transition, secrets and test-login routes serve two families:
 * `projects/{project}/bindings/{binding}/…` for a project's own bindings and
 * `organisation/bindings/{binding}/…` for the bindings of the token's
 * organisation. One lookup, so the two cannot disagree about what a binding id
 * reaches.
 *
 * 🛑 A binding is found **only inside the scope the path names**: a project's
 * route never reaches an organisation-wide binding, and the organisation's
 * route only the bindings of the organisation the token belongs to. Anything
 * else is 404, as if it did not exist (§8.2.2).
 *
 * The class using it also uses {@see ResolvesApiSubjects} and
 * {@see ResolvesTokenActor}, and holds `$bindings`.
 *
 * @property-read Bindings $bindings
 */
trait ResolvesBindingRow
{
    /**
     * The binding the route names, in the route's scope.
     *
     * @throws HttpResponseException 404 when the scope does not hold it
     */
    private function bindingRow(Request $request): \stdClass
    {
        $binding = $request->route('binding');
        $project = $request->route('project');
        $reference = is_string($binding) ? $binding : '';

        $row = is_string($project)
            ? $this->bindings->rowForProject($this->locate(Project::class, $project), $reference)
            : $this->bindings->rowForOrganisation($this->organisationFromToken($request), $reference);

        return $row ?? throw $this->notFound();
    }
}
