<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Operations;

use App\Operations\HotTable;
use App\Operations\SchemaChange;
use App\Operations\SchemaChangeKind;
use PHPUnit\Framework\TestCase;

/**
 * The classifier §10.9's expand/contract rule is applied through.
 *
 * 🛑 Every statement here is one Laravel's MySQL grammar actually emits, taken
 * from the grammar source rather than from memory. Two of them are the reason
 * this test exists: `dropColumn()` emits `drop `col`` with no `column` keyword, and
 * `renameColumn()` emits `change`. A classifier written from what the SQL
 * standard looks like would miss every column drop in the project.
 */
final class SchemaChangeTest extends TestCase
{
    public function test_a_created_table_is_not_a_change_to_anything(): void
    {
        $change = SchemaChange::classify('m', 'create table `projects` (`id` binary(16) not null)');

        $this->assertSame(SchemaChangeKind::Create, $change->kind);
        $this->assertSame('projects', $change->table);
        $this->assertFalse($change->governed());
    }

    public function test_an_added_column_expands(): void
    {
        $change = SchemaChange::classify('m', 'alter table `projects` add `slug` varchar(64) null');

        $this->assertSame(SchemaChangeKind::Expand, $change->kind);
        $this->assertFalse($change->governed());
        $this->assertSame([], $change->removes);
    }

    /**
     * 🛑 The form Laravel actually emits for `dropColumn()`, with no `column`
     * keyword. Getting this wrong means the rule never fires.
     */
    public function test_a_dropped_column_contracts_without_the_column_keyword(): void
    {
        $change = SchemaChange::classify('m', 'alter table `builds` drop `injector_version`');

        $this->assertSame(SchemaChangeKind::Contract, $change->kind);
        $this->assertTrue($change->governed());
        $this->assertSame(['builds.injector_version'], $change->removes);
    }

    public function test_several_dropped_columns_are_all_reported(): void
    {
        $change = SchemaChange::classify('m', 'alter table `builds` drop `a`, drop `b`, algorithm=instant');

        $this->assertSame(SchemaChangeKind::Contract, $change->kind);
        $this->assertSame(['builds.a', 'builds.b'], $change->removes);
        $this->assertTrue($change->instant, 'the algorithm hint is read');
    }

    /**
     * 🛑 `change` renames and therefore removes; `modify` keeps the name.
     *
     * The keyword that sounds destructive is the safe one, which is exactly the
     * kind of thing a classifier gets backwards.
     */
    public function test_a_renamed_column_contracts_but_a_modified_one_does_not(): void
    {
        // RM-804 (B32-3): the form MySQL 8.0.3 and later is given.
        $current = SchemaChange::classify('m', 'alter table `builds` rename column `old_name` to `new_name`');
        $this->assertSame(SchemaChangeKind::Contract, $current->kind);
        $this->assertSame(['builds.old_name'], $current->removes);

        $renamed = SchemaChange::classify('m', 'alter table `builds` change `old_name` `new_name` varchar(20) null');

        $this->assertSame(SchemaChangeKind::Contract, $renamed->kind);
        $this->assertSame(['builds.old_name'], $renamed->removes);

        $modified = SchemaChange::classify('m', 'alter table `builds` modify `state` varchar(40) not null');

        $this->assertSame(SchemaChangeKind::Rewrite, $modified->kind);
        $this->assertFalse($modified->governed(), 'the column and its data survive');
    }

    /** An index removal keeps every column, so the ledger does not govern it. */
    public function test_dropping_an_index_or_a_foreign_key_is_a_rewrite(): void
    {
        foreach ([
            'alter table `builds` drop index `builds_state_index`',
            'alter table `builds` drop foreign key `builds_project_id_foreign`',
            'alter table `builds` drop primary key',
        ] as $sql) {
            $change = SchemaChange::classify('m', $sql);

            $this->assertSame(SchemaChangeKind::Rewrite, $change->kind, $sql);
            $this->assertFalse($change->governed(), $sql);
        }
    }

    public function test_dropping_renaming_or_truncating_a_table_contracts(): void
    {
        $dropped = SchemaChange::classify('m', 'drop table if exists `legacy_mounts`');

        $this->assertSame(SchemaChangeKind::Contract, $dropped->kind);
        $this->assertSame(['legacy_mounts'], $dropped->removes);

        $renamed = SchemaChange::classify('m', 'rename table `old_name` to `new_name`');

        $this->assertSame(SchemaChangeKind::Contract, $renamed->kind);
        $this->assertSame(['old_name'], $renamed->removes);

        $truncated = SchemaChange::classify('m', 'truncate table `page_views`');

        $this->assertSame(SchemaChangeKind::Contract, $truncated->kind);
    }

    /**
     * 🛑 A statement nobody classified is treated as a contraction.
     *
     * Failing closed costs an occasional look at a harmless statement. Failing
     * open passes exactly the statements nobody anticipated, which is the set
     * most likely to hold the one that breaks a rollback.
     */
    public function test_an_unrecognised_statement_fails_closed(): void
    {
        $change = SchemaChange::classify('m', 'alter table `builds` discard tablespace');

        $this->assertSame(SchemaChangeKind::Unknown, $change->kind);
        $this->assertTrue($change->governed(), 'unknown is governed exactly as contract is');
    }

