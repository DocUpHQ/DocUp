<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Pdo\Mysql;

/**
 * The rows of a query, read from the server as they are used.
 *
 * 🛑 `DB::cursor()` does not do this. It yields one row at a time from a result
 * the driver has already read whole into PHP's memory, so a backup stopped
 * working once a table passed the 128 MB limit (RM-471).
 *
 * 🛑 The connection answers nothing else until the last row is read. Only a loop
 * that makes no query of its own may use this.
 */
final class StreamedRows
{
    /**
     * @param  list<mixed>  $bindings
     * @return \Generator<int, object>
     */
    public static function of(string $sql, array $bindings = []): \Generator
    {
        // The connection itself, so that a caller's transaction still holds.
        $pdo = DB::connection()->getPdo();
        $pdo->setAttribute(Mysql::ATTR_USE_BUFFERED_QUERY, false);

        try {
            /** @var object $row */
            foreach (DB::connection()->cursor($sql, $bindings, false) as $row) {
                yield $row;
            }
        } finally {
            $pdo->setAttribute(Mysql::ATTR_USE_BUFFERED_QUERY, true);
        }
    }
}
