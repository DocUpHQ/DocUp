<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Installation;

use App\Audit\ActorType;
use App\Audit\Audit;
use App\Audit\AuditExporter;
use App\Auth\Capability;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * 🛑 §8.13.2's audit export, in the dashboard, for the security
 * administrator and nobody else (RM-131 C-11).
 *
 * `installation.audit.export` had been in the capability matrix since
 * Phase 02 and gated nothing: the only export was `docup:audit:export` on
 * the host. This download is the surface the capability now guards, and the
 * owner does not hold it unless they also hold the security role — which is
 * the separation of duty, made enforceable rather than described.
 *
 * - **Session only.** §8.13.6 forbids a bearer token holding an
 *   installation-administrative capability, so there is no API twin to forget.
 * - **Five-minute step-up** (§8.13.5 names audit export), on the route.
 * - **Recorded before it streams**, so an export that is interrupted still
 *   left its trace; the export itself carries the chain and anchors a
 *   verifier needs (§8.22.1), written by the same {@see AuditExporter} the
 *   command uses.
 * - 404, not 403, for anyone else: the route's existence is nobody's business.
 */
final class AuditExportDownloadController extends Controller
{
    /** Download the installation's audit export, for the security administrator only (§8.13.2). */
    public function __invoke(Request $request, AuditExporter $exporter): StreamedResponse
    {
        $user = $request->user();

        abort_unless($user instanceof User && $user->can(Capability::InstallationAuditExport->value), 404);

        $validated = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $from = self::day($validated['from'] ?? null);
        $to = self::day($validated['to'] ?? null);

        Audit::record(
            action: 'audit.exported',
            actorType: ActorType::User,
            actorId: $user->id,
            subjectType: 'audit_log',
            payload: [
                'surface' => 'dashboard',
                'from' => $from?->format('Y-m-d') ?? 'start',
                'to' => $to?->format('Y-m-d') ?? 'now',
            ],
        );

        return response()->streamDownload(
            static function () use ($exporter, $from, $to): void {
                $output = fopen('php://output', 'wb');

                if ($output !== false) {
                    $exporter->export($output, $from, $to);
                    fclose($output);
                }
            },
            'docup-audit-'.now('UTC')->format('Ymd\THis\Z').'.ndjson',
            [
                'Content-Type' => 'application/x-ndjson; charset=utf-8',
                'Cache-Control' => 'no-store',
                'X-Content-Type-Options' => 'nosniff',
                'Referrer-Policy' => 'no-referrer',
            ],
        );
    }

    private static function day(mixed $value): ?Carbon
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        $day = Carbon::createFromFormat('Y-m-d', $value, new \DateTimeZone('UTC'));

        return $day instanceof Carbon ? $day->startOfDay() : null;
    }
}
