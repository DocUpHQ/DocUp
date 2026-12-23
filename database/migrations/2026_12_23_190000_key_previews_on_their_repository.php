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
 * §8.20.4: a preview belongs to its repository, not to a name (RM-587).
 *
 * Previews were found by provider and `owner/name`. A renamed repository's
 * `closed` delivery carried the new name and closed nothing, so the preview
 * stayed on its public address for ever; two repositories with one name on
 * two hosts of one provider closed each other's previews; and a generic
 * sender, whose name is free text, could close any. The row now records the
 * repository, filled in for existing rows from the integration that delivered
 * them, and the unique key is the repository's. The name is kept for display
 * and for the provider's API, and refreshed from each delivery.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('version_previews', function (Blueprint $table): void {
            $table->uuidForeign('repository_id', nullable: true);
            $table->foreign('repository_id')->references('id')->on('repositories')->nullOnDelete();
        });

        DB::statement(
            'UPDATE version_previews vp JOIN webhook_integrations wi ON wi.id = vp.integration_id '
            .'SET vp.repository_id = wi.repository_id WHERE vp.repository_id IS NULL',
        );

        Schema::table('version_previews', function (Blueprint $table): void {
            $table->dropUnique('version_previews_pr_unique');
            $table->unique(['project_id', 'repository_id', 'number'], 'version_previews_repository_pr_unique');
        });

        DataClassification::annotate('version_previews', [
            ['repository_id', 'operational', 'not_applicable', 'preview', '§8.20.4: the repository the pull request is in; what a preview is found by (RM-587)'],
        ]);
    }

    public function down(): void
    {
        DataClassification::forget('version_previews', ['repository_id']);

        Schema::table('version_previews', function (Blueprint $table): void {
            $table->dropUnique('version_previews_repository_pr_unique');
            $table->unique(['project_id', 'provider', 'repository_full_name', 'number'], 'version_previews_pr_unique');
            $table->dropForeign(['repository_id']);
            $table->dropColumn('repository_id');
        });
    }
};
