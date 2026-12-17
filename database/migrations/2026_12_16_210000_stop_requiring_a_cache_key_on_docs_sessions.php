<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

use App\Operations\ContractLedger;
use App\Support\DataClassification;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A reader's session no longer carries the edge's cache key (RM-279, §8.12.13).
 *
 * Enforcement Tier B was the only reader of `docs_sessions.cache_key_hash`, and
 * it is withdrawn. New sessions leave both columns NULL.
 *
 * 🛑 Nullable and not dropped, because of §10.9's expand/contract rule: the
 * previous release writes these columns on every sign-in, so a rollback onto a
 * schema without them would sign no reader in. They go two minors after the
 * release that stopped writing them, with an entry in
 * {@see ContractLedger}.
 */
return new class extends Migration
{
    /** Let a session be written without a cache key. */
    public function up(): void
    {
        DB::statement(<<<'SQL'
            ALTER TABLE `docs_sessions`
              MODIFY COLUMN `cache_key_hash` CHAR(64) NULL,
              MODIFY COLUMN `cache_key_hash_prefix` VARCHAR(12) NULL
            SQL);

        DataClassification::annotate('docs_sessions', [
            ['cache_key_hash', 'secret', 'not_applicable', null, 'no longer written (RM-279); dropped two minors later, §10.9'],
            ['cache_key_hash_prefix', 'secret', 'not_applicable', null, 'no longer written (RM-279); dropped two minors later, §10.9'],
        ]);
    }

    /**
     * Require the columns again, as the previous release expects.
     *
     * The sessions written without a key get a random one that nobody holds:
     * the column is unique, and a cache key only ever named a cache entry.
     */
    public function down(): void
    {
        DB::statement(<<<'SQL'
            UPDATE `docs_sessions`
               SET `cache_key_hash` = SHA2(RANDOM_BYTES(32), 256),
                   `cache_key_hash_prefix` = 'withdrawn'
             WHERE `cache_key_hash` IS NULL
            SQL);

        DB::statement(<<<'SQL'
            ALTER TABLE `docs_sessions`
              MODIFY COLUMN `cache_key_hash` CHAR(64) NOT NULL,
              MODIFY COLUMN `cache_key_hash_prefix` VARCHAR(12) NOT NULL
            SQL);
    }
};
