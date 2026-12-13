<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

use App\Support\DataClassification;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * §10.8's `permission_epoch`, on the project as well as on the user (Phase 40,
 * RM-79).
 *
 * `users.permission_epoch` has existed since Phase 02 and keys the dashboard
 * session: §8.13.3's "identifier regenerated … on privilege change, with a
 * permission epoch compared on every request". It cannot also key a reader's
 * grant, and that is why this column exists.
 *
 * 🛑 A grant is verified at Tier A with **zero database round-trips**
 * (§8.12.13), and at Tier C by an edge that holds one integer per project from
 * `/.well-known/docup-epochs`. A per-user counter is in neither place: checking
 * it would put a query on every documentation request and a per-user table in
 * the edge feed. A per-project counter is already in both, because the routing
 * snapshot selects the project row and the feed publishes it. So a role change
 * bumps the counter of every project its scope reaches, and §8.12.11's combined
 * epoch gains a third monotonic term. That is what makes a revoked dashboard
 * role deny on the reader's next request rather than when the grant expires.
 *
 * Default 0, not 1, so every project's combined epoch is unchanged by the
 * migration. Grants outstanding at upgrade stay valid, and an epoch moves only
 * when something happens.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('projects', function (Blueprint $table): void {
            /*
             * 🛑 UNSIGNED BIGINT and only ever written as `permission_epoch + 1`
             * by App\Support\Invalidation. Grant::combinedEpoch() depends on
             * that: a sum of counters orders grants only while none of them
             * can go down.
             */
            $table->unsignedBigInteger('permission_epoch')->default(0)->after('identity_epoch');
        });

        DataClassification::annotate('projects', [
            ['permission_epoch', 'operational', 'not_applicable', null, '§10.8: role assignment change; folded into grant ep'],
        ]);
    }

    public function down(): void
    {
        Schema::table('projects', function (Blueprint $table): void {
            $table->dropColumn('permission_epoch');
        });

        DataClassification::forget('projects', ['permission_epoch']);
    }
};
