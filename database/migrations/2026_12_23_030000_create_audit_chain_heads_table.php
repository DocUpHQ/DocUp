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
 * One row per audit chain, holding the chain's last event (§8.22.1, RM-440).
 *
 * 🛑 It exists to be locked. An event commits with the change it records
 * (§8.22.4), so whoever writes the next one must wait for that commit and then
 * see it. A row lock does both; the advisory lock this replaces did neither,
 * and two changes at once in one organisation forked the chain.
 *
 * The verifier never reads it. The events carry the proof, and a wrong head
 * only makes the next event fail to link, which the verifier reports.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audit_chain_heads', function (Blueprint $table): void {
            $table->binary('chain_key', 16, true)->primary();
            $table->unsignedBigInteger('sequence')->default(0);
            $table->binary('hash', 32, true)->nullable();
        });

        DataClassification::annotate('audit_chain_heads', [
            ['chain_key', 'operational', 'not_applicable', 'audit_events', 'the organisation, or zeros for the installation'],
            ['sequence', 'derived', 'not_applicable', 'audit_events', 'the last event\'s place in its chain'],
            ['hash', 'derived', 'not_applicable', 'audit_events', 'the last event\'s hash'],
        ]);

        /*
         * Where a chain has already forked, either of the two last events is a
         * true head: the next one links to it and the verifier accepts both.
         */
        DB::statement(
            'INSERT INTO `audit_chain_heads` (`chain_key`, `sequence`, `hash`)
             SELECT `e`.`chain_key`, `e`.`sequence`, MIN(`e`.`hash`)
               FROM `audit_events` AS `e`
               JOIN (SELECT `chain_key`, MAX(`sequence`) AS `last` FROM `audit_events` GROUP BY `chain_key`) AS `h`
                 ON `h`.`chain_key` = `e`.`chain_key` AND `h`.`last` = `e`.`sequence`
              GROUP BY `e`.`chain_key`, `e`.`sequence`',
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_chain_heads');

        DataClassification::forget('audit_chain_heads', ['chain_key', 'sequence', 'hash']);
    }
};
