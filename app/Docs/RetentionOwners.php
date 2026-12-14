<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Docs;

use App\Retention\Retention;
use App\Retention\RetentionClass;

/**
 * The operator manual's map of every retention class to the job that sweeps
 * it, generated from `config/retention.php`.
 *
 * §8.22.8 asks for one owner per class, and seven jobs share the twenty
 * classes. The page said what `docup:retention:report` prints but not what it
 * says, and it named two unswept classes after one of them had gained an owner
 * (RM-149). A map an operator reads without running the command, rendered from
 * the block the command reads, cannot name a job the configuration does not.
 *
 * 🛑 The documented default, never the figure in force: this page is built
 * once, in the repository, and an operator's own `.env` must not leak into it.
 */
final class RetentionOwners
{
    /**
     * The markdown table, one row per class in {@see RetentionClass} order.
     *
     * @return string the block body, without its markers
     */
    public static function toMarkdown(): string
    {
        $retention = new Retention;
        $rows = [
            '| Class | Default | Bounds | Swept by | Tables |',
            '|---|---|---|---|---|',
        ];

        foreach (RetentionClass::cases() as $class) {
            $owner = $retention->owner($class);
            $tables = $retention->tables($class);

            $rows[] = sprintf(
                '| `%s` | %s | %s | %s | %s |',
                $class->value,
                $class->unit()->describe($retention->documented($class)),
                self::bounds($retention->bounds($class), $class),
                $owner === null ? '**nothing** (see below)' : '`'.$owner.'`',
                $tables === [] ? '—' : implode(', ', array_map(static fn (string $table): string => '`'.$table.'`', $tables)),
            );
        }

        return implode("\n", $rows);
    }

    /**
     * §20.3's bounds, with "none" where the table has none.
     *
     * @param  array{min: int|null, max: int|null}  $bounds  null where §20.3 sets no bound
     */
    private static function bounds(array $bounds, RetentionClass $class): string
    {
        $unit = $class->unit()->value;

        return match (true) {
            $bounds['min'] === null && $bounds['max'] === null => 'fixed',
            $bounds['max'] === null => 'at least '.$bounds['min'].' '.$unit,
            $bounds['min'] === null => 'at most '.$bounds['max'].' '.$unit,
            default => $bounds['min'].' – '.$bounds['max'].' '.$unit,
        };
    }
}
