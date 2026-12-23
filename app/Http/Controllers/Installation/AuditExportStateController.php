<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Installation;

use App\Audit\AuditExports;
use App\Auth\Capability;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The held audit exports alone, for the export page to poll while one is
 * written (§8.22.1, RM-336).
 *
 * 🛑 Outside §8.13.5's five-minute step-up, unlike the page and the
 * download. Polling the page sent the poll to the password prompt when the
 * five minutes ran out, and it replaced the page somebody was reading
 * (RM-785, B39-13). This shows only what the page already showed, to the
 * same holder, and changes nothing; anyone else gets the page's 404.
 */
final class AuditExportStateController extends Controller
{
    /** @param  AuditExports  $exports  the exports held for download */
    public function __construct(private readonly AuditExports $exports) {}

    /** The held exports and their states. */
    public function __invoke(Request $request): JsonResponse
    {
        $user = $request->user();

        abort_unless($user instanceof User && $user->can(Capability::InstallationAuditExport->value), 404);

        return new JsonResponse(['exports' => $this->exports->held()], 200, ['Cache-Control' => 'no-store, private']);
    }
}
