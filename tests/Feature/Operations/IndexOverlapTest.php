<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Operations;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * No index repeats another on the same table (§10.9; RM-782, B35-13).
 *
 * A repeated index is written on every insert and stored, and gives a query
 * nothing the other does not. Four were found, two of them on hot tables,
 * `audit_events` among them, and dropped.
 *
 * Two shapes are refused: two indexes on the same columns in the same order,
 * and an ordinary index of two or more columns that begins another. A
 * single-column ordinary index that begins a longer one is allowed: those are
 * the foreign-key indexes `uuidForeign()` adds, and dropping them is a
 * rebuild of many tables, several hot, for a small saving. It is left for a
 * decision of its own rather than done here.
 */
final class IndexOverlapTest extends TestCase
{
    public function test_no_index_repeats_another(): void
    {
        /** @var list<object{t: string, i: string, cols: string, nu: int|string}> $rows */
        $rows = DB::select(
            "SELECT `table_name` AS t, `index_name` AS i, MAX(`non_unique`) AS nu,
                    GROUP_CONCAT(`column_name` ORDER BY `seq_in_index` SEPARATOR ',') AS cols
               FROM information_schema.statistics
              WHERE `table_schema` = DATABASE() AND `index_type` = 'BTREE'
              GROUP BY `table_name`, `index_name`",
        );

        $this->assertGreaterThan(100, count($rows), 'the schema was read');

        $byTable = [];

        foreach ($rows as $row) {
            $byTable[$row->t][$row->i] = ['cols' => $row->cols, 'unique' => (int) $row->nu === 0];
        }

        $repeated = [];

        foreach ($byTable as $table => $indexes) {
            foreach ($indexes as $name => $index) {
                foreach ($indexes as $other => $longer) {
                    if ($name === $other) {
                        continue;
                    }

                    $same = $index['cols'] === $longer['cols'];
                    $prefix = ! $index['unique'] && str_contains($index['cols'], ',') && str_starts_with($longer['cols'], $index['cols'].',');

                    // A pair of identical indexes is reported once, as the one whose name sorts second.
                    if (($same && strcmp($name, $other) > 0 && ! ($index['unique'] && ! $longer['unique'])) || $prefix) {
                        $repeated[] = "{$table}.{$name} repeats {$other}";
                    }
                }
            }
        }

        $this->assertSame([], $repeated, 'indexes that another index on the same table already provides');
    }
}
