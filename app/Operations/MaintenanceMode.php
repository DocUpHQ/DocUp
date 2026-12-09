<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Operations;

/**
 * 🛑 §15.3's maintenance mode: the dashboard goes down, documentation keeps
 * serving.
 *
 * §15.3 calls this out as "achievable, valuable, and worth saying out loud",
 * and it is achievable only because of §8.1.4's origin separation. The
 * dashboard and the documentation are different route files on different
 * hosts, so one can be refused while the other is untouched — which means an
 * upgrade, a schema migration or an incident takes away the thing operators
 * use and leaves the thing readers came for.
 *
 * 🛑 **This is deliberately NOT Laravel's `php artisan down`.** The
 * framework's `PreventRequestsDuringMaintenance` sits in the global stack and
 * 503s every route, documentation included — exactly the behaviour §15.3
 * forbids. Using it would turn every upgrade into a documentation outage, and
 * the symptom would arrive as "our docs go down when we patch" long after
 * whoever reached for the familiar command had moved on.
 *
 * 🛑 **A file, not the database and not the cache.** Maintenance mode exists
 * to cover a migration, so it must be readable when the schema is mid-change,
 * and it must not need a working cache driver either: during an upgrade both
 * are exactly the things that may be unavailable. A flag whose storage shares
 * a failure mode with the event it signals is not a flag.
 */
final class MaintenanceMode
{
    /** Beside Laravel's own `down` file, and deliberately not it. */
    public const string FILE = 'framework/docup-maintenance.json';

    /** Five minutes: long enough not to hammer, short enough to retry. */
    public const int DEFAULT_RETRY_AFTER = 300;

    /** What a corrupt flag file reports, so the reason is never blank. */
    public const string UNREADABLE = 'maintenance in progress (the flag file could not be read)';

    /** The flag file's absolute path. */
    public static function path(): string
    {
        return storage_path(self::FILE);
    }

    /**
     * Whether the dashboard is down.
     *
     * 🛑 EXISTENCE is the signal; the contents are only the explanation. A
     * corrupt or truncated file therefore means maintenance is ON, which is
     * the safe direction: the alternative is a half-migrated schema serving a
     * dashboard because a JSON file lost its closing brace.
     */
    public function active(): bool
    {
        return is_file(self::path());
    }

    /**
     * The reason, the retry hint and when it started.
     *
     * @return array{reason: string, retry_after: int, started_at: string}|null
     */
    public function state(): ?array
    {
        if (! $this->active()) {
            return null;
        }

        $contents = @file_get_contents(self::path());
        $decoded = is_string($contents) ? json_decode($contents, true) : null;

        if (! is_array($decoded)) {
            return [
                'reason' => self::UNREADABLE,
                'retry_after' => self::DEFAULT_RETRY_AFTER,
                'started_at' => 'unknown',
            ];
        }

        $reason = $decoded['reason'] ?? null;
        $retryAfter = $decoded['retry_after'] ?? null;
        $startedAt = $decoded['started_at'] ?? null;

        return [
            'reason' => is_string($reason) && $reason !== '' ? $reason : self::UNREADABLE,
            'retry_after' => is_int($retryAfter) && $retryAfter > 0 ? $retryAfter : self::DEFAULT_RETRY_AFTER,
            'started_at' => is_string($startedAt) && $startedAt !== '' ? $startedAt : 'unknown',
        ];
    }

    /**
     * Take the dashboard down.
     *
     * @param  string  $reason  shown to whoever hits the dashboard
     * @param  int  $retryAfter  seconds, sent as `Retry-After`
     * @return array{reason: string, retry_after: int, started_at: string}
     *
     * @throws \RuntimeException when the flag file cannot be written
     */
    public function enable(string $reason, int $retryAfter = self::DEFAULT_RETRY_AFTER): array
    {
        $state = [
            'reason' => $reason !== '' ? $reason : 'maintenance in progress',
            'retry_after' => $retryAfter > 0 ? $retryAfter : self::DEFAULT_RETRY_AFTER,
            'started_at' => gmdate('c'),
        ];

        $directory = dirname(self::path());

        if (! is_dir($directory) && ! mkdir($directory, 0o755, true) && ! is_dir($directory)) {
            throw new \RuntimeException('cannot create '.$directory.' for the maintenance flag');
        }

        $written = file_put_contents(
            self::path(),
            json_encode($state, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL,
        );

        if ($written === false) {
            throw new \RuntimeException('cannot write '.self::path().'; the dashboard is still up');
        }

        return $state;
    }

    /** Bring the dashboard back. Returns false when it was already up. */
    public function disable(): bool
    {
        if (! $this->active()) {
            return false;
        }

        return unlink(self::path());
    }
}
