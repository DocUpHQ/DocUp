<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

use App\Audit\SecurityEvents;
use App\Support\DataClassification;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * §10.6's `security_events`: the one table a raw IP address may live in.
 *
 * > §8.22.2: "Raw IPs MUST exist only in a `security_events` table with a
 * > 7-day default retention."
 *
 * The other two logs are built so that they cannot hold an address:
 * `access_decisions` keeps `HMAC(daily_salt, ip)` for ninety days, and the
 * audit chain hashes opaque identifiers only (§8.22.5). An investigation
 * sometimes needs the address itself — "what else did this source try this
 * week" — and this table is the price of answering that, paid for the shortest
 * time §20.3 allows: seven days by default, thirty at most.
 *
 * 🛑 **A row is a named event, never a request.** {@see SecurityEvents} takes
 * an event from a closed vocabulary, so nothing can start writing an address
 * per page view by passing a new string. Volume is therefore the rate of
 * attacks DocUp recognises, not the rate of traffic.
 *
 * 🛑 **No foreign keys, on purpose.** The evidence must outlive what it is
 * about: a binding deleted the day after it was attacked is exactly when the
 * record of the attack matters. The identifiers are denormalised, as §8.22.1
 * asks of `access_decisions`, and the retention sweep is what ends them.
 *
 * **Not partitioned.** §10.9's hot tables are partitioned because a delete
 * the size of a day of traffic would lock them; this one holds days of
 * *attacks* and is swept by `RetentionSweep`'s bounded batches like the other
 * small classes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('security_events', function (Blueprint $table): void {
            $table->uuidKey();

            // §8.22.13: DATETIME(3), UTC. The sweep and every query key on it.
            $table->datetime('occurred_at', 3);

            /*
             * A stable dotted identifier from `SecurityEvent`, never prose.
             * It is the same string the audit chain records as the refusal's
             * reason code, so the chained event and its address join on it.
             */
            $table->string('event', 64);

            // Denormalised and unconstrained; see the class note.
            $table->binary('organisation_id', 16, true)->nullable();
            $table->string('subject_type', 48)->nullable();
            $table->binary('subject_id', 16, true)->nullable();

            /*
             * The chained `audit_events` row this is the address of. The chain
             * says what happened and keeps it for four hundred days; this row
             * says where it came from and keeps it for seven.
             */
            $table->binary('audit_event_id', 16, true)->nullable();

            /*
             * 🛑 The raw address. 45 characters is the longest textual IPv6
             * form, an IPv4-mapped one included. Validated before it is
             * written, so this column holds an address or nothing.
             */
            $table->string('ip_address', 45)->nullable();

            // §15.1's correlation identifier: the response's `X-Request-Id`.
            $table->char('request_id', 32)->nullable();

            $table->index('occurred_at', 'security_events_occurred_index');
            $table->index(['event', 'occurred_at'], 'security_events_event_index');

            /*
             * "Everything this address did", which is the one question the
             * raw address exists to answer. Without it that question is a
             * scan of the whole window.
             */
            $table->index(['ip_address', 'occurred_at'], 'security_events_address_index');
        });

        DataClassification::annotate('security_events', [
            ['id', 'operational', 'not_applicable', 'security_events', null],
            ['id_text', 'derived', 'not_applicable', 'security_events', 'generated view of id'],
            ['occurred_at', 'operational', 'not_applicable', 'security_events', 'the retention sweep keys on it'],
            ['event', 'operational', 'not_applicable', 'security_events', 'closed vocabulary; the audit reason code it joins'],
            ['organisation_id', 'operational', 'not_applicable', 'security_events', 'no FK: the evidence outlives what it is about'],
            ['subject_type', 'operational', 'not_applicable', 'security_events', null],
            ['subject_id', 'pseudonymous', 'not_applicable', 'security_events', 'opaque reference only, as audit_events.subject_id'],
            ['audit_event_id', 'operational', 'not_applicable', 'security_events', 'the chained event this row is the address of'],
            ['ip_address', 'personal', 'platform', 'security_events', '🛑 §8.22.2: the only place a raw IP exists; §20.3 seven days'],
            ['request_id', 'operational', 'not_applicable', 'security_events', '§15.1 correlation identifier, random per request'],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('security_events');

        DataClassification::forget('security_events', [
            'id', 'id_text', 'occurred_at', 'event', 'organisation_id', 'subject_type',
            'subject_id', 'audit_event_id', 'ip_address', 'request_id',
        ]);
    }
};
