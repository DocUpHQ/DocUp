<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

use App\Support\DataClassification;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The authorisation epoch a mount's generated files were built under (Phase 40,
 * RM-243).
 *
 * §8.12.21 builds `sitemap.xml`, `llms.txt` and `llms-full.txt` "from the
 * authorised view", and until Phase 40 that view was fixed at the last publish.
 * A project made members-only, a version made private or a rule that protects
 * `/internal` all move `projects.authz_epoch` (§10.8), and none of them rebuilt
 * the files: every URL and title they listed stayed public until somebody
 * published again.
 *
 * 🛑 This column is what lets the serving path refuse a stale copy without
 * rebuilding it. The routing snapshot already carries the project's current
 * `authz_epoch` (§8.9.1: no queries on the serving path), so comparing it with
 * the epoch the files were stamped with costs nothing, and a copy built under
 * an older view answers as absent until it is rebuilt.
 *
 * 🛑 Default 0 and **no backfill**, and the second half is the decision. A
 * project whose access never changed is still at epoch 0, so its files match
 * and keep serving. A project whose access has changed at any time is not, so
 * its files answer as absent until a publish, an access change or
 * `php artisan docup:generated-files` rebuilds them. Stamping every existing
 * copy with its project's current epoch would have avoided that, and would
 * have certified as current exactly the copies RM-243 exists to distrust: a
 * project made private before the upgrade would have kept advertising its
 * pages. `docs/operator/docs/upgrading.md` says to run the command.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('domain_mounts', function (Blueprint $table): void {
            $table->unsignedBigInteger('generated_authz_epoch')->default(0)->after('generated_at');
        });

        DataClassification::annotate('domain_mounts', [
            ['generated_authz_epoch', 'operational', 'not_applicable', null, '§8.12.21: the authz_epoch the generated files were built under'],
        ]);
    }

    public function down(): void
    {
        Schema::table('domain_mounts', function (Blueprint $table): void {
            $table->dropColumn('generated_authz_epoch');
        });

        DataClassification::forget('domain_mounts', ['generated_authz_epoch']);
    }
};
