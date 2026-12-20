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
 * §8.23's API references (§10.10).
 *
 * > "`api_references` — one row per reference in a build: name, OpenAPI
 * > version, title, operation count, and the bundled document's digest and
 * > size. Written at ingest and immutable with its build."
 *
 * Cascades with its build, so §8.8.9's collection of a build takes its
 * references with it. `advisory_findings` is §8.23.2's advisory check, kept so
 * the dashboard can show what the build log said; it never decided anything.
 *
 * `build_outputs.format` gains `openapi`, §8.23.1's output directory. The new
 * member goes at the end, which MySQL applies `INSTANT`: `build_outputs` grows
 * with every build.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            ALTER TABLE `build_outputs`
              MODIFY `format` ENUM('html', 'pdf', 'epub', 'htmlzip', 'nav', 'manifest', 'provenance', 'openapi') NOT NULL,
              ALGORITHM=INSTANT
            SQL);

        Schema::create('api_references', function (Blueprint $table): void {
            $table->uuidKey();
            $table->uuidForeign('organisation_id');
            $table->uuidForeign('build_id');

            // §8.23.1's [a-z0-9][a-z0-9-]{0,62}, checked at ingest.
            $table->string('name', 63)->collation('ascii_bin');
            $table->string('openapi_version', 32)->collation('ascii_bin');
            $table->string('title', 255);
            $table->unsignedInteger('operation_count')->default(0);

            $table->char('bundle_sha256', 64)->collation('ascii_bin');
            $table->unsignedBigInteger('bundle_bytes');
            $table->json('advisory_findings')->nullable();

            $table->datetime('created_at', 3)->nullable();
            $table->datetime('updated_at', 3)->nullable();

            $table->unique(['build_id', 'name'], 'api_references_build_name_unique');

            $table->foreign('organisation_id')->references('id')->on('organisations')->cascadeOnDelete();
            $table->foreign('build_id')->references('id')->on('builds')->cascadeOnDelete();
        });

        DataClassification::annotate('api_references', [
            ['id', 'operational', 'not_applicable', null, null],
            ['id_text', 'derived', 'not_applicable', null, 'generated view of id'],
            ['organisation_id', 'operational', 'not_applicable', null, 'tenancy key (§8.2.1)'],
            ['build_id', 'operational', 'not_applicable', null, 'immutable with its build; cascades with it'],
            ['name', 'content', 'content', null, '§8.23.1: the file name the author chose'],
            ['openapi_version', 'content', 'content', null, "the document's swagger or openapi field"],
            ['title', 'content', 'content', null, "the document's info.title, on one line"],
            ['operation_count', 'operational', 'not_applicable', null, null],
            ['bundle_sha256', 'operational', 'not_applicable', null, 'digest of the bundled document as stored'],
            ['bundle_bytes', 'operational', 'not_applicable', null, null],
            ['advisory_findings', 'content', 'content', null, '§8.23.2: advisory; never blocks publishing'],
            ['created_at', 'operational', 'not_applicable', null, null],
            ['updated_at', 'operational', 'not_applicable', null, null],
        ]);
    }

    public function down(): void
    {
        DataClassification::forget('api_references');

        Schema::dropIfExists('api_references');

        DB::statement("DELETE FROM `build_outputs` WHERE `format` = 'openapi'");
        DB::statement(<<<'SQL'
            ALTER TABLE `build_outputs`
              MODIFY `format` ENUM('html', 'pdf', 'epub', 'htmlzip', 'nav', 'manifest', 'provenance') NOT NULL
            SQL);
    }
};
