<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console;

/**
 * How long a scheduled task's overlap lock lives, in minutes (RM-632, §8.22.6).
 *
 * 🛑 `withoutOverlapping()` with no argument holds its lock for 24 hours, and a
 * scheduler killed while a task runs, as `docker compose up -d` does after
 * ten seconds, never releases it. Valkey keeps its data across a restart, so
 * the task was skipped for up to a day: the purge, the audit anchor or the
 * search index, with nothing to say so.
 *
 * Each lifetime is longer than a healthy run, so two copies never overlap,
 * and shorter than the task's period, or about two of them for an hourly
 * one, so a lock left by a killed run costs at most one missed run.
 * `tests/Feature/Operations/ScheduleLocksTest.php` holds every task to this.
 */
final class ScheduleLocks
{
    /** Tasks that run every minute. */
    public const int LOCK_MINUTE_TICK = 10;

    /** Tasks that run every five minutes. */
    public const int LOCK_FIVE_MINUTE_TICK = 30;

    /** Hourly tasks: a killed run costs the next hour's at most. */
    public const int LOCK_HOURLY = 120;

    /** Tasks that run every six hours, daily or weekly. */
    public const int LOCK_DAILY = 240;
}
