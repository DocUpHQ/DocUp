<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

use App\Support\DataClassification;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * When a build's files were removed (§8.6.7, §8.8.9; RM-441, RM-442).
 *
 * A build that succeeded keeps its row after its files are wiped or collected,
 * and the row went on saying it had succeeded. So a mount could choose it and
 * publish pages that are not there, and the nightly collection looked at it
 * again for ever instead of at the next one.
 *
 * 🛑 `ALGORITHM=INSTANT` and at the end, as the other late columns of `builds`
 * are: the table grows with every build.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            ALTER TABLE `builds`
              ADD COLUMN `artifacts_removed_at` DATETIME(3) NULL,
              ALGORITHM=INSTANT
            SQL);

        DataClassification::annotate('builds', [
            ['artifacts_removed_at', 'operational', 'not_applicable', null, '§8.8.9: when the files went; NULL while they are stored'],
        ]);

        // What the collector took names each build in the audit log.
        DB::statement(<<<'SQL'
            UPDATE `builds`
              JOIN `audit_events` ON `audit_events`.`subject_id` = `builds`.`id`
                                 AND `audit_events`.`subject_type` = 'build'
                                 AND `audit_events`.`action` IN ('artifact.swept', 'artifact.failed_discarded')
               SET `builds`.`artifacts_removed_at` = `audit_events`.`occurred_at`
            SQL);

        /*
         * A wipe names the version alone, and took every build it had then
         * except one that another version was serving.
         */
        DB::statement(<<<'SQL'
            UPDATE `builds`
              JOIN `project_versions` ON `project_versions`.`id` = `builds`.`project_version_id`
               SET `builds`.`artifacts_removed_at` = `project_versions`.`wiped_at`
             WHERE `builds`.`artifacts_removed_at` IS NULL
               AND `builds`.`finished_at` < `project_versions`.`wiped_at`
               AND NOT EXISTS (
                     SELECT 1 FROM `manifest_builds`
                       JOIN `project_versions` AS `serving`
                         ON `manifest_builds`.`manifest_id` IN (`serving`.`published_manifest_id`, `serving`.`previous_manifest_id`)
                      WHERE `manifest_builds`.`build_id` = `builds`.`id`)
            SQL);

        // RM-443: every build said `full`, so nothing told a pull request's from a reviewed one.
        DB::statement(<<<'SQL'
            UPDATE `builds`
              LEFT JOIN `project_versions` ON `project_versions`.`id` = `builds`.`project_version_id`
              LEFT JOIN `build_requests` ON `build_requests`.`id` = `builds`.`build_request_id`
               SET `builds`.`kind` = 'preview'
             WHERE `builds`.`kind` = 'full'
               AND (`project_versions`.`kind` = 'preview' OR `build_requests`.`from_fork` = 1)
            SQL);

        /*
         * RM-444: an upload whose publication was refused was left running,
         * which blocked its version. An upload has no steps, so this touches
         * no build the pipeline is working on. Its files are complete.
         */
        DB::statement(<<<'SQL'
            UPDATE `builds`
               SET `state` = 'success_unpublished', `finished_at` = NOW(3)
             WHERE `state` = 'running'
               AND `started_at` < NOW(3) - INTERVAL 1 HOUR
               AND `file_count` IS NOT NULL
               AND NOT EXISTS (SELECT 1 FROM `build_steps` WHERE `build_steps`.`build_id` = `builds`.`id`)
            SQL);
    }

    public function down(): void
    {
        Schema::table('builds', function (Blueprint $table): void {
            $table->dropColumn('artifacts_removed_at');
        });

        DataClassification::forget('builds', ['artifacts_removed_at']);
    }
};
