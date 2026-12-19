<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Installation;

use App\Auth\Capability;
use App\Console\Doctor\Doctor;
use App\Dashboard\HealthExplanations;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * §8.1.9's checks in the dashboard, for the installation's owner (§8.1.9, RM-321).
 *
 * 🛑 **The same checks as `docup:doctor`, run the same way.** {@see Doctor}
 * holds the one list, so the page and the command the operator guide names
 * cannot disagree about whether the installation is healthy.
 *
 * - **Who:** `installation.settings.update`, the owner's capability. A finding
 *   names what is misconfigured and how to fix it, which is for the person who
 *   can fix it.
 * - **Run on every visit.** The whole run takes well under a second, and a
 *   cached answer would show a problem as fixed, or as still there, after it
 *   changed. The route is throttled so a page left reloading cannot make it a
 *   load on the database.
 * - **The rows are the command's, in its English.** Check names and details are
 *   operator text from the checks themselves, cited by section, and the same
 *   words a support conversation quotes from the terminal.
 * - 404 for anyone else.
 */
final class HealthController extends Controller
{
    /** @param  Doctor  $doctor  the checks `docup:doctor` runs */
    public function __construct(private readonly Doctor $doctor) {}

    /**
     * The page: every check's row, failures first.
     *
     * @throws NotFoundHttpException for anyone but the owner
     */
    public function __invoke(Request $request): Response
    {
        $user = $request->user();

        abort_unless($user instanceof User && $user->can(Capability::InstallationSettingsUpdate->value), 404);

        $rows = $this->doctor->run()->results();

        /*
         * Failures, then warnings, then the rest, keeping the command's order
         * within each: the page is read for what needs doing.
         */
        $rank = ['fail' => 0, 'warn' => 1, 'pending' => 2, 'pass' => 3];
        $order = array_keys($rows);
        usort($order, static fn (int $a, int $b): int => [$rank[$rows[$a]['status']] ?? 4, $a] <=> [$rank[$rows[$b]['status']] ?? 4, $b]);

        $counts = array_count_values(array_column($rows, 'status'));

        return Inertia::render('Installation/Health', [
            // RM-335: each row carries the key of its plain-words
            // explanation; the command's own text travels as detail.
            'checks' => array_map(static fn (int $i): array => [
                'status' => $rows[$i]['status'],
                'check' => $rows[$i]['check'],
                'key' => HealthExplanations::keyFor($rows[$i]['check']),
                'detail' => $rows[$i]['detail'],
            ], $order),
            'counts' => [
                'fail' => $counts['fail'] ?? 0,
                'warn' => $counts['warn'] ?? 0,
                'pass' => $counts['pass'] ?? 0,
            ],
            'checked_at' => now('UTC')->format('Y-m-d H:i:s').' UTC',
            't' => __('dashboard.health'),
        ]);
    }
}
