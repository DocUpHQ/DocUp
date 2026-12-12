<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Every upload-created component's home project, recorded (Phase 40, RM-211).
 *
 * From this release an upload writes a component another project mounts only
 * when the uploading project is the component's home — its
 * `canonical_project_id`, which §10.2 already defines as the cross-reference
 * fallback target — or the uploader is in its owning team. An upload that
 * creates a component now records its project there. This fills it in for
 * components created before, so a project that shares its own component with
 * others keeps publishing it after the upgrade.
 *
 * 🛑 **Only where the old code's own rule already said "this project's".**
 * B-03 (Phase 40) defined a project's degenerate component as the one whose
 * key is the project's slug **and** which a version of the project mounts, and
 * nothing else; a component a team owns is excluded outright, because its
 * team is who writes it. A component none of this matches stays without a
 * home, and is written by its team or while no other project mounts it.
 *
 * Data only. The column exists since Phase 03 and nothing wrote it, so there
 * is no prior value to preserve.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            UPDATE `components` AS c
            JOIN `projects` AS p
              ON p.`organisation_id` = c.`organisation_id`
             AND p.`slug` = c.`key`
            SET c.`canonical_project_id` = p.`id`
            WHERE c.`canonical_project_id` IS NULL
              AND c.`owner_team_id` IS NULL
              AND EXISTS (
                SELECT 1
                FROM `component_mounts` AS m
                JOIN `project_versions` AS v ON v.`id` = m.`project_version_id`
                WHERE m.`component_id` = c.`id`
                  AND v.`project_id` = p.`id`
              )
            SQL);
    }

    /**
     * Nothing to undo. The column is the application's from here on, and a
     * `down()` that cleared it would erase what later uploads wrote as well
     * as what this filled in, with no way to tell the two apart.
     */
    public function down(): void {}
};
