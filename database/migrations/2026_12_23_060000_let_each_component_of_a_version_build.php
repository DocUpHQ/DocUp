<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * §10.3: at most one queued or running build of each component of a version,
 * where it was one of the whole version (RM-455).
 *
 * In `mount` mode each component of a site has builds of its own (§8.7.12), and
 * a push to a repository that holds two of them starts two. Under the old index
 * the second was refused as already in flight, and never built.
 *
 * The new index is made before the old one goes, so there is no moment without
 * one, and the foreign key on `project_version_id` always has an index to use.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('builds', function (Blueprint $table): void {
            $table->unique(['project_version_id', 'component_id', 'kind', 'inflight'], 'builds_component_inflight_unique');
        });

        Schema::table('builds', function (Blueprint $table): void {
            $table->dropUnique('builds_inflight_unique');
        });
    }

    public function down(): void
    {
        Schema::table('builds', function (Blueprint $table): void {
            $table->unique(['project_version_id', 'kind', 'inflight'], 'builds_inflight_unique');
        });

        Schema::table('builds', function (Blueprint $table): void {
            $table->dropUnique('builds_component_inflight_unique');
        });
    }
};
