<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Unsafe;

use App\Audit\ActorType;
use App\Audit\Audit;
use Illuminate\Support\Facades\DB;

/**
 * The one reader of §20.4's unsafe modes, and the thing that audits a flip.
 *
 * 🛑 §8.22.11 asks for one registry; {@see UnsafeMode} is the declaration and
 * this is the only place that interprets it. Everything else — the dashboard
 * banners, `doctor`, the boot assertions, the branding refusal, the driver
 * allowlist — asks this class or the enum, so there is one answer to "is this
 * hatch open" rather than eight `(bool) config(...)` reads that disagree about
 * what `=no` means. The enum's class docblock explains why that disagreement
 * is not hypothetical.
 *
 * ## 🛑 What "every flip is audited" can honestly mean for an environment flag
 *
 * §20.4's invariant ends "and every flip is audited". A `.env` variable is not
 * flipped through the application: it is edited on a host and the process is
 * restarted, so there is no request to attach an audit event to and no actor
 * to name. The honest implementation is reconciliation — {@see announce()}
 * compares the posture it observes with the last posture the log records, and
 * writes an event when they differ. The scheduler runs it hourly.
 *
 * Two consequences, both deliberate:
 *
 * - the event's actor is `system`, because nobody flipped it inside DocUp, and
 *   its payload says when it was OBSERVED rather than pretending to know when
 *   it changed;
 * - a flag turned on and off again between two runs is not audited. That hole
 *   is real and bounded by the schedule interval. Closing it would mean
 *   reconciling on every request, which puts an audit INSERT on the serving
 *   path to catch an operator who reverted their own change within the hour.
 *   The trade is recorded here rather than left for somebody to discover.
 *
 * A closed flag that has never been open is not audited at all: the first
 * event for a mode is its `.enabled`. Recording `unsafe_mode.*.disabled` five
 * times on a fresh install would add five rows saying nothing happened, and a
 * log is read by grepping it.
 */
final class UnsafeModes
{
    /**
     * Every mode, open or closed.
     *
     * @return list<UnsafeMode>
     */
    public function all(): array
    {
        return UnsafeMode::cases();
    }

    /**
     * The modes that are open.
     *
     * @return list<UnsafeMode>
     */
    public function enabled(): array
    {
        return array_values(array_filter(
            UnsafeMode::cases(),
            static fn (UnsafeMode $mode): bool => $mode->isOn(),
        ));
    }

    /**
     * The modes whose configured value is neither a yes nor a no.
     *
     * @return list<UnsafeMode>
     */
    public function unreadable(): array
    {
        return array_values(array_filter(
            UnsafeMode::cases(),
            static fn (UnsafeMode $mode): bool => $mode->isUnreadable(),
        ));
    }

    /**
     * §8.22.11's dashboard banners, one sentence per open mode.
     *
     * @return list<string>
     */
    public function banners(): array
    {
        return array_map(
            static fn (UnsafeMode $mode): string => $mode->banner(),
            $this->enabled(),
        );
    }

    /**
     * Reconcile the observed posture with the audit log, recording what
     * changed.
     *
     * @return list<array{mode: string, variable: string, state: string, event: string}> what was recorded
     */
    public function announce(): array
    {
        $recorded = [];

        foreach (UnsafeMode::cases() as $mode) {
            $on = $mode->isOn();
            $last = $this->lastRecordedState($mode);

            if ($last === null && ! $on) {
                // Never open, still closed: nothing happened.
                continue;
            }

            if ($last === ($on ? 'enabled' : 'disabled')) {
                continue;
            }

            $state = $on ? 'enabled' : 'disabled';
            $action = $mode->auditAction().'.'.$state;

            Audit::record(
                action: $action,
                actorType: ActorType::System,
                subjectType: 'unsafe_mode',
                reasonCode: $on ? 'unsafe_mode_opened' : 'unsafe_mode_closed',
                payload: [
                    'mode' => $mode->value,
                    'variable' => $mode->variable(),
                    'state' => $state,
                    'disables' => $mode->disables(),
                    /*
                     * 🛑 OBSERVED, not changed. The flag lives in the
                     * environment; this process learned about it when it ran.
                     * Writing `changed_at` here would be a fabrication an
                     * auditor could not detect.
                     */
                    'observed_at' => now()->toIso8601String(),
                    'previous_recorded_state' => $last,
                ],
            );

            $recorded[] = [
                'mode' => $mode->value,
                'variable' => $mode->variable(),
                'state' => $state,
                'event' => $action,
            ];
        }

        return $recorded;
    }

    /**
     * The state the audit log last recorded for a mode, or null when it has
     * never recorded one.
     *
     * Read from the log rather than from a cache or a settings row, because
     * the log is the record §20.4's invariant is about. A cache that was
     * cleared would re-announce; a settings row would be a second source of
     * truth for the same fact.
     */
    public function lastRecordedState(UnsafeMode $mode): ?string
    {
        /** @var object{action: string}|null $row */
        $row = DB::selectOne(
            'SELECT `action`
               FROM `audit_events`
               WHERE `chain_key` = ?
                 AND `action` IN (?, ?)
               ORDER BY `sequence` DESC
               LIMIT 1',
            [
                // The installation chain, which Audit::record() uses for an
                // event with no organisation.
                str_repeat(chr(0), 16),
                $mode->auditAction().'.enabled',
                $mode->auditAction().'.disabled',
            ],
        );

        if ($row === null) {
            return null;
        }

        return str_ends_with($row->action, '.enabled') ? 'enabled' : 'disabled';
    }

    /**
     * One row per mode, for `docup:unsafe:report` and the operator docs.
     *
     * @return list<array{mode: string, variable: string, state: string, readable: bool, disables: list<string>, banner: string, doctor: string, audit_event: string, last_recorded: string|null}>
     */
    public function rows(): array
    {
        $rows = [];

        foreach (UnsafeMode::cases() as $mode) {
            $rows[] = [
                'mode' => $mode->value,
                'variable' => $mode->variable(),
                'state' => $mode->isOn() ? 'open' : 'closed',
                'readable' => ! $mode->isUnreadable(),
                'disables' => $mode->disables(),
                'banner' => $mode->banner(),
                'doctor' => $mode->doctorDetail(),
                'audit_event' => $mode->auditAction().'.{enabled,disabled}',
                'last_recorded' => $this->lastRecordedState($mode),
            ];
        }

        return $rows;
    }
}
