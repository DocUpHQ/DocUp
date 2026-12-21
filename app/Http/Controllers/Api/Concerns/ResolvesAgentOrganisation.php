<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api\Concerns;

use App\Models\Organisation;
use App\Support\Uuid;
use Illuminate\Http\Request;

/** The token's organisation, for the AI agent endpoints (§8.24.13). */
trait ResolvesAgentOrganisation
{
    use ResolvesTokenActor;

    private function organisationOf(Request $request): Organisation
    {
        $organisation = Organisation::query()->whereKey($this->organisationFromToken($request))->first();
        abort_unless($organisation instanceof Organisation, 404);

        return $organisation;
    }

    /** A route's identifier as raw bytes, or a 404. */
    private function key(string $id): string
    {
        return Uuid::tryToBytes($id) ?? abort(404);
    }
}
