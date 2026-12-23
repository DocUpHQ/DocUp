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
 * §8.23.3, §8.23.4 and §8.23.10, as stored (§10.10).
 *
 * - `api_references.nav_json`: §8.23.10's nav fragment for the reference,
 *   computed at ingest from the tree already in memory, so composing a
 *   version never parses a document again.
 * - `builds.openapi_index_generated`: whether `html/index.html` is DocUp's
 *   own list of references (§8.23.3). The chrome re-ingest leaves such a
 *   page out and lets ingest write it again. `INSTANT`, at the end, nullable:
 *   `builds` grows with every build, and NULL reads as "the artifact's own".
 * - `api_reference_settings`: §8.23.4's renderer and §8.23.7's "Try it out"
 *   allowlist. 🛑 Server-side state, never read from a repository (§4.3/3),
 *   so changing it needs no rebuild (G5). One row per project with an empty
 *   `scope_key` holds the project's default; a row keyed
 *   `<component id>/<reference name>` overrides it for one reference.
 *   `scope_key` exists because MySQL lets a unique index hold any number of
 *   NULLs, so a nullable component column could not keep the default unique.
 * - `search_documents.extracted_from` gains `openapi`: §8.23.9's sections
 *   come from the bundle, because a rendered reference holds no text until a
 *   script runs. Appended, so MySQL applies it `INSTANT` on the table §8.16
 *   sized.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            ALTER TABLE `search_documents`
              MODIFY `extracted_from` ENUM('html', 'material', 'sphinx', 'openapi') NOT NULL,
              ALGORITHM=INSTANT
            SQL);

        /*
         * 🛑 Each step below is guarded. MySQL does not roll DDL back, and
         * docup:upgrade sets a short lock wait: a long read on `builds` timed
         * out the ALTER after `nav_json` was added, and every retry then
         * stopped at "Duplicate column name" with maintenance mode on
         * (RM-782, B36-6). Guarded, a retry carries on from where it stopped.
         * MigrationRepeatabilityTest holds later migrations to the rule.
         */
        if (! Schema::hasColumn('api_references', 'nav_json')) {
            Schema::table('api_references', function (Blueprint $table): void {
                $table->json('nav_json')->nullable();
            });
        }

        if (! Schema::hasColumn('builds', 'openapi_index_generated')) {
            DB::statement(<<<'SQL'
                ALTER TABLE `builds`
                  ADD COLUMN `openapi_index_generated` TINYINT(1) NULL,
                  ALGORITHM=INSTANT
                SQL);
        }

        if (! Schema::hasTable('api_reference_settings')) {
            Schema::create('api_reference_settings', function (Blueprint $table): void {
                $table->uuidKey();
                $table->uuidForeign('organisation_id');
                $table->uuidForeign('project_id');
                $table->uuidForeign('component_id', nullable: true);
                $table->string('reference_name', 63)->collation('ascii_bin')->nullable();

                // '' for the project's default, '<component uuid>/<name>' for one reference.
                $table->string('scope_key', 100)->collation('ascii_bin')->default('');

                // NULL inherits: an override with no renderer takes the project's.
                $table->enum('renderer', ['redoc', 'swagger_ui'])->nullable();
                $table->json('try_it_out_origins')->nullable();

                $table->datetime('created_at', 3)->nullable();
                $table->datetime('updated_at', 3)->nullable();

                $table->unique(['project_id', 'scope_key'], 'api_reference_settings_scope_unique');

                $table->foreign('organisation_id')->references('id')->on('organisations')->cascadeOnDelete();
                $table->foreign('project_id')->references('id')->on('projects')->cascadeOnDelete();
                $table->foreign('component_id')->references('id')->on('components')->cascadeOnDelete();
            });
        }

        DataClassification::annotate('api_references', [
            ['nav_json', 'content', 'content', null, '§8.23.10: tags and operation summaries from the document'],
        ]);

        DataClassification::annotate('builds', [
            ['openapi_index_generated', 'operational', 'not_applicable', null, '§8.23.3: html/index.html is DocUp\'s list of references; NULL is the artifact\'s own'],
        ]);

        DataClassification::annotate('api_reference_settings', [
            ['id', 'operational', 'not_applicable', null, null],
            ['id_text', 'derived', 'not_applicable', null, 'generated view of id'],
            ['organisation_id', 'operational', 'not_applicable', null, 'tenancy key (§8.2.1)'],
            ['project_id', 'operational', 'not_applicable', null, null],
            ['component_id', 'operational', 'not_applicable', null, 'NULL on the project default'],
            ['reference_name', 'content', 'content', null, '§8.23.1: the file name the author chose'],
            ['scope_key', 'operational', 'not_applicable', null, "'' or <component id>/<name>; keeps the default unique"],
            ['renderer', 'operational', 'not_applicable', null, '§8.23.4: server-side, never from the repository'],
            ['try_it_out_origins', 'operational', 'not_applicable', null, '🛑 §8.23.7: server-side, never from the document servers'],
            ['created_at', 'operational', 'not_applicable', null, null],
            ['updated_at', 'operational', 'not_applicable', null, null],
        ]);
    }

    public function down(): void
    {
        DataClassification::forget('api_reference_settings');
        DataClassification::forget('builds', ['openapi_index_generated']);
        DataClassification::forget('api_references', ['nav_json']);

        Schema::dropIfExists('api_reference_settings');

        Schema::table('builds', function (Blueprint $table): void {
            $table->dropColumn('openapi_index_generated');
        });

        Schema::table('api_references', function (Blueprint $table): void {
            $table->dropColumn('nav_json');
        });

        DB::statement("DELETE FROM `search_documents` WHERE `extracted_from` = 'openapi'");
        DB::statement(<<<'SQL'
            ALTER TABLE `search_documents`
              MODIFY `extracted_from` ENUM('html', 'material', 'sphinx') NOT NULL
            SQL);
    }
};
