<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Arch;

use Tests\TestCase;

/**
 * 🛑 A migration that alters a §10.9 hot table can be run again after it
 * stops part-way (RM-782, B36-6).
 *
 * MySQL does not roll DDL back, and docup:upgrade sets a short lock wait so a
 * busy table fails the upgrade rather than stalling the site. A migration with
 * several DDL statements that times out after the first is not recorded as
 * run, and its retry stops at the first statement every time: the operator
 * edits the schema by hand or restores a backup.
 *
 * So a migration that names a hot table either does one thing, a single DDL
 * statement outside a loop, or guards its steps with Schema::hasColumn,
 * hasIndex or hasTable so a retry carries on. This reads the source, so it is
 * a tripwire, not a proof: a guard that checks the wrong thing passes.
 * Migrations before the rule are left as they ran; the one that showed the
 * fault is guarded.
 */
final class MigrationRepeatabilityTest extends TestCase
{
    /** §10.9's hot tables. */
    private const array HOT = ['access_decisions', 'audit_events', 'search_documents', 'page_views', 'builds', 'build_steps'];

    /** The first migration the rule applies to. */
    private const string FROM = '2026_12_23_200000';

    private const string DDL = '/Schema::(?:table|create|drop|dropIfExists|rename)\s*\(|\b(?:ALTER|CREATE|DROP|RENAME)\s+TABLE\b/i';

    private const string GUARD = '/Schema::has(?:Column|Columns|Index|Table)\s*\(/';

    public function test_a_hot_table_migration_can_run_again(): void
    {
        $files = glob(base_path('database/migrations/*.php')) ?: [];
        $checked = 0;
        $unguarded = [];

        foreach ($files as $file) {
            if (strcmp(basename($file), self::FROM) < 0) {
                continue;
            }

            $source = (string) file_get_contents($file);
            $checked++;

            if (! $this->namesHotTable($source)) {
                continue;
            }

            $up = $this->up($source);
            $statements = preg_match_all(self::DDL, $up);
            $single = $statements === 1 && ! str_contains($up, 'foreach') && ! str_contains($up, 'for (');

            // Rows only, such as a classification note naming the table, alter nothing.
            if ($statements > 0 && ! $single && preg_match(self::GUARD, $up) !== 1) {
                $unguarded[] = basename($file);
            }
        }

        $this->assertGreaterThan(0, $checked, 'the rule found its own migrations');
        $this->assertSame([], $unguarded, 'migrations that alter a hot table in several steps with no guard');
    }

    /** The rule catches the shape that failed, and lets a guarded one through. */
    public function test_the_rule_catches_the_shape_that_failed(): void
    {
        $failed = "public function up(): void { Schema::table('api_references', fn () => 1); DB::statement('ALTER TABLE `builds` ADD COLUMN x INT'); } public function down(): void {}";
        $guarded = "public function up(): void { if (! Schema::hasColumn('builds', 'x')) { DB::statement('ALTER TABLE `builds` ADD COLUMN x INT'); } Schema::table('api_references', fn () => 1); } public function down(): void {}";

        $this->assertTrue($this->namesHotTable($failed));
        $this->assertSame(2, preg_match_all(self::DDL, $this->up($failed)));
        $this->assertSame(0, preg_match(self::GUARD, $this->up($failed)));
        $this->assertSame(1, preg_match(self::GUARD, $this->up($guarded)));
    }

    private function namesHotTable(string $source): bool
    {
        foreach (self::HOT as $table) {
            if (preg_match('/[\'"`]'.$table.'[\'"`]/', $source) === 1) {
                return true;
            }
        }

        return false;
    }

    /** The body of up(), so down()'s statements are not counted. */
    private function up(string $source): string
    {
        $start = strpos($source, 'function up(');
        $end = strpos($source, 'function down(');

        if ($start === false) {
            return '';
        }

        return $end === false || $end < $start ? substr($source, $start) : substr($source, $start, $end - $start);
    }
}
