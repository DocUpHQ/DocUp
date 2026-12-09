<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

use App\Support\DataClassification;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * §15.3's "schema semver": which release last upgraded this installation.
 *
 * 🛑 The `migrations` table cannot answer this. It records which migration files
 * have run, which is a different question — two releases can share a migration
 * set, and a release can ship with none at all. §15.3's supported-jump rule needs
 * the version the schema was last brought to, and nothing in the schema held it.
 *
 * 🛑 A LOG, not a single current-version row. A row written before the migrations
 * run and completed after means an upgrade that died half way leaves a row that
 * still says `running` — which is precisely the state an operator needs to see and
 * the state a single mutable row would have hidden. `docup:upgrade` reads the
 * newest `succeeded` row as the version to jump from, and refuses while a
 * `running` row is outstanding.
 *
 * No foreign key to a user. An upgrade is run by whoever holds a shell on the
 * host, who need not be an account in this installation at all, and a nullable
 * key nothing can populate is worse than an honest absence.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('schema_releases', function (Blueprint $table): void {
            $table->uuidKey();

            /*
             * The release being upgraded TO, and the one upgraded FROM.
             *
             * Held as text rather than parsed into three integers because the
             * identifier is what the release process stamped, and an installation
             * upgraded by a build whose stamp this code cannot parse should
             * record the unparseable string rather than discard it. 32 is
             * generous for `MAJOR.MINOR.PATCH-rc.1`.
             */
            $table->string('release', 32);
            $table->string('previous_release', 32)->nullable();

            /*
             * 🛑 `running` is a real outcome and the useful one. It is written
             * before any DDL and only then updated, so a crash, a timeout or a
             * killed container leaves it behind as evidence.
             */
            $table->enum('outcome', ['running', 'succeeded', 'failed']);

            $table->unsignedSmallInteger('migrations_run')->default(0);

            /* The refusal or the failure, as the operator saw it. */
            $table->text('detail')->nullable();

            $table->timestamp('started_at', 3);
            $table->timestamp('finished_at', 3)->nullable();

            $table->timestamps(3);

            $table->index(['outcome', 'started_at'], 'schema_releases_outcome');
            $table->index('started_at', 'schema_releases_started');
        });

        DataClassification::annotate('schema_releases', [
            ['id', 'pseudonymous', 'platform', null, 'surrogate key'],
            ['id_text', 'pseudonymous', 'platform', null, '§9.1.2 operator legibility'],
            ['release', 'operational', 'platform', null, 'the release the schema was brought to'],
            ['previous_release', 'operational', 'platform', null, 'the release it came from'],
            ['outcome', 'operational', 'platform', null, 'running, succeeded or failed'],
            ['migrations_run', 'operational', 'platform', null, null],
            [
                'detail',
                'operational',
                'platform',
                null,
                '🛑 a refusal or failure message. Operator-facing text only - no row data, no credentials',
            ],
            ['started_at', 'operational', 'platform', null, null],
            ['finished_at', 'operational', 'platform', null, null],
            ['created_at', 'operational', 'platform', null, null],
            ['updated_at', 'operational', 'platform', null, null],
        ]);
    }

    public function down(): void
    {
        DataClassification::forget('schema_releases');

        Schema::dropIfExists('schema_releases');
    }
};
