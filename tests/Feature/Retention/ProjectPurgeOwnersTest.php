<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Retention;

use App\Projects\ProjectRemains;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 🛑 RM-685 (§8.22.6): every table that names a project without a foreign key
 * that cascades has a purge owner, written down.
 *
 * Read from the live schema, so a new table with a `scope_id`, or a
 * `project_id` and no foreign key to projects, fails here until somebody says
 * who removes its rows when the project is purged.
 */
final class ProjectPurgeOwnersTest extends TestCase
{
    /** @var array<string, string> each table, and what removes a purged project's rows from it */
    private const array OWNERS = [
        'access_decisions' => 'the retention sweep: a decision log, kept for its retention period by design (§20.3)',
        'api_tokens' => ProjectRemains::class,
        'auth_provider_bindings' => 'Bindings::releaseProject()',
        'feature_flag_overrides' => ProjectRemains::class,
        'invitations' => ProjectRemains::class,
        'notification_digest_items' => ProjectRemains::class,
        'notification_subscriptions' => ProjectRemains::class,
        'provider_group_mappings' => 'its binding, by cascade; its scope is a role grant, not a project',
        'role_assignments' => 'RoleAssignments::projectPurged()',
        'theme_assets' => ProjectRemains::class,
        'theme_assignments' => 'none needed: installation and organisation scopes only',
        'theme_revisions' => ProjectRemains::class,
    ];

    public function test_every_table_that_names_a_project_loosely_has_a_purge_owner(): void
    {
        $schema = DB::connection()->getDatabaseName();

        /** @var list<string> $scoped */
        $scoped = DB::table('information_schema.columns')->where('table_schema', $schema)->where('column_name', 'scope_id')->selectRaw('TABLE_NAME AS t')->pluck('t')->all();

        /** @var list<string> $loose */
        $loose = DB::table('information_schema.columns as c')
            ->where('c.table_schema', $schema)
            ->where('c.column_name', 'project_id')
            ->whereNotExists(static fn ($query) => $query->from('information_schema.key_column_usage as k')
                ->whereColumn('k.table_schema', 'c.table_schema')
                ->whereColumn('k.table_name', 'c.table_name')
                ->where('k.column_name', 'project_id')
                ->where('k.referenced_table_name', 'projects'))
            ->selectRaw('c.TABLE_NAME AS t')
            ->pluck('t')
            ->all();

        $tables = array_values(array_unique([...$scoped, ...$loose]));
        sort($tables);
        $owned = array_keys(self::OWNERS);
        sort($owned);

        $this->assertSame($owned, $tables, '🛑 a table names a project without a cascading key and no purge owner is written down for it');
    }
}
