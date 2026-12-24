<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Operations;

use Carbon\CarbonImmutable;

/**
 * May a lock be taken on a §10.9 hot table right now?
 *
 * ## 🛑 Why this exists at all
 *
 * §10.9 asks for two things whose statements both block writes: a 🛑 scheduled
 * `OPTIMIZE TABLE` on `search_documents`, and 🛑 partition management whose
 * repair path reorganises a partition holding rows. Both are marked scheduled,
 * and both were deferred by earlier phases with the same honest objection, left
 * in `SearchRetentionCommand`:
 *
 * > An application that chose its own maintenance window would choose it wrong
 * > on most installations, and the failure is a stall for every reader
 * > mid-search and every publish mid-ingest.
 *
 * That objection is about the application choosing. It says nothing against the
 * application being TOLD — and an operator who has been asked to nominate a
 * weekly window has told it. So the requirement is met without the application
 * guessing: unset means no window, and no window means these jobs report what
 * they would reclaim and wait, exactly as they did before.
 *
 * ## The two ways a window opens
 *
 * 🛑 {@see MaintenanceMode} counts as well, and for a reason worth stating: an
 * operator who has taken the dashboard down has already accepted that writes
 * are not being served. Refusing to use that window and then complaining in
 * `doctor` that the reclaim never runs would be the product declining the only
 * authorisation it was given.
 */
final class MaintenanceWindow
{
    /**
     * 🛑 How long a declared window stays open, in minutes, by default.
     *
     * Two hours because the window's job is to AUTHORISE a lock, not to bound
     * one: nothing in it is interrupted when it closes, and a rebuild that
     * overran a tighter figure would be killed halfway rather than finishing
     * late. An operator who wants a shorter one sets the key; the risk of the
     * default being long is that a job starts near the end of it, and the risk
     * of it being short is that no job ever starts at all.
     */
    public const int DEFAULT_MINUTES = 120;

    /** @param  MaintenanceMode  $mode  whether the dashboard is down for maintenance (§15.3) */
    public function __construct(private readonly MaintenanceMode $mode) {}

    /**
     * The declared window, as a day-of-week and a start time.
     *
     * @return array{day: int, hour: int, minute: int}|null null when none is declared
     */
    public function declared(): ?array
    {
        $raw = config('docup.operations.maintenance_window');

        if (! is_string($raw) || trim($raw) === '') {
            return null;
        }

        if (preg_match('/^\s*([a-z]{3})\s+([0-9]{1,2}):([0-9]{2})\s*$/i', $raw, $found) !== 1) {
            return null;
        }

        $days = ['sun' => 0, 'mon' => 1, 'tue' => 2, 'wed' => 3, 'thu' => 4, 'fri' => 5, 'sat' => 6];
        $day = $days[strtolower($found[1])] ?? null;

        if ($day === null) {
            return null;
        }

        $hour = (int) $found[2];
        $minute = (int) $found[3];

        if ($hour > 23 || $minute > 59) {
            return null;
        }

        return ['day' => $day, 'hour' => $hour, 'minute' => $minute];
    }

    /** How long the declared window stays open. */
    public function minutes(): int
    {
        $raw = config('docup.operations.maintenance_window_minutes', self::DEFAULT_MINUTES);

        return max(1, is_numeric($raw) ? (int) $raw : self::DEFAULT_MINUTES);
    }

    /**
     * The declared window's start time as `HH:MM`, for a schedule expression.
     *
     * 🛑 Returns a time even when nothing is declared, because a Laravel
     * schedule entry needs one at boot and the `->when()` guard is what decides
     * whether the entry does anything. A schedule built around a null here
     * would need two shapes of entry for one job.
     */
    public function startsAt(): string
    {
        $declared = $this->declared();

        return $declared === null
            ? '04:00'
            : sprintf('%02d:%02d', $declared['hour'], $declared['minute']);
    }

    /** The declared window's day of week, Sunday being 0. */
    public function dayOfWeek(): int
    {
        return $this->declared()['day'] ?? 0;
    }

    /**
     * Is a lock on a hot table authorised right now?
     *
     * 🛑 Maintenance mode first, and without reading the clock: it is the
     * stronger signal, it is explicit, and an operator holding a window open by
     * hand should not have the answer depend on what day it is.
     */
    public function open(?CarbonImmutable $at = null): bool
    {
        if ($this->mode->active()) {
            return true;
        }

        $declared = $this->declared();

        if ($declared === null) {
            return false;
        }

        $at ??= CarbonImmutable::now('UTC');

        $start = $at
            ->startOfWeek(CarbonImmutable::SUNDAY)
            ->addDays($declared['day'])
            ->setTime($declared['hour'], $declared['minute']);

        /*
         * 🛑 The latest start at or before now, which may be last week's. A
         * window from Saturday 23:00 for two hours read as shut at Sunday
         * 00:30, because the week it was measured in had just begun (RM-804,
         * B31-6, B60-7).
         */
        if ($start->greaterThan($at)) {
            $start = $start->subWeek();
        }

        return $at->greaterThanOrEqualTo($start)
            && $at->lessThan($start->addMinutes($this->minutes()));
    }

    /** One operator-facing sentence on the posture, for `doctor` and `--json`. */
    public function describe(): string
    {
        if ($this->declared() === null) {
            return 'no maintenance window is declared, so locking reclaim work is never scheduled';
        }

        return sprintf(
            'weekly window at %s %s UTC for %d minutes',
            ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'][$this->dayOfWeek()],
            $this->startsAt(),
            $this->minutes(),
        );
    }
}
