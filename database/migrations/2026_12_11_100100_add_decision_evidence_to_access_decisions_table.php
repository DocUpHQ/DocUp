<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

use App\Access\DecisionLog;
use App\Support\DataClassification;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 🛑 §8.22.1–§8.22.3's missing fields on `access_decisions` (D2-08).
 *
 * > §8.22.2: "Every **deny** and **challenge** MUST be written in full with a
 * > stable reason code, rule id, policy generation and binding id."
 *
 * The table had the reason code and the rule id. It did not have the policy
 * generation, the binding, §8.22.1's `ip_hash` and user-agent family, or the
 * identifier §8.22.3 puts on the response — so a reader quoting the
 * `X-Request-Id` of a refusal could not be matched to its row, and nothing
 * said which identity provider binding the reader had come through.
 *
 * What {@see DecisionLog} writes into each column, and why the transport facts
 * appear only on denial and challenge rows, is documented there; this file is
 * the shape.
 *
 * 🛑 **One statement, `ALGORITHM=INSTANT`, columns at the end.** §10.9 lists
 * this table as hot: every reader request writes it, and it holds ninety days
 * of daily partitions. A column add that rebuilt it would hold the table for
 * as long as copying every partition takes. INSTANT changes only the data
 * dictionary, and naming the algorithm makes MySQL refuse rather than quietly
 * fall back to a copy — a failed migration is visible, a two-hour lock on the
 * serving path is an outage.
 *
 * **No new index.** The question these columns answer is asked by hand, about
 * a known day ("this refusal, quoted by a reader, yesterday afternoon"), and
 * `decided_on` already prunes that query to one partition. An index would be
 * paid for on every denial written, to speed up a query run a few times a
 * year.
 */
return new class extends Migration
{
    public function up(): void
    {
        /*
         * VARCHAR rather than ENUM for the family, so a family added later is
         * a code change: altering an ENUM's member list on this table would be
         * exactly the rebuild this statement is written to avoid.
         */
        DB::statement(<<<'SQL'
            ALTER TABLE `access_decisions`
              ADD COLUMN `binding_id`        BINARY(16)      NULL,
              ADD COLUMN `policy_generation` BIGINT UNSIGNED NULL,
              ADD COLUMN `ip_hash`           BINARY(32)      NULL,
              ADD COLUMN `user_agent_family` VARCHAR(16)     NULL,
              ADD COLUMN `request_id`        CHAR(32)        NULL,
              ALGORITHM=INSTANT
            SQL);

        DataClassification::annotate('access_decisions', [
            ['binding_id', 'operational', 'not_applicable', 'access_decisions', '§8.22.2: the provider binding the reader came through; no FK'],
            ['policy_generation', 'operational', 'not_applicable', 'access_decisions', '§8.22.2: projects.policy_generation the decision was made under'],
            // 🛑 Pseudonymous, like `subject_hash`: HMAC(daily_salt, ip), and
            // the salt is destroyed daily (§8.17.3), after which no address
            // can be matched to it. The raw address lives only in
            // `security_events` (§8.22.2).
            ['ip_hash', 'pseudonymous', 'not_applicable', 'access_decisions', '🛑 §8.22.1: HMAC(daily_salt, ip); denials and challenges only'],
            ['user_agent_family', 'operational', 'not_applicable', 'access_decisions', '§8.22.1: a closed family, never the header'],
            ['request_id', 'operational', 'not_applicable', 'access_decisions', '§8.22.3: the response X-Request-Id; denials and challenges only'],
        ]);
    }

    public function down(): void
    {
        Schema::table('access_decisions', function (Blueprint $table): void {
            $table->dropColumn(['binding_id', 'policy_generation', 'ip_hash', 'user_agent_family', 'request_id']);
        });

        DataClassification::forget('access_decisions', [
            'binding_id', 'policy_generation', 'ip_hash', 'user_agent_family', 'request_id',
        ]);
    }
};
