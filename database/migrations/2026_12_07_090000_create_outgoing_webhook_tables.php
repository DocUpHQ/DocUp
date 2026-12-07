<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

use App\Support\DataClassification;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * §8.19.4's outgoing webhooks: the endpoints and their delivery log.
 *
 * > "Outgoing webhooks MUST be signed (`X-DocUp-Signature`, HMAC-SHA256 over
 * > the raw body, with a rotating secret), delivered through the hardened
 * > egress client, with retries, exponential backoff, a dead-letter queue, a
 * > delivery log and replay."
 *
 * §10 names both tables. Nothing created them, because until Phase 33 there
 * was no event catalogue to deliver and §4.3 forbids a table for a thing that
 * does not exist yet.
 *
 * 🛑 **The two webhook directions are two tables, not one with a flag.**
 * `webhook_integrations` is an *incoming* trigger: a row in it is the
 * authority to start a build, its secret is pasted into somebody else's
 * settings page, and the thing it defends against is a forged delivery
 * (§8.19.3). A row here is an *outbound* destination: its secret proves
 * DocUp's own output, and the thing it defends against is a tampered body at
 * the far end. They share a word and nothing else — one flag column would
 * have meant every query on either side carrying a predicate that, forgotten
 * once, turns a build trigger into a notification sink or vice versa.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('webhook_endpoints', function (Blueprint $table): void {
            $table->uuidKey();
            $table->uuidForeign('organisation_id');

            /*
             * 🛑 Nullable, and that is the scoping decision: an endpoint with
             * no project is organisation-wide and receives every event the
             * organisation emits, while one naming a project receives only
             * that project's. §8.13.6 already makes a token project-scoped or
             * not; this is the same distinction for a destination, so an
             * operator who scoped a token to one project can scope its
             * webhooks the same way rather than discovering that every
             * endpoint sees everything.
             */
            $table->uuidForeign('project_id', nullable: true);

            /*
             * 2048 to match `repositories.clone_url`: the same URL length
             * ceiling, because both are operator-supplied absolute URLs and
             * two different caps would mean the error message depended on
             * which field somebody pasted into.
             */
            $table->string('url', 2048);

            // The operator's own name for the destination, shown in the
            // delivery log so a failing endpoint is identifiable without
            // reading a URL whose path is an opaque token.
            $table->string('label', 191)->nullable();

            /*
             * 🛑 An explicit list, never "all events". A destination that
             * received everything would start receiving events added in later
             * phases without anybody deciding it should — which for a sink
             * that forwards into a chat channel is a disclosure decision made
             * by a release note. {@see \App\Webhooks\Outgoing\Endpoints}
             * refuses an empty list rather than treating it as a wildcard.
             */
            $table->json('events');

            // The §8.3.3 envelope, column for column, so one rotation pass
            // reaches credentials, component variables, incoming webhook
            // secrets and these alike.
            $table->unsignedSmallInteger('envelope_version');
            $table->string('kek_fingerprint', 32);
            $table->binary('wrapped_key', 255, false);
            $table->binary('ciphertext', 1024, false);

            /*
             * 🛑 §8.19.4's "rotating secret" needs somewhere for the OLD
             * secret to live, and this is it.
             *
             * A rotation that simply overwrote the secret would break every
             * receiver between the moment DocUp rotated and the moment a
             * human pasted the new value in at the other end — so the honest
             * choice for an operator would be never to rotate. The old
             * envelope therefore survives for a bounded overlap, during which
             * {@see \App\Webhooks\Outgoing\Signature} emits BOTH signatures
             * and a receiver holding either secret verifies. After
             * `previous_expires_at` the old envelope is cleared, so the
             * window cannot be left open by forgetting about it.
             */
            $table->unsignedSmallInteger('previous_envelope_version')->nullable();
            $table->string('previous_kek_fingerprint', 32)->nullable();
            $table->binary('previous_wrapped_key', 255, false)->nullable();
            $table->binary('previous_ciphertext', 1024, false)->nullable();
            $table->datetime('previous_expires_at', 3)->nullable();

            /*
             * `auto_disabled` is distinct from `disabled` because the
             * operator needs to know which of the two happened: a disabled
             * endpoint is a decision, an auto-disabled one is a destination
             * that has been refusing deliveries long enough that DocUp
             * stopped trying. §8.6.14's project auto-disable makes the same
             * distinction for the same reason.
             */
            $table->enum('state', ['active', 'disabled', 'auto_disabled'])->default('active');

            $table->unsignedSmallInteger('consecutive_failures')->default(0);

            $table->datetime('last_delivery_at', 3)->nullable();
            $table->datetime('last_success_at', 3)->nullable();
            $table->datetime('rotated_at', 3)->nullable();
            $table->datetime('created_at', 3)->nullable();
            $table->datetime('updated_at', 3)->nullable();

            // Finds the rows a KEK rotation pass has not reached, exactly as
            // `webhook_integrations` does.
            $table->index('kek_fingerprint');

            $table->foreign('organisation_id')->references('id')->on('organisations')->cascadeOnDelete();
            $table->foreign('project_id')->references('id')->on('projects')->cascadeOnDelete();
        });

        Schema::create('webhook_deliveries', function (Blueprint $table): void {
            $table->uuidKey();
            $table->uuidForeign('organisation_id');
            $table->uuidForeign('endpoint_id', index: false);

            $table->string('event', 96);

            /*
             * 🛑 **`longText`, not `json`, and the signature is why.** MySQL's
             * `json` type is a normalised binary form: it strips insignificant
             * whitespace and sorts object keys. Reading a payload back out of
             * a `json` column therefore yields bytes that are equivalent to
             * what went in and are not the SAME bytes — and §8.19.4 signs the
             * *raw body*. Stored as text, a replay re-sends byte for byte what
             * the first attempt sent, every attempt of one delivery carries
             * the identical signature, and the delivery log's record of "what
             * we sent" is literally true.
             */
            $table->longText('body');

            $table->unsignedTinyInteger('attempts')->default(0);

            /*
             * `delivering` exists so a delivery picked up by a worker is not
             * picked up again by the sweeper while the first attempt is still
             * on the wire. §8.19.4's dead-letter queue is `dead`: a terminal
             * state a replay reads from, not a separate table, because a
             * second table would be a second place to look for "what happened
             * to that event".
             */
            $table->enum('state', ['pending', 'delivering', 'delivered', 'dead'])->default('pending');

            $table->datetime('next_attempt_at', 3)->nullable();
            $table->datetime('last_attempt_at', 3)->nullable();
            $table->datetime('delivered_at', 3)->nullable();
            $table->datetime('dead_lettered_at', 3)->nullable();

            // The far end's status code, when there was one. Null means the
            // attempt never got a response: a refusal from the egress guard,
            // a timeout, a connection failure.
            $table->unsignedSmallInteger('response_status')->nullable();

            /*
             * A stable identifier, never a message. An `EgressRejection`
             * value or an HTTP status class, so an operator can alert on
             * `egress.address_denied` without parsing prose — §8.1.11's
             * public-contract rule applied to the delivery log.
             */
            $table->string('failure', 64)->nullable();

            /*
             * §8.19.4's replay, as a lineage rather than an edit. A replay is
             * a NEW row pointing at the one it repeats, so the dead-lettered
             * original keeps its attempt history and its failure identifier:
             * an operator asking "did this ever get through, and what did it
             * take" has one chain to read. Resetting the original in place
             * would have destroyed the evidence that it failed at all.
             */
            $table->uuidForeign('replay_of_id', nullable: true);

            $table->datetime('created_at', 3)->nullable();
            $table->datetime('updated_at', 3)->nullable();

            // The sweeper's query: due work, oldest first.
            $table->index(['state', 'next_attempt_at'], 'webhook_deliveries_due');

            // The delivery log for one endpoint, newest first.
            $table->index(['endpoint_id', 'created_at'], 'webhook_deliveries_log');

            $table->foreign('organisation_id')->references('id')->on('organisations')->cascadeOnDelete();
            $table->foreign('endpoint_id')->references('id')->on('webhook_endpoints')->cascadeOnDelete();
            $table->foreign('replay_of_id')->references('id')->on('webhook_deliveries')->nullOnDelete();
        });

        DataClassification::annotate('webhook_endpoints', [
            ['id', 'pseudonymous', 'platform', null, 'surrogate key'],
            ['organisation_id', 'pseudonymous', 'platform', 'organisations', 'tenancy'],
            ['project_id', 'pseudonymous', 'platform', 'projects', 'null means organisation-wide'],
            ['url', 'pseudonymous', 'platform', null, "the operator's own destination"],
            ['label', 'pseudonymous', 'platform', null, "the operator's own name for it"],
            ['events', 'operational', 'not_applicable', null, '🛑 §8.19.4: an explicit list, never a wildcard'],
            ['envelope_version', 'operational', 'not_applicable', null, '§8.3.3 envelope'],
            ['kek_fingerprint', 'operational', 'not_applicable', null, 'finds rows a rotation has not reached'],
            ['wrapped_key', 'secret', 'platform', null, '🛑 the DEK, wrapped'],
            ['ciphertext', 'secret', 'platform', null, '🛑 §8.19.4: the signing secret, sealed'],
            ['previous_envelope_version', 'operational', 'not_applicable', null, 'the rotation overlap'],
            ['previous_kek_fingerprint', 'operational', 'not_applicable', null, 'the rotation overlap'],
            ['previous_wrapped_key', 'secret', 'platform', null, '🛑 the superseded DEK, wrapped'],
            ['previous_ciphertext', 'secret', 'platform', null, '🛑 the superseded secret, sealed'],
            ['previous_expires_at', 'operational', 'not_applicable', null, 'when both signatures stop being sent'],
            ['state', 'operational', 'not_applicable', null, 'auto_disabled is a consequence, not a decision'],
            ['consecutive_failures', 'operational', 'not_applicable', null, 'what auto-disables the endpoint'],
            ['last_delivery_at', 'operational', 'not_applicable', null, null],
            ['last_success_at', 'operational', 'not_applicable', null, 'surfaces a silently dead destination'],
            ['rotated_at', 'operational', 'not_applicable', null, null],
            ['created_at', 'operational', 'not_applicable', null, null],
            ['updated_at', 'operational', 'not_applicable', null, null],
        ]);

        DataClassification::annotate('webhook_deliveries', [
            ['id', 'pseudonymous', 'platform', null, 'surrogate key; also the X-DocUp-Delivery header'],
            ['organisation_id', 'pseudonymous', 'platform', 'organisations', 'tenancy'],
            ['endpoint_id', 'pseudonymous', 'platform', 'webhook_endpoints', null],
            ['event', 'operational', 'not_applicable', null, '§8.18.1 catalogue name'],
            /*
             * 🛑 Classified `pseudonymous`/`platform` because an event body
             * carries identifiers and operator-authored names — a project
             * slug, a version slug, a failure identifier — and §8.22.7's
             * coverage test is what makes erasure provable. It carries no
             * credential: {@see \App\Webhooks\Outgoing\NotificationPayload}
             * builds the body from identifiers and never from a secret.
             */
            ['body', 'pseudonymous', 'platform', null, '🛑 the exact bytes signed and sent'],
            ['attempts', 'operational', 'not_applicable', null, '§8.19.4: bounded by the backoff schedule'],
            ['state', 'operational', 'not_applicable', null, '🛑 dead IS the dead-letter queue'],
            ['next_attempt_at', 'operational', 'not_applicable', null, '§8.19.4: exponential backoff'],
            ['last_attempt_at', 'operational', 'not_applicable', null, null],
            ['delivered_at', 'operational', 'not_applicable', null, null],
            ['dead_lettered_at', 'operational', 'not_applicable', null, null],
            ['response_status', 'operational', 'not_applicable', null, 'null means no response at all'],
            ['failure', 'operational', 'not_applicable', null, '§8.1.11: a stable identifier, never prose'],
            ['replay_of_id', 'pseudonymous', 'platform', 'webhook_deliveries', '§8.19.4: replay as lineage'],
            ['created_at', 'operational', 'not_applicable', null, '§20: the delivery log retention sweeps on this'],
            ['updated_at', 'operational', 'not_applicable', null, null],
        ]);
    }

    public function down(): void
    {
        foreach (['webhook_deliveries', 'webhook_endpoints'] as $tableName) {
            DataClassification::forget($tableName);
            Schema::dropIfExists($tableName);
        }
    }
};
