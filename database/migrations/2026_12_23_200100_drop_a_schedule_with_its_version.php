<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A schedule for one version goes when that version's row does (§8.5.3).
 *
 * The key was ON DELETE SET NULL, and a null `project_version_id` means "the
 * project's default version". So when the purge removed a deleted v2.1.0, its
 * nightly schedule began building the default version every night, which
 * nobody had asked for (RM-782, B35-8).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('build_schedules', function (Blueprint $table): void {
            $table->dropForeign(['project_version_id']);
            $table->foreign('project_version_id')->references('id')->on('project_versions')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('build_schedules', function (Blueprint $table): void {
            $table->dropForeign(['project_version_id']);
            $table->foreign('project_version_id')->references('id')->on('project_versions')->nullOnDelete();
        });
    }
};
