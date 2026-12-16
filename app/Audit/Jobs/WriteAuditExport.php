<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Audit\Jobs;

use App\Audit\AuditExports;
use App\Models\User;
use App\Notifications\NotificationEvent;
use App\Notifications\Notifications;
use App\Support\Uuid;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Writes one audit export and tells the person who asked for it (§8.22.1,
 * §8.18.1's `audit.export_ready`).
 *
 * 🛑 The message carries a link and never the export. The link's page asks for
 * a session, the export capability and a recent confirmation, as the request
 * did, so a forwarded mail gives nothing away.
 */
final class WriteAuditExport implements ShouldQueue
{
    use Queueable;

    /** A second attempt would be a second file for one recorded request. */
    public int $tries = 1;

    /** An hour: without a limit of its own the worker would stop it at 60 seconds. */
    public int $timeout = 3600;

    /** Text, because a queued payload is JSON and sixteen raw bytes are not. */
    private readonly string $requestedBy;

    /**
     * @param  string  $exportId  the export's identifier, as text
     * @param  string  $requestedBy  who asked, raw 16 bytes; queued as text
     * @param  string|null  $from  the first day to export, `Y-m-d` in UTC, or null for the start
     * @param  string|null  $to  the day to stop before, `Y-m-d` in UTC, or null for now
     */
    public function __construct(
        private readonly string $exportId,
        string $requestedBy,
        private readonly ?string $from,
        private readonly ?string $to,
    ) {
        $this->requestedBy = Uuid::toText($requestedBy);
    }

    /** Write the export, then tell whoever asked, if their account is still there. */
    public function handle(AuditExports $exports, Notifications $notifications): void
    {
        $exports->write($this->exportId, self::day($this->from), self::day($this->to));

        $user = User::query()->find(Uuid::toBytes($this->requestedBy));

        if ($user instanceof User) {
            $notifications->tellSubject(NotificationEvent::AuditExportReady, $user->email, [
                'url' => route('dashboard.audit-export'),
            ]);
        }
    }

    /** The page shows a failed export as failed; the log says why. */
    public function failed(?\Throwable $failure): void
    {
        app(AuditExports::class)->fail($this->exportId);

        Log::error('audit.export_failed', [
            'export' => $this->exportId,
            'exception' => $failure === null ? null : $failure::class,
            'message' => $failure?->getMessage(),
        ]);
    }

    private static function day(?string $day): ?Carbon
    {
        return $day === null ? null : Carbon::parse($day, new \DateTimeZone('UTC'))->startOfDay();
    }
}
