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
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Run a binding's probe now (§8.12.19's first half) and answer the binding
 * with its verdict.
 *
 * One action, so one controller (RM-2, RM-26), as the resource
 * verbs leave no name for it ({@see ProjectBindingController} has the rest).
 *
 * RM-372: for a project's binding at `projects/{project}/bindings/…` and for
 * the organisation's own at `organisation/bindings/…`, each found only in the
 * scope its path names ({@see ResolvesBindingRow}).
 */
final class BindingProbeController
{
    use ResolvesApiSubjects;
    use ResolvesBindingRow;
    use ResolvesTokenActor;

    /** @param  Bindings  $bindings  the project's authentication bindings */
    public function __construct(private readonly Bindings $bindings) {}

    /** Probe the binding now, and answer it with the verdict (§8.12.19). */
    public function __invoke(Request $request): JsonResponse
    {
        $row = $this->bindingRow($request);

        $this->bindings->probe((string) $row->id);

        return new JsonResponse(['data' => Presenter::binding($this->bindingRow($request))]);
    }
}
