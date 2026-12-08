<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Operations;

use Carbon\CarbonImmutable;

/**
 * The RANGE-partitioned tables, and the one definition of each one's layout.
 *
 * 🛑 This enum exists because the horizon was written down three times: in the
 * migration that creates the partitions, in the `doctor` check that reports a
 * missing one, and — once §10.9's partition-management job existed — in the job
 * that adds them. Three copies of "fourteen months" is three chances to drift,
 * and the failure mode of drift here is the outage §10.9 names: a job that tops
 * the horizon up to a shorter figure than `doctor` expects reports a problem it
 * has just finished fixing, and a job that uses a longer one quietly stops
 * agreeing with the schema it maintains.
 *
 * So the migration, the check and the job all read this.
 *
 * @see Partitions for the DDL, and for why maintenance is never `ADD PARTITION`
 */
enum PartitionedTable: string
{
    /**
     * §8.22.1's audit log, monthly.
     *
     * Monthly rather than daily because §20.3 gives it a 365-day floor, so
     * retention drops a partition twelve times a year and a daily layout would
     * mean 365 partitions to carry the same window.
     */
    case AuditEvents = 'audit_events';

    /**
     * §12.3's decision log, daily.
     *
     * Daily because §9.2 makes this the delivery plane's hottest table and
     * retention is measured in days, not months: a monthly partition would
     * hold a month of rows that a day's retention has already expired.
     */
    case AccessDecisions = 'access_decisions';

    /** The catch-all partition's name, in both layouts. */
    public const string CATCH_ALL = 'pmax';

    /** The table name. */
    public function table(): string
    {
        return $this->value;
    }

    /** The partitioning column. */
    public function column(): string
    {
        return match ($this) {
            self::AuditEvents => 'occurred_at',
            self::AccessDecisions => 'decided_on',
        };
    }

    /**
     * How many periods of headroom the layout is kept at.
     *
     * 🛑 Both figures are generous on purpose, and the reason is the same one
     * that makes {@see self::CATCH_ALL} mandatory: the cost of a long horizon
     * is a few hundred bytes of metadata per partition, and the cost of a short
     * one is an outage on the day maintenance stops running. There is no
     * symmetry to balance here, so the figure is set by how long an
     * installation might plausibly go unattended rather than by tidiness.
     */
    public function horizon(): int
    {
        return match ($this) {
            self::AuditEvents => 14,
            self::AccessDecisions => 60,
        };
    }

    /** Is this layout monthly rather than daily? */
    public function monthly(): bool
    {
        return $this === self::AuditEvents;
    }

    /** The §10.9 hot table this is, which is why its DDL is constrained. */
    public function hot(): HotTable
    {
        return match ($this) {
            self::AuditEvents => HotTable::AuditEvents,
            self::AccessDecisions => HotTable::AccessDecisions,
        };
    }

    /**
     * The start of the period containing the given instant.
     *
     * The partition a row lands in is decided by this, so it is also what
     * decides whether a row is inside the horizon or past it.
     */
    public function periodStart(CarbonImmutable $at): CarbonImmutable
    {
        return $this->monthly()
            ? $at->startOfMonth()
            : $at->startOfDay();
    }

    /** The start of the period after the given one. */
    public function nextPeriod(CarbonImmutable $start): CarbonImmutable
    {
        return $this->monthly()
            ? $start->addMonth()
            : $start->addDay();
    }

    /**
     * The partition name for the period starting at the given instant.
     *
     * 🛑 Underscores, not hyphens: a partition identifier is not quoted in
     * every MySQL diagnostic that prints it, and `p2026-12` reads as
     * subtraction.
     */
    public function partitionName(CarbonImmutable $start): string
    {
        return 'p'.$start->format($this->monthly() ? 'Y_m' : 'Y_m_d');
    }

    /**
     * The `VALUES LESS THAN` boundary for the period starting at the instant.
     *
     * Exclusive upper bound, which is why it is the START of the next period
     * and not the end of this one. `information_schema` reports it back quoted.
     */
    public function boundary(CarbonImmutable $start): string
    {
        return $this->nextPeriod($start)->format('Y-m-d');
    }

    /**
     * Every period that should have a partition, given the horizon.
     *
     * @return list<CarbonImmutable> period starts, oldest first
     */
    public function wanted(CarbonImmutable $from): array
    {
        $starts = [];
        $start = $this->periodStart($from);

        for ($i = 0; $i < $this->horizon(); $i++) {
            $starts[] = $start;
            $start = $this->nextPeriod($start);
        }

        return $starts;
    }

    /** One operator-facing sentence on what this layout is for. */
    public function why(): string
    {
        return match ($this) {
            self::AuditEvents => 'retention drops a month at a time, and §8.22.4 writes the audit row in the mutation’s own transaction — so an insert this table refuses is a dashboard that refuses the write',
            self::AccessDecisions => 'the delivery plane records every decision here, so an insert this table refuses is a decision that cannot be logged on the hottest path in the product',
        };
    }

    /** @return list<self> */
    public static function all(): array
    {
        return self::cases();
    }
}
