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
 * Two records outlive what they describe.
 *
 * - A hostname's ownership checks (§8.10.6, §20.3: 400 days). Releasing a
 *   hostname deleted the domain at once and cascaded to every check, so the
 *   evidence of who proved control and when was gone with one action (RM-681,
 *   B35-3). The checks now keep their host and lose only the key.
 * - A build's sources (§8.5.1). Purging a disconnected repository cascaded to
 *   the sources of builds still being served, and the ref and commit each was
 *   pinned to were lost (RM-682, B35-5). The sources now keep the repository's
 *   address and lose only the key.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('domain_verification_events', function (Blueprint $table): void {
            $table->dropForeign(['domain_id']);
            $table->string('host', 253)->nullable()->after('domain_id');
        });

        DB::statement('ALTER TABLE `domain_verification_events` MODIFY `domain_id` BINARY(16) NULL');
        DB::statement('UPDATE `domain_verification_events` e JOIN `domains` d ON d.`id` = e.`domain_id` SET e.`host` = d.`host`');

        Schema::table('domain_verification_events', function (Blueprint $table): void {
            $table->foreign('domain_id')->references('id')->on('domains')->nullOnDelete();
        });

        Schema::table('build_sources', function (Blueprint $table): void {
            $table->dropForeign(['repository_id']);
            $table->string('repository_url', 1024)->nullable()->after('repository_id');
        });

        DB::statement('ALTER TABLE `build_sources` MODIFY `repository_id` BINARY(16) NULL');
        DB::statement('UPDATE `build_sources` s JOIN `repositories` r ON r.`id` = s.`repository_id` SET s.`repository_url` = r.`normalised_url`');

        Schema::table('build_sources', function (Blueprint $table): void {
            $table->foreign('repository_id')->references('id')->on('repositories')->nullOnDelete();
        });

        DataClassification::annotate('domain_verification_events', [
            ['host', 'operational', 'not_applicable', null, '§8.10.6: the hostname checked, kept after the domain is released (RM-681)'],
        ]);
        DataClassification::annotate('build_sources', [
            ['repository_url', 'operational', 'not_applicable', null, '§8.5.1: where the source came from, kept after the repository is purged (RM-682)'],
        ]);
    }

    public function down(): void
    {
        DataClassification::forget('domain_verification_events', ['host']);
        DataClassification::forget('build_sources', ['repository_url']);

        Schema::table('domain_verification_events', function (Blueprint $table): void {
            $table->dropForeign(['domain_id']);
        });
        // A check whose domain was released cannot be kept under the old key.
        DB::table('domain_verification_events')->whereNull('domain_id')->delete();
        DB::statement('ALTER TABLE `domain_verification_events` MODIFY `domain_id` BINARY(16) NOT NULL');
        Schema::table('domain_verification_events', function (Blueprint $table): void {
            $table->dropColumn('host');
            $table->foreign('domain_id')->references('id')->on('domains')->cascadeOnDelete();
        });

        Schema::table('build_sources', function (Blueprint $table): void {
            $table->dropForeign(['repository_id']);
        });
        DB::table('build_sources')->whereNull('repository_id')->delete();
        DB::statement('ALTER TABLE `build_sources` MODIFY `repository_id` BINARY(16) NOT NULL');
        Schema::table('build_sources', function (Blueprint $table): void {
            $table->dropColumn('repository_url');
            $table->foreign('repository_id')->references('id')->on('repositories')->cascadeOnDelete();
        });
    }
};
