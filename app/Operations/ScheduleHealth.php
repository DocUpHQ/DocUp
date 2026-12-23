<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Operations;

use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Carbon;

/**
 * Whether the scheduled jobs run, and succeed (§15.1, RM-814).
 *
 * Every one of them can fail while the scheduler's container says "healthy":
 * its health check asks whether the application starts. On one installation 989
 * runs failed in seven hours, webhook deliveries and the search index among
 * them, and nothing said so.
 *
 * Kept in the cache, which every host shares, and not in the database: it is
 * written every minute, is about now, and is right again a minute after a
 * flush.
 *
 * 🛑 A job in the background is not counted. Laravel reports it as finished when
 * it has started, before anybody knows how it ended.
 */
final readonly class ScheduleHealth
{
    private const string LAST_SUCCESS = 'docup:schedule:last-success';

    private const string FAILURES = 'docup:schedule:failures:';

    /**
     * @param  Repository  $cache  shared by the scheduler and the application
     * @param  Schedule  $schedule  the jobs of routes/console.php
     */
    public function __construct(private Repository $cache, private Schedule $schedule) {}

    /** Laravel's event for a run that ended, however it ended. */
    public function finished(ScheduledTaskFinished $event): void
    {
        if ($event->task->runInBackground || $event->task->exitCode !== 0) {
            return;
        }

        $this->cache->forever(self::LAST_SUCCESS, now()->getTimestamp());
        $this->cache->forget(self::FAILURES.self::name($event->task));
    }

    /** Laravel's event for a run that failed. */
    public function failed(ScheduledTaskFailed $event): void
    {
        $key = self::FAILURES.self::name($event->task);

        // One job never runs twice at once (§15.3), so nothing is counted between these.
        $this->cache->forever($key, $this->count($key) + 1);
    }

    /** When a job last succeeded, or null when none has since the cache was emptied. */
    public function lastSuccess(): ?Carbon
    {
        $at = $this->cache->get(self::LAST_SUCCESS);

        return is_numeric($at) ? Carbon::createFromTimestampUTC((int) $at) : null;
    }

    /**
     * The jobs whose last runs all failed.
     *
     * @param  int  $atLeast  how many failures in a row are worth telling
     * @return array<string, int> the command and its failures in a row, worst first
     */
    public function failing(int $atLeast): array
    {
        $failing = [];

        foreach ($this->schedule->events() as $event) {
            $count = $this->count(self::FAILURES.self::name($event));

            if ($count >= $atLeast) {
                $failing[self::name($event)] = $count;
            }
        }

        arsort($failing);

        return $failing;
    }

    /** Valkey gives a number back as text, so what is read is numeric, not an int. */
    private function count(string $key): int
    {
        $count = $this->cache->get($key);

        return is_numeric($count) ? (int) $count : 0;
    }

    /** The command as an operator would type it, without the path of PHP. */
    private static function name(Event $event): string
    {
        $command = $event->command ?? $event->getSummaryForDisplay();

        return trim((string) preg_replace('/^.*?artisan[\'"]?\s+/', '', $command));
    }
}
