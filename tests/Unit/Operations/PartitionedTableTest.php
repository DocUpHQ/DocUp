<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Operations;

use App\Operations\HotTable;
use App\Operations\PartitionedTable;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

/**
 * §10.9's partition layouts, which three things now read instead of three.
 *
 * The arithmetic is the whole content of this enum, and it is the kind that
 * looks obviously right and is wrong at month ends. A boundary computed one day
 * late is a partition that does not cover the day it is named for, and the
 * symptom arrives a month after the mistake.
 */
final class PartitionedTableTest extends TestCase
{
    public function test_both_partitioned_tables_are_hot_tables(): void
    {
        /*
         * 🛑 §10.9 names six hot tables and partitions two of them. If a
         * partitioned table were not on the hot list, its DDL would not be
         * governed by the expand/contract classifier Phase 36 built — so the
         * two lists are tied together here rather than kept in step by hand.
         */
        foreach (PartitionedTable::all() as $table) {
            $this->assertInstanceOf(HotTable::class, $table->hot());
            $this->assertSame($table->table(), $table->hot()->table());
            $this->assertTrue($table->hot()->partitioned());
        }
    }

    public function test_every_hot_partitioned_table_has_a_layout(): void
    {
        $withLayouts = array_map(
            static fn (PartitionedTable $table): string => $table->table(),
            PartitionedTable::all(),
        );

        foreach (HotTable::cases() as $hot) {
            if (! $hot->partitioned()) {
                continue;
            }

            $this->assertContains(
                $hot->table(),
                $withLayouts,
                $hot->table().' is declared partitioned by §10.9 but has no layout, so nothing maintains its horizon',
            );
        }
    }

    public function test_the_audit_log_is_monthly(): void
    {
        $table = PartitionedTable::AuditEvents;
        $at = CarbonImmutable::parse('2026-12-08 14:22:31', 'UTC');

        $this->assertTrue($table->monthly());
        $this->assertSame('occurred_at', $table->column());
        $this->assertSame('2026-12-01', $table->periodStart($at)->toDateString());
        $this->assertSame('p2026_12', $table->partitionName($table->periodStart($at)));
        $this->assertSame('2027-01-01', $table->boundary($table->periodStart($at)));
    }

    public function test_the_decision_log_is_daily(): void
    {
        $table = PartitionedTable::AccessDecisions;
        $at = CarbonImmutable::parse('2026-12-08 14:22:31', 'UTC');

        $this->assertFalse($table->monthly());
        $this->assertSame('decided_on', $table->column());
        $this->assertSame('2026-12-08', $table->periodStart($at)->toDateString());
        $this->assertSame('p2026_12_08', $table->partitionName($table->periodStart($at)));
        $this->assertSame('2026-12-09', $table->boundary($table->periodStart($at)));
    }

    public function test_a_monthly_boundary_survives_a_short_month(): void
    {
        /*
         * 🛑 The case that breaks a naive `addDays(31)`. Carbon's `addMonth()`
         * on the FIRST of a month is unambiguous, which is why the layout is
         * built from period starts rather than from arbitrary instants — but
         * the horizon walk crosses February either way, so it is asserted.
         */
        $table = PartitionedTable::AuditEvents;
        $january = CarbonImmutable::parse('2027-01-01', 'UTC');

        $this->assertSame('2027-02-01', $table->boundary($january));
        $this->assertSame('2027-03-01', $table->boundary($table->nextPeriod($january)));
    }

    public function test_a_daily_boundary_survives_a_leap_day(): void
    {
        $table = PartitionedTable::AccessDecisions;
        $at = CarbonImmutable::parse('2028-02-28', 'UTC');

        $this->assertSame('2028-02-29', $table->boundary($at));
        $this->assertSame('p2028_02_29', $table->partitionName($table->nextPeriod($at)));
    }

    public function test_the_horizon_walk_is_as_long_as_the_horizon(): void
    {
        foreach (PartitionedTable::all() as $table) {
            $wanted = $table->wanted(CarbonImmutable::parse('2026-12-08', 'UTC'));

            $this->assertCount($table->horizon(), $wanted);
            $this->assertSame(
                $table->periodStart(CarbonImmutable::parse('2026-12-08', 'UTC'))->toDateString(),
                $wanted[0]->toDateString(),
                'the walk starts at the CURRENT period, because today still needs a partition',
            );
        }
    }

    public function test_the_horizon_walk_has_no_duplicate_or_backwards_boundaries(): void
    {
        foreach (PartitionedTable::all() as $table) {
            $boundaries = array_map(
                static fn (CarbonImmutable $start): string => $table->boundary($start),
                $table->wanted(CarbonImmutable::parse('2026-12-08', 'UTC')),
            );

            $sorted = $boundaries;
            sort($sorted);

            /*
             * 🛑 Strictly increasing, because MySQL says so: a REORGANIZE whose
             * boundaries are not is ERROR 1493, and that error is the whole
             * reason `Partitions` cannot use `ADD PARTITION`.
             */
            $this->assertSame($sorted, $boundaries, 'boundaries must ascend');
            $this->assertSame(
                count($boundaries),
                count(array_unique($boundaries)),
                'two partitions cannot share a boundary',
            );
        }
    }

    public function test_the_catch_all_is_named_what_the_migrations_named_it(): void
    {
        /*
         * 🛑 `pmax` is a literal in the created schema of every installation
         * that has ever run these migrations. Renaming the constant would make
         * every existing installation look as though it had no catch-all, which
         * `doctor` reports as a FAILURE — so the name is asserted, not trusted.
         */
        $this->assertSame('pmax', PartitionedTable::CATCH_ALL);
    }

    public function test_each_layout_says_why_it_matters(): void
    {
        foreach (PartitionedTable::all() as $table) {
            $this->assertNotSame('', $table->why());
            $this->assertGreaterThan(0, $table->horizon());
        }
    }
}
