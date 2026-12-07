<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

use App\Notifications\NotificationEvent;
use App\Support\DataClassification;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * §8.18.4's subscription model, suppression list and digest queue.
 *
 * 🛑 §8.18.1 asks for "a per-user **and** per-project subscription model", and
 * §8.18.4 for "a preference centre, digests, unsubscribe handling and bounce
 * handling". Phase 33 found the catalogue ({@see NotificationEvent}, fourteen
 * cases) complete and the model behind it absent: `BuildGovernor` mailed
 * `ProjectOwners::of()` directly, so every project owner received every
 * build failure and nobody could say otherwise. That is not a preference
 * centre with no page — it is a preference centre with nowhere to store an
 * answer.
 *
 * 🛑 **Recipient lists are personal data with their own retention (§8.22.8),**
 * which is why `notification_suppressions` holds an address and why every
 * column here carries an erasure class rather than `not_applicable`.
 */
return new class extends Migration
{
    public function up(): void
    {
        /*
         * One row is one answer to "send me X about Y over Z". Nullable
         * columns are deliberate wildcards rather than unknowns, and each
         * means something an operator would say out loud:
         *
         *   project_id NULL  — every project in this organisation
         *   event      NULL  — every event in the catalogue
         *
         * 🛑 Stored as opt-IN rows with no "off" state, which is the choice
         * worth defending: a table of negative rows ("not this one") cannot
         * express "only this one" without also enumerating every event that
         * exists today, so a case added in a later phase would silently start
         * mailing people who had opted out of everything. An absent row is
         * silence, and silence is the fail-closed answer for a notification.
         */
        Schema::create('notification_subscriptions', function (Blueprint $table): void {
            $table->uuidKey();
            $table->uuidForeign('organisation_id');
            $table->uuidForeign('user_id');
            $table->uuidForeign('project_id', nullable: true);

            /*
             * The catalogue name, not an enum column: §8.18.1's list grows,
             * and a schema migration per event is how a catalogue stops
             * growing. Validated against {@see NotificationEvent} at write
             * time, where the enum is the authority.
             */
            $table->string('event', 64)->nullable();

            /*
             * §8.18.3's channels. An enum here because the channel set is a
             * property of the application's code — a row naming a channel with
             * no transport is a notification that silently goes nowhere, which
             * is §8.18.5's whole complaint one layer in.
             *
             * Three and not five. §8.18.3 names Slack and Teams separately, but
             * they are the webhook channel with a different body shape; see
             * {@see NotificationChannel::Webhook} for why a second URL column
             * would be a second egress path.
             */
            $table->enum('channel', ['mail', 'webhook', 'log']);

            /*
             * §8.18.4's digests, per subscription rather than per user: an
             * operator wants build failures immediately and the weekly
             * domain-expiry round-up on Mondays, and a single per-user cadence
             * forces them to choose which one is wrong.
             */
            $table->enum('digest', ['immediate', 'daily', 'weekly'])->default('immediate');

            $table->timestamps();

            /*
             * 🛑 The uniqueness that makes a preference centre idempotent: one
             * answer per (user, project, event, channel). Without it a
             * double-clicked toggle is two rows and two emails, and the second
             * is the one nobody can find to delete.
             *
             * MySQL treats NULLs as distinct in a unique index, so the two
             * wildcards are *not* protected by it — the application resolves
             * them through one method, and a test asserts the resolution
             * rather than the index.
             */
            $table->unique(
                ['user_id', 'project_id', 'event', 'channel'],
                'notification_subscriptions_answer_unique',
            );

            $table->index(['organisation_id', 'event'], 'notification_subscriptions_event_index');
            $table->index(['digest', 'id'], 'notification_subscriptions_digest_index');
        });

        /*
         * §8.18.4's unsubscribe and bounce handling, in one table because they
         * are one question at send time: "may this address be written to?"
         *
         * 🛑 Separate from `notification_subscriptions` on purpose. A bounce
         * must not delete a subscription — the operator did ask for the mail,
         * and silently losing the request means that fixing the mailbox does
         * not restore the notification and nobody remembers why. Suppression
         * is a layer the send path consults and an operator can clear.
         */
        Schema::create('notification_suppressions', function (Blueprint $table): void {
            $table->uuidKey();

            /*
             * NULL for an installation-wide suppression: a hard bounce is a
             * fact about a mailbox, not about a tenant, and the same address
             * may be a member of several organisations.
             */
            $table->uuidForeign('organisation_id', nullable: true);

            /*
             * 🛑 The address in clear, and §8.22.8 is why that is a decision
             * rather than laziness: a hash would make the send path unable to
             * explain itself ("why did this not arrive") and would make
             * erasure harder, not easier — a hashed row cannot be found by the
             * subject asking for it. Classified `personal`/`subject` below,
             * which is what makes it reachable by §8.22's erasure path.
             */
            $table->string('address', 320);

            /*
             * Why the address is suppressed. `unsubscribed` is the subject's
             * own choice and the strongest; the rest are the transport's
             * verdict.
             */
            $table->enum('reason', ['unsubscribed', 'hard_bounce', 'soft_bounce', 'complaint']);

            /*
             * NULL suppresses every event — which is what an unsubscribe link
             * with no event means, and what a hard bounce always means.
             */
            $table->string('event', 64)->nullable();

            /*
             * A soft bounce expires; a hard bounce and a complaint do not.
             * 🛑 §8.18.4: a mailbox full for a day must not permanently stop a
             * build-failure email, and a permanent failure must not be retried
             * forever — the difference is this column and nothing else.
             */
            $table->timestamp('expires_at')->nullable();

            /* Operator-facing, never parsed: the transport's own words. */
            $table->string('detail', 512)->nullable();

            $table->timestamps();

            $table->unique(['address', 'event', 'reason'], 'notification_suppressions_unique');
            $table->index(['address', 'expires_at'], 'notification_suppressions_lookup_index');
        });

        /*
         * §8.18.4's digests: what has happened to a user since their last one.
         *
         * 🛑 A queue of *facts*, not of rendered messages. A row holds the
         * event and its identifiers, so a digest rendered a day later says
         * what is true then — a stored message body would tell an operator a
         * build is failing that has since recovered, which is worse than
         * saying nothing.
         */
        Schema::create('notification_digest_items', function (Blueprint $table): void {
            $table->uuidKey();
            $table->uuidForeign('organisation_id');
            $table->uuidForeign('user_id');
            $table->uuidForeign('project_id', nullable: true);
            $table->string('event', 64);

            /* §8.22.5's rule applied here: identifiers, codes and references. */
            $table->json('payload');

            /* Which cadence this item is waiting for. */
            $table->enum('digest', ['daily', 'weekly']);

            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            /*
             * The one query the digest worker runs: everything not yet sent,
             * for a cadence, oldest first.
             */
            $table->index(['digest', 'sent_at', 'id'], 'notification_digest_items_due_index');
            $table->index(['user_id', 'sent_at'], 'notification_digest_items_user_index');
        });

        DataClassification::annotate('notification_subscriptions', [
            ['id', 'pseudonymous', 'platform', null, 'surrogate key'],
            ['organisation_id', 'pseudonymous', 'platform', 'organisations', 'tenancy'],
            /*
             * 🛑 `personal`/`subject`: §8.18.4 says recipient lists are
             * personal data. A subscription row is "this person wants to hear
             * about this", which is a statement about the person — so it is
             * erased with them rather than retained as platform data.
             */
            ['user_id', 'personal', 'platform', 'notification_subscriptions', '🛑 §8.18.4: a recipient list is personal data'],
            ['project_id', 'pseudonymous', 'platform', 'projects', 'null means every project'],
            ['event', 'operational', 'platform', null, '§8.18.1 catalogue name; null means every event'],
            ['channel', 'operational', 'platform', null, '§8.18.3 channel'],
            ['digest', 'operational', 'platform', null, '§8.18.4 cadence'],
            ['created_at', 'operational', 'platform', null, null],
            ['updated_at', 'operational', 'platform', null, null],
        ]);

        DataClassification::annotate('notification_suppressions', [
            ['id', 'pseudonymous', 'platform', null, 'surrogate key'],
            ['organisation_id', 'pseudonymous', 'platform', 'organisations', 'null means installation-wide'],
            ['address', 'personal', 'platform', 'notification_suppressions', '🛑 §8.22.8: an email address, in clear so the subject can find it'],
            ['reason', 'operational', 'platform', null, "the subject's choice or the transport's verdict"],
            ['event', 'operational', 'platform', null, 'null suppresses every event'],
            ['expires_at', 'operational', 'platform', null, '🛑 §8.18.4: what separates a full mailbox from a dead one'],
            ['detail', 'operational', 'platform', null, "the transport's own words, never parsed"],
            ['created_at', 'operational', 'platform', null, null],
            ['updated_at', 'operational', 'platform', null, null],
        ]);

        DataClassification::annotate('notification_digest_items', [
            ['id', 'pseudonymous', 'platform', null, 'surrogate key'],
            ['organisation_id', 'pseudonymous', 'platform', 'organisations', 'tenancy'],
            ['user_id', 'personal', 'platform', 'notification_digests', '🛑 §8.18.4: the recipient'],
            ['project_id', 'pseudonymous', 'platform', 'projects', null],
            ['event', 'operational', 'platform', null, '§8.18.1 catalogue name'],
            ['payload', 'pseudonymous', 'platform', null, '§8.22.5: identifiers and codes, never prose'],
            ['digest', 'operational', 'platform', null, 'which cadence this is waiting for'],
            ['sent_at', 'operational', 'platform', null, 'null means still owed'],
            ['created_at', 'operational', 'platform', null, null],
            ['updated_at', 'operational', 'platform', null, null],
        ]);

        /*
         * §8.18.3's chat integrations, as a body shape on the destination
         * that already exists rather than a channel of their own.
         *
         * 🛑 **The reason is §4.3 applied to egress.** A Slack or Teams
         * subscription needs a URL, a retry schedule, a dead-letter queue, a
         * delivery log and a replay — every one of which `webhook_endpoints`
         * and `webhook_deliveries` already carry. A `destination` column on
         * `notification_subscriptions` would have been a second egress path
         * with none of it, and a user-supplied chat URL is §14's SSRF
         * surface, so the forgotten path is the dangerous one. See
         * {@see \App\Notifications\NotificationChannel::Webhook}.
         *
         * `docup` is the signed §8.19.4 envelope; the two chat shapes are
         * {@see \App\Notifications\ChatHookPayload}'s. The signature header
         * is emitted for all three — a chat host ignores it, and an endpoint
         * whose shape is changed must not silently stop being signed.
         */
        Schema::table('webhook_endpoints', function (Blueprint $table): void {
            $table->enum('shape', ['docup', 'slack', 'teams'])
                ->default('docup')
                ->after('events');
        });

        DataClassification::annotate('webhook_endpoints', [
            ['shape', 'operational', 'platform', null, "§8.18.3 body shape; `docup` is §8.19.4's envelope"],
        ]);
    }

    public function down(): void
    {
        DataClassification::forget('webhook_endpoints', ['shape']);

        Schema::table('webhook_endpoints', function (Blueprint $table): void {
            $table->dropColumn('shape');
        });

        DataClassification::forget('notification_digest_items');
        DataClassification::forget('notification_suppressions');
        DataClassification::forget('notification_subscriptions');

        Schema::dropIfExists('notification_digest_items');
        Schema::dropIfExists('notification_suppressions');
        Schema::dropIfExists('notification_subscriptions');
    }
};