    /** A statement with one risky clause among several is judged by the risky one. */
    public function test_the_strictest_clause_decides(): void
    {
        $change = SchemaChange::classify('m', 'alter table `builds` add `a` int null, drop `b`');

        $this->assertSame(SchemaChangeKind::Contract, $change->kind);
        $this->assertSame(['builds.b'], $change->removes);
    }

    /**
     * A column type carrying a comma must not be split in half.
     *
     * `enum('a','b')` and `decimal(8,2)` are everywhere in this schema, and a
     * naive split on commas produces half-clauses that classify as Unknown -
     * which, with the strictest-wins rule above, would make ordinary column
     * additions refuse the release.
     */
    public function test_commas_inside_a_type_do_not_split_the_clause(): void
    {
        foreach ([
            "alter table `projects` add `state` enum('a','b','c') not null",
            'alter table `projects` add `ratio` decimal(8, 2) not null',
            "alter table `projects` add `s` set('x','y') null, add `t` int null",
        ] as $sql) {
            $change = SchemaChange::classify('m', $sql);

            $this->assertSame(SchemaChangeKind::Expand, $change->kind, $sql);
            $this->assertSame([], $change->removes, $sql);
        }
    }

    /**
     * 🛑 Additions that copy or lock the table warn on a hot table, and an
     * UPDATE or DELETE there warns too; a plain nullable column, an ordinary
     * index and an INSERT stay silent (RM-804, B32-4).
     */
    public function test_additions_and_updates_that_can_stall_a_hot_table_warn(): void
    {
        foreach ([
            'alter table `builds` add constraint `builds_x_foreign` foreign key (`x`) references `projects` (`id`)',
            'alter table `search_documents` add fulltext `search_documents_body_fulltext`(`body`)',
            'create fulltext index `search_documents_title_fulltext` on `search_documents` (`title`)',
            'alter table `builds` add `g` int as (1) stored',
            'update `access_decisions` set `reason` = ?',
            'delete from `access_decisions` where `id` = ?',
        ] as $sql) {
            $this->assertTrue(SchemaChange::classify('m', $sql)->mayBlockHotTable(), $sql);
        }

        foreach ([
            'alter table `builds` add `note` varchar(20) null',
            'alter table `builds` add index `builds_note_index`(`note`)',
            'insert into `access_decisions` (`id`) values (?)',
        ] as $sql) {
            $this->assertFalse(SchemaChange::classify('m', $sql)->mayBlockHotTable(), $sql);
        }
    }

    public function test_it_recognises_a_hot_table(): void
    {
        $hot = SchemaChange::classify('m', 'alter table `access_decisions` modify `reason` varchar(60) not null');

        $this->assertSame(HotTable::AccessDecisions, $hot->hot);
        $this->assertTrue($hot->mayBlockHotTable());

        $cold = SchemaChange::classify('m', 'alter table `projects` modify `slug` varchar(64) not null');

        $this->assertNull($cold->hot);
        $this->assertFalse($cold->mayBlockHotTable());
    }

    /**
     * 🛑 `ALGORITHM=INSTANT` is what §10.9 says to prefer, so asking for it must
     * clear the hot-table warning or the advice is noise.
     */
    public function test_an_instant_statement_does_not_warn_on_a_hot_table(): void
    {
        $change = SchemaChange::classify(
            'm',
            'alter table `audit_events` add `probe` varchar(10) null, algorithm=instant',
        );

        $this->assertTrue($change->instant);
        $this->assertFalse($change->mayBlockHotTable());
    }

    /** Data statements are neither expansions nor contractions. */
    public function test_data_statements_are_classified_as_data(): void
    {
        foreach ([
            'insert into `data_class_annotations` (`id`) values (?)',
            'update `projects` set `slug` = ? where `id` = ?',
            'delete from `projects` where `id` = ?',
        ] as $sql) {
            $this->assertSame(SchemaChangeKind::Data, SchemaChange::classify('m', $sql)->kind, $sql);
        }
    }

    /** Case and whitespace are not part of the rule. */
    public function test_it_normalises_case_and_whitespace(): void
    {
        $change = SchemaChange::classify('m', "ALTER   TABLE  `Builds`\n  DROP COLUMN  `Injector_Version` ;");

        $this->assertSame(SchemaChangeKind::Contract, $change->kind);
        $this->assertSame(['builds.injector_version'], $change->removes);
    }

    /**
     * §10.9 names six hot tables. This asserts the enum is those six exactly.
     *
     * A seventh added without amending §10.9, or one of the six quietly removed,
     * fails here rather than at the release where it mattered.
     */
    public function test_the_hot_table_list_is_exactly_what_the_specification_names(): void
    {
        $this->assertSame([
            'access_decisions',
            'audit_events',
            'search_documents',
            'page_views',
            'builds',
            'build_steps',
        ], HotTable::tables());
    }
}
