<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Audit;

use App\Audit\Exceptions\AuditKeyMissing;
use App\Audit\Exceptions\ChainLockUnavailable;
use App\Audit\Jobs\WriteAuditExport;
use App\Models\User;
use App\Retention\Retention;
use App\Retention\RetentionClass;
use App\Support\Uuid;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * The audit exports asked for from the dashboard (§8.22.1, RM-192).
 *
 * A 400-day log takes longer to write than a web request may run, so a worker
 * writes it to a private disk and the person is told when it is there.
 *
 * 🛑 **The file's name is the whole record.** An export is `<id>.pending`,
 * then `<id>.ndjson`, or `<id>.failed`. There is no table, because the only
 * facts are whether the file exists and when it was written, and a row could
 * disagree with the disk about both. Who asked is in the audit log, which is
 * where that belongs.
 *
 * 🛑 **Short-lived.** The file is the audit log outside the protections the
 * log has in the database, so it is deleted on §20.3's `audit_exports` period
 * and is not served past it even if the sweep has not run.
 */
final class AuditExports
{
    /** The private disk, shared by the process that writes and the one that serves. */
    public const string DISK = 'audit-exports';

    private const string PENDING = 'pending';

    private const string READY = 'ndjson';

    private const string FAILED = 'failed';

    /**
     * @param  Retention  $retention  how long an export is kept (§20.3)
     * @param  AuditExporter  $exporter  the one writer of the export format
     */
    public function __construct(
        private readonly Retention $retention,
        private readonly AuditExporter $exporter,
    ) {}

    /**
     * Record that somebody asked for an export, and queue it.
     *
     * 🛑 Recorded before anything is written (§8.22.4). A
     * disclosure the audit log missed is worse than an event for an export
     * that then failed.
     *
     * @return string the export's identifier, as text
     *
     * @throws AuditKeyMissing when DOCUP_AUDIT_KEY is not configured
     * @throws ChainLockUnavailable when the chain lock cannot be taken
     */
    public function request(User $by, ?Carbon $from, ?Carbon $to): string
    {
        $bytes = Uuid::v7();
        $id = Uuid::toText($bytes);

        DB::transaction(function () use ($by, $from, $to, $bytes, $id): void {
            Audit::record(
                action: 'audit.exported',
                actorType: ActorType::User,
                actorId: $by->id,
                subjectType: 'audit_export',
                subjectId: $bytes,
                payload: [
                    'surface' => 'dashboard',
                    'from' => $from?->format('Y-m-d') ?? 'start',
                    'to' => $to?->format('Y-m-d') ?? 'now',
                ],
            );

            $this->disk()->put("{$id}.".self::PENDING, '');

            // After the commit: a queue in Redis would otherwise start a job
            // whose request was then rolled back.
            WriteAuditExport::dispatch($id, $by->id, $from?->format('Y-m-d'), $to?->format('Y-m-d'))->afterCommit();
        });

        return $id;
    }

    /**
     * Write one requested export. The worker's half of {@see self::request()}.
     *
     * Written under the pending name and renamed when whole, so a worker that
     * dies half way leaves an export that never arrived rather than one that
     * looks complete.
     *
     * @throws \RuntimeException when the file cannot be opened for writing
     */
    public function write(string $id, ?Carbon $from, ?Carbon $to): void
    {
        $pending = "{$id}.".self::PENDING;
        $handle = @fopen($this->disk()->path($pending), 'wb');

        if ($handle === false) {
            throw new \RuntimeException("the audit export {$id} cannot be written to the ".self::DISK.' disk');
        }

        try {
            $this->exporter->export($handle, $from, $to);
        } finally {
            fclose($handle);
        }

        $this->disk()->move($pending, "{$id}.".self::READY);
    }

    /** Record that an export will not arrive, and drop what was written of it. */
    public function fail(string $id): void
    {
        $this->disk()->delete("{$id}.".self::PENDING);
        $this->disk()->put("{$id}.".self::FAILED, '');
    }

    /**
     * The file name of a finished export still inside its period, or null.
     *
     * The caller names the export by identifier and never by file, so a name
     * with a path in it reaches nothing.
     */
    public function ready(string $id): ?string
    {
        $bytes = Uuid::tryToBytes($id);

        if ($bytes === null) {
            return null;
        }

        $wanted = Uuid::toText($bytes).'.'.self::READY;

        // The name returned is the one on the disk, never the one asked for.
        foreach ($this->files() as $file) {
            if ($file === $wanted && $this->expiry($file)->isFuture()) {
                return $file;
            }
        }

        return null;
    }

    /**
     * Every export still held, newest first.
     *
     * @return list<array{id: string, state: 'pending'|'ready'|'failed', at: string, expires: string, bytes: int}>
     */
    public function held(): array
    {
        $held = [];

        foreach ($this->files() as $file) {
            if ($this->expiry($file)->isPast()) {
                continue;
            }

            $held[] = [
                'id' => pathinfo($file, PATHINFO_FILENAME),
                'state' => match (pathinfo($file, PATHINFO_EXTENSION)) {
                    self::READY => 'ready',
                    self::FAILED => 'failed',
                    default => 'pending',
                },
                'at' => $this->writtenAt($file)->format('Y-m-d H:i').' UTC',
                'expires' => $this->expiry($file)->format('Y-m-d H:i').' UTC',
                'bytes' => $this->disk()->size($file),
            ];
        }

        // UUIDv7 sorts by when it was made, so the identifier is the order.
        usort($held, static fn (array $a, array $b): int => $b['id'] <=> $a['id']);

        return $held;
    }

    /**
     * Delete every export past its period (§20.3).
     *
     * @return int how many files were past it, deleted or, on a dry run, only counted
     */
    public function prune(bool $dryRun = false): int
    {
        $expired = array_values(array_filter($this->files(), fn (string $file): bool => $this->expiry($file)->isPast()));

        if (! $dryRun && $expired !== []) {
            $this->disk()->delete($expired);
        }

        return count($expired);
    }

    /** When an export stops being available. */
    public function expiry(string $file): Carbon
    {
        return $this->writtenAt($file)->addDays($this->retention->days(RetentionClass::AuditExports));
    }

    private function writtenAt(string $file): Carbon
    {
        return Carbon::createFromTimestampUTC($this->disk()->lastModified($file));
    }

    /** @return list<string> the files that are exports, and nothing else left on the disk */
    private function files(): array
    {
        return array_values(array_filter(
            $this->disk()->files(),
            static fn (string $file): bool => preg_match('/^[0-9a-f-]{36}\.(?:pending|ndjson|failed)$/D', $file) === 1,
        ));
    }

    private function disk(): Filesystem
    {
        return Storage::disk(self::DISK);
    }
}
