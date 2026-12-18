<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Organisations\Concerns;

use App\Auth\Capability;
use App\Models\Organisation;
use App\Models\User;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Who may see and change an organisation's members, roles and invitations
 * (§8.2.3, §8.2.4, §12.1; §17 P48 D3, RM-320).
 *
 * Shared by the members page and its two forms, so all three answer the
 * same way to somebody who may not.
 */
trait ManagesMembers
{
    /**
     * The person and the organisation, when the person holds `$needs` here.
     *
     * 🛑 §8.2.2: 404, not 403, so the page tells nobody the organisation's
     * people exist.
     *
     * @param  Request  $request  the signed-in request
     * @param  Capability  $needs  what the action needs, at organisation scope
     * @return array{0: User, 1: Organisation}
     *
     * @throws NotFoundHttpException when the person does not hold it
     */
    private function membersHolder(Request $request, Capability $needs): array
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
}
