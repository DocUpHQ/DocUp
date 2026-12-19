<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Installation;

use App\Audit\ActorType;
use App\Audit\Audit;
use App\Audit\AuditExporter;
use App\Audit\AuditExports;
use App\Audit\Exceptions\AuditKeyMissing;
use App\Audit\Exceptions\ChainLockUnavailable;
use App\Auth\Capability;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Notifications\Notifications;
use App\Support\Uuid;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * 🛑 §8.13.2's audit export, in the dashboard, for the security
 * administrator and nobody else (RM-131 C-11, RM-192).
 *
 * This is the surface `installation.audit.export` guards; the other export is
 * `docup:audit:export` on the host. The owner does not hold the capability
 * unless they also hold the security role, which is the separation of duty,
 * made enforceable rather than described.
 *
 * - **Session only.** §8.13.6 forbids a bearer token holding an
 *   installation-administrative capability, so there is no API twin to forget.
 * - **Five-minute step-up** (§8.13.5 names audit export), on every route.
 * - **Recorded twice**: when it is asked for, before anything is written, and
 *   each time the file is taken. The export itself carries the chain and
 *   anchors a verifier needs (§8.22.1), from the same {@see AuditExporter} the
 *   command uses.
 * - 404, not 403, for anyone else: the route's existence is nobody's business.
 */
final class AuditExportController extends Controller
{
    /** @param  AuditExports  $exports  the exports asked for here, and their files */
    public function __construct(private readonly AuditExports $exports) {}

    /** The page: ask for an export, and see those still held. */
    public function index(Request $request): Response
    {
        $this->holder($request);

        return Inertia::render('Installation/AuditExport', [
            'exports' => $this->exports->held(),
            // RM-336: the page says an email is coming only when one can.
            'mailed' => Notifications::mailLeaves(),
            't' => __('dashboard.audit_export'),
        ]);
    }

    /**
     * Ask for an export. A worker writes it and the person is told by mail.
     *
     * @throws AuditKeyMissing when DOCUP_AUDIT_KEY is not configured
     * @throws ChainLockUnavailable when the chain lock cannot be taken
     */
    public function store(Request $request): RedirectResponse
    {
        $user = $this->holder($request);

        $validated = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $this->exports->request($user, self::day($validated['from'] ?? null), self::day($validated['to'] ?? null));

        return redirect()->route('dashboard.audit-export');
    }

    /**
     * Take a finished export.
     *
     * @throws AuditKeyMissing when DOCUP_AUDIT_KEY is not configured
     * @throws ChainLockUnavailable when the chain lock cannot be taken
     */
    public function show(Request $request, string $export): StreamedResponse
    {
        $user = $this->holder($request);
        $file = $this->exports->ready($export);

        abort_if($file === null, 404);

        Audit::record(
            action: 'audit.export_downloaded',
            actorType: ActorType::User,
            actorId: $user->id,
            subjectType: 'audit_export',
            subjectId: Uuid::toBytes($export),
            payload: ['surface' => 'dashboard'],
        );

        return Storage::disk(AuditExports::DISK)->download($file, "docup-audit-{$file}", [
            'Content-Type' => 'application/x-ndjson; charset=utf-8',
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }

    /** The signed-in person, or a 404 for anyone without the capability. */
    private function holder(Request $request): User
    {
        $user = $request->user();

        abort_unless($user instanceof User && $user->can(Capability::InstallationAuditExport->value), 404);

        return $user;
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
