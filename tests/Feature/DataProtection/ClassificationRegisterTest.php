<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\DataProtection;

use App\Retention\RetentionClass;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The §8.22.7 register says only what the product does (RM-782, B35-10).
 *
 * An operator answers a data-protection question from `data_class_annotations`.
 * A retention class nothing defines reads as a period that applies, and an
 * actor column left out of erasure reads as one erasure never reaches. Both
 * were in the register; these hold every later migration to it.
 */
final class ClassificationRegisterTest extends TestCase
{
    /**
     * 🛑 Every retention class is a RetentionClass case or a table the value
     * lives with. 'credentials' and '400 days' were neither.
     */
    public function test_every_retention_class_is_defined(): void
    {
        /** @var list<object{name: string}> $rows */
        $rows = DB::select('SELECT `table_name` AS `name` FROM information_schema.tables WHERE `table_schema` = DATABASE()');
        $tables = array_map(static fn (object $row): string => $row->name, $rows);

        /** @var list<string> $classes */
        $classes = DB::table('data_class_annotations')->whereNotNull('retention_class')
            ->distinct()->pluck('retention_class')->all();

        $undefined = array_values(array_filter(
            $classes,
            static fn (string $class): bool => RetentionClass::tryFrom($class) === null && ! in_array($class, $tables, true),
        ));

        $this->assertNotSame([], $classes, 'the register was read');
        $this->assertSame([], $undefined, 'retention classes that neither config/retention.php nor a table defines');
    }

    /**
     * 🛑 A column that holds the id of the person who acted is pseudonymous,
     * and erasure reaches it, like every other actor column.
     */
    public function test_every_actor_column_is_pseudonymous(): void
    {
        /** @var list<object{table_name: string, column_name: string}> $actors */
        $actors = DB::select(
            "SELECT `table_name` AS `table_name`, `column_name` AS `column_name` FROM information_schema.columns
              WHERE `table_schema` = DATABASE() AND `column_name` LIKE '%\\_by' AND `column_type` = 'binary(16)'",
        );

        $this->assertNotSame([], $actors, 'the schema was read');

        $wrong = [];

        foreach ($actors as $actor) {
            $row = DB::table('data_class_annotations')
                ->where('table_name', $actor->table_name)->where('column_name', $actor->column_name)
                ->first(['classification', 'erasure']);

            if ($row === null || $row->classification !== 'pseudonymous' || $row->erasure !== 'platform') {
                $wrong[] = $actor->table_name.'.'.$actor->column_name;
            }
        }

        $this->assertSame([], $wrong, 'actor columns not classified pseudonymous with platform erasure');
    }

    /** The break-glass record says it is kept, because erasure keeps it. */
    public function test_the_break_glass_record_says_it_is_kept(): void
    {
        $note = DB::table('data_class_annotations')
            ->where('table_name', 'break_glass_grants')->where('column_name', 'user_id')->value('note');

        $this->assertIsString($note);
        $this->assertStringContainsString('kept as a security record', $note);
        $this->assertStringNotContainsString('cascades', $note);
    }
}
