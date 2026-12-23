<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

use App\Support\DataClassification;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * §8.16.5: where a build was mounted when it was indexed (RM-469).
 *
 * Between a publish and the pass that follows it, the index names a build the
 * live manifest no longer does. This is what finds the same page in the build
 * that replaced it. Null on a row written before this release, which the next
 * pass replaces; until then such a hit is left out, as it always was.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('search_mount_scopes', function (Blueprint $table): void {
            $table->string('mount_path', 255)->nullable()->after('component_mount_id');
        });

        DataClassification::annotate('search_mount_scopes', [
            ['mount_path', 'operational', 'not_applicable', null, '§8.16.5: where the build was mounted when it was indexed'],
        ]);
    }

    public function down(): void
    {
        DataClassification::forget('search_mount_scopes', ['mount_path']);

        Schema::table('search_mount_scopes', function (Blueprint $table): void {
            $table->dropColumn('mount_path');
        });
    }
};
