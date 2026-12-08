<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

use App\Logging\RequestId;
use App\Support\DataClassification;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * §15.1's request identifier, carried from the web process to the build log.
 *
 * 🛑 This column is the whole mechanism, and it is worth saying why it has to
 * be one. §15.1 asks for "a request identifier propagated **into** build
 * logs". The request that triggers a build and the build that runs it are in
 * **different operating-system processes**, usually on different containers
 * and minutes apart: a webhook arrives at php-fpm, a row is written, and a
 * queue worker picks it up later. There is no ambient channel between them —
 * no thread-local, no header, no shared memory — so the identifier travels the
 * only way anything else travels between those two processes, which is the
 * row they both read.
 *
 * `char(32)`, fixed, because the value is `bin2hex(random_bytes(16))`: the same
 * shape as a build id so that one grep pattern finds either in an aggregator.
 * Nullable for one reason only: every row written before this migration has no
 * identifier, and inventing one would be a lie. Every row written after it has
 * one, including §8.5.3's `schedule` and `poll` triggers — a scheduler run
 * is one unit of work with one identifier, so "which run queued this build"
 * stays answerable.
 *
 * 🛑 NOT indexed. An operator searching by identifier searches their log
 * aggregator, where the identifier is on every line; the column exists so the
 * worker can read it from the row it already loaded by primary key. An index
 * here would cost a write on every build request to serve a query nobody makes.
 * {@see RequestId}
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('build_requests', function (Blueprint $table): void {
            $table->char('request_id', 32)->nullable()->after('requested_by');
        });

        DataClassification::annotate('build_requests', [
            /*
             * `operational`, not `pseudonymous`. The identifier is minted per
             * request from a CSPRNG and is never derived from the caller — it
             * cannot be linked back to a person without the logs that already
             * record far more, and it is not a stable handle for anybody. Were
             * it derived from a session or an address it would be pseudonymous
             * and would then need an erasure target (§20.3), which is the
             * second reason it is random: a correlation identifier that
             * outlives a deletion request is a liability.
             */
            ['request_id', 'operational', 'not_applicable', null, '§15.1 correlation identifier; propagated into the build log'],
        ]);
    }

    public function down(): void
    {
        DataClassification::forget('build_requests', ['request_id']);

        Schema::table('build_requests', function (Blueprint $table): void {
            $table->dropColumn('request_id');
        });
    }
};
