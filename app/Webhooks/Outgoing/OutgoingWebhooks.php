<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Webhooks\Outgoing;

use App\Audit\ActorType;
use App\Audit\Audit;
use App\Auth\OrganisationContext;
use App\Egress\EgressRefused;
use App\Egress\HardenedEgressClient;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Notifications\ChatHookPayload;
use App\Notifications\NotificationEvent;
use App\Notifications\Notifications;
use App\Support\Uuid;
use App\Webhooks\Outgoing\Jobs\DeliverWebhook;
use Illuminate\Support\Facades\DB;

/**
 * §8.19.4's delivery machinery: one event in, signed bodies out, with
 * retries, exponential backoff, a dead-letter queue and replay.
 *
 * > "Outgoing webhooks MUST be signed (`X-DocUp-Signature`, HMAC-SHA256 over
 * > the raw body, with a rotating secret), delivered through the hardened
 * > egress client, with retries, exponential backoff, a dead-letter queue, a
 * > delivery log and replay."
 *
 * 🛑 **Every byte leaves through {@see HardenedEgressClient}**, which is
 * §8.3.9's sole-call-site rule and names outgoing webhooks explicitly as one
 * of the paths it exists for. A webhook destination is the purest SSRF
 * primitive an application can offer — an operator-supplied URL that the
 * server fetches on a schedule, carrying data — so the scheme allowlist, the
 * resolve-then-pin, the private-address denial and the redirect refusal are
 * the whole defence. An HTTP client constructed here would be the
 * "unvalidated path written in a hurry for a webhook" that class's own
 * docblock predicts.
 *
 * 🛑 **The retry lives in the row, not in the queue.** Laravel's own retry
 * would re-run the job with no record an attempt happened, so a dead-lettered
 * delivery would have nothing to show an operator and §8.19.4's delivery log
 * would be a log of successes. `attempts`, `next_attempt_at` and `failure`
 * are columns for that reason, and {@see DeliverWebhook} is `tries = 1` — the
 * same division of labour §8.5.16 asks of the build pipeline.
 */
final readonly class OutgoingWebhooks
{
    /**
     * §8.19.4's exponential backoff, as the gaps between attempts.
     *
     * 30s, 2m, 10m, 1h, 6h — five retries after the first attempt, spanning
     * a little under eight hours. The shape is deliberate at both ends: the
     * first retry is fast because the overwhelming majority of failures are a
     * receiver restarting, and the last is long because a receiver that has
     * been down for an hour is usually down for the afternoon, and a tight
     * retry loop against it is indistinguishable from an attack on somebody
     * else's service.
     *
     * 🛑 Not `2 ** $attempt`: a closed-form doubling cannot be read off the
     * page, and the one thing an operator asks of a delivery log is "when
     * will it try again". A list answers that by being a list.
     *
     * @var list<int>
     */
    public const BACKOFF_SECONDS = [30, 120, 600, 3600, 21600];

    /** One first attempt plus one per backoff step, then the dead-letter queue. */
    public const MAX_ATTEMPTS = 6;

    /**
     * Consecutive **dead-lettered deliveries** before the endpoint stops
     * being tried.
     *
     * 🛑 Dead-lettered deliveries, not failed attempts, and the unit is the
     * point. One dead-letter is an event that exhausted every retry in
     * `BACKOFF_SECONDS` — eight hours of trying — so five consecutive ones is a
     * destination that has been unreachable across every event the
     * organisation emitted for days. That is a configuration mistake rather
     * than an outage, and §8.6.14's project auto-disable makes the same
     * judgement for the same reason. Counting attempts instead would
     * auto-disable a receiver for one long lunchtime deploy.
     */
    public const AUTO_DISABLE_AFTER = 5;

    /**
     * How long a `delivering` row may stay claimed before the sweeper takes
     * it back.
     *
     * 🛑 Without this, §8.19.4's retry has a hole the backoff cannot cover: a
     * worker killed between the claim and the response leaves the row
     * `delivering` for ever, where neither the delayed job (there is none
     * yet) nor the due query (which looks for `pending`) will ever see it
     * again. The one case the claim protects against is the one that strands
     * it.
     *
     * Five minutes is sixty times the egress client's five-second timeout
     * (§8.3.9), so a reclaim cannot race a legitimate attempt that is simply
     * slow. The consumed attempt is NOT given back — it happened, and only
     * its outcome is unknown.
     */
    public const STUCK_AFTER_MINUTES = 5;

    /**
     * @param  HardenedEgressClient  $egress  the only way out (§4.3/7)
     * @param  EndpointSecrets  $secrets  the one place an endpoint's signing secret is made, opened
     *                                    or rotated
     * @param  OrganisationContext  $context  reads across organisations
     */
    public function __construct(
        private HardenedEgressClient $egress,
        private EndpointSecrets $secrets,
        private OrganisationContext $context,
    ) {}

    /**
     * Fan one event out to every endpoint subscribed to it.
     *
     * 🛑 **Two independent gates, and neither substitutes for the other.**
     * {@see NotificationEvent::deliverableToWebhook()} decides whether this
     * event may ever leave over a webhook (§8.18.3), and
     * {@see WebhookEndpoint::subscribesTo()} decides whether this destination
     * asked for it. {@see Endpoints} refuses a non-deliverable event at the
     * write, so the first gate should be unreachable — it is here anyway,
     * because "should be unreachable" is a property of today's call sites and
     * a row can also arrive by import, by fixture or by a hand-written SQL
     * statement during an upgrade.
     *
     * @param  array<string, mixed>  $data  event-specific identifiers
     * @return list<WebhookDelivery> one per destination, already queued
     */
    public function queue(
        NotificationEvent $event,
        string $organisationId,
        ?string $projectId = null,
        array $data = [],
    ): array {
        if (! $event->deliverableToWebhook()) {
            return [];
        }

        /*
         * Across all organisations and then filtered by hand, because the
         * caller is usually a worker with no tenant set — the shape
         * {@see \App\Builds\Jobs\RunBuild} uses, and for the same reason: the
         * tenant is a property of the thing being looked up, not of the
         * process doing the looking.
         */
        /** @var list<WebhookEndpoint> $endpoints */
        $endpoints = $this->context->acrossAllOrganisations(
            fn (): array => array_values(
                WebhookEndpoint::query()
                    ->where('organisation_id', $organisationId)
                    ->where('state', 'active')
                    ->orderBy('id')
                    ->get()
                    ->all(),
            ),
        );

        $queued = [];

        foreach ($endpoints as $endpoint) {
            if (! $this->reaches($endpoint, $event, $projectId)) {
                continue;
            }

            $queued[] = $this->enqueue($endpoint, $event, $projectId, $data);
        }

        return $queued;
    }

    /**
     * One attempt at one delivery.
     *
     * 🛑 **Claimed with a conditional UPDATE**, not a read-then-write. The
     * sweeper and the queue worker both look for due deliveries, so without
     * the claim a delivery whose job was slow would be sent twice — and the
     * receiver's defence against a duplicate is the delivery id, which both
     * copies would share. The claim makes the duplicate impossible rather
     * than harmless.
     */
    public function attempt(WebhookDelivery $delivery): void
    {
        $claimed = $this->context->acrossAllOrganisations(
            fn (): int => WebhookDelivery::query()
                ->whereKey($delivery->id)
                ->where('state', 'pending')
                /*
                 * 🛑 Due, too (RM-584). The sweeper queues a job for a due
                 * delivery every minute, so a worker busy with a build
                 * collected several, and each claimed the row the moment the
                 * last had set it pending again: six attempts in seconds, not
                 * seven hours, and the endpoint paused.
                 */
                ->where(static fn ($due) => $due->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))
                ->where('attempts', '<', self::MAX_ATTEMPTS)
                ->update([
                    'state' => 'delivering',
                    'attempts' => DB::raw('attempts + 1'),
                    'last_attempt_at' => now(),
                    'updated_at' => now(),
                ]),
        );

        if ($claimed === 0) {
            // Another worker has it, or it is already terminal.
            return;
        }

        $delivery->refresh();

        /** @var WebhookEndpoint|null $endpoint */
        $endpoint = $this->context->acrossAllOrganisations(
            fn (): ?WebhookEndpoint => WebhookEndpoint::query()->find($delivery->endpoint_id),
        );

        if (! $endpoint instanceof WebhookEndpoint) {
            // The destination was removed between enqueue and execution. The
            // cascade will take this row too; nothing to attempt meanwhile.
            return;
        }

        if (! $endpoint->isActive()) {
            $this->deadLetter($delivery, 'webhook.endpoint_disabled', null);

            return;
        }

        $body = $delivery->body;

        /*
         * 🛑 A secret no key can open is a failed attempt, counted like any
         * other (RM-585). It threw past the claim, the sweeper set the row
         * pending again five minutes later, and it was tried for ever: never
         * dead-lettered, never counted against the endpoint, and in a day
         * past the attempts column's range. A restored backup or a rotated
         * APP_KEY is how it happens.
         */
        try {
            $secret = $this->secrets->open($endpoint);
            $previous = $this->secrets->openPrevious($endpoint);
        } catch (\RuntimeException) {
            $this->recordFailure($delivery, $endpoint, 'webhook.secret_unreadable', null);

            return;
        }

        try {
            $response = $this->egress->post(
                $endpoint->url,
                $body,
                [
                    'Content-Type' => 'application/json',
                    Signature::HEADER => Signature::header($body, $secret, $previous),
                    Signature::EVENT_HEADER => $delivery->event,
                    Signature::DELIVERY_HEADER => Uuid::toText($delivery->id),
                ],
            );
        } catch (EgressRefused $refused) {
            /*
             * 🛑 The egress identifier is recorded verbatim, not flattened
             * into "failed". `egress.address_denied` tells an operator their
             * receiver resolves to a private address and will never work;
             * `egress.timeout` tells them to look at the receiver. One of
             * those is a configuration error and the other is an outage, and
             * a delivery log that called both "failed" would make the
             * difference somebody's guess.
             */
            $this->recordFailure($delivery, $endpoint, $refused->identifier(), null);

            return;
        }

        if ($response->status >= 200 && $response->status < 300) {
            $this->succeed($delivery, $endpoint, $response->status);

            return;
        }

        /*
         * 🛑 410 Gone is the receiver saying "stop": the resource that was
         * consuming these is retired. Retrying it on the full schedule would
         * be arguing with an answer, so it dead-letters at once — still
         * visible, still replayable once somebody has fixed the far end, and
         * not costing six more requests to a URL that has told us it is dead.
         */
        if ($response->status === 410) {
            $this->penalise($endpoint);
            $this->deadLetter($delivery, 'webhook.delivery_endpoint_gone', $response->status);

            return;
        }

        $this->recordFailure($delivery, $endpoint, 'webhook.delivery_status_rejected', $response->status);
    }

    /**
     * §8.19.4's replay, as a new delivery pointing at the one it repeats.
     *
     * 🛑 Only a dead-lettered delivery may be replayed. A `delivered` one
     * would be a deliberate duplicate — the receiver has already acted on it
     * — and a `pending` one is going to be tried anyway, so a replay would be
     * the double delivery {@see self::attempt()}'s claim exists to prevent.
     *
     * @throws EndpointRefused
     */
    public function replay(WebhookDelivery $delivery, ?string $actorId = null): WebhookDelivery
    {
        // §8.22.4 (RM-521): the change and its audit event commit together, or neither does.
        return DB::transaction(function () use ($delivery, $actorId): WebhookDelivery {
            if (! $delivery->isDeadLettered()) {
                throw EndpointRefused::of(EndpointRejection::DeliveryNotReplayable, $delivery->state);
            }

            /** @var WebhookEndpoint|null $endpoint */
            $endpoint = $this->context->acrossAllOrganisations(
                fn (): ?WebhookEndpoint => WebhookEndpoint::query()->find($delivery->endpoint_id),
            );

            if (! $endpoint instanceof WebhookEndpoint) {
                throw EndpointRefused::of(EndpointRejection::DeliveryNotReplayable, 'endpoint_deleted');
            }

            /*
             * 🛑 A replay re-sends the stored bytes, so its signature is
             * recomputed from the CURRENT secret over the SAME body. That is the
             * useful combination: a delivery that dead-lettered because the
             * receiver was rejecting a stale secret replays successfully after a
             * rotation, without the body changing to say something else happened.
             */
            $replay = new WebhookDelivery;

            $replay->forceFill([
                'id' => Uuid::v7(),
                'organisation_id' => $delivery->organisation_id,
                'endpoint_id' => $delivery->endpoint_id,
                'event' => $delivery->event,
                'body' => $delivery->body,
                'state' => 'pending',
                'attempts' => 0,
                'next_attempt_at' => now(),
                'replay_of_id' => $delivery->id,
            ])->save();

            Audit::record(
                action: 'webhook.delivery.replayed',
                actorType: $actorId === null ? ActorType::System : ActorType::User,
                organisationId: $delivery->organisation_id,
                actorId: $actorId,
                subjectType: 'webhook_delivery',
                subjectId: $replay->id,
                payload: ['replay_of' => Uuid::toText($delivery->id), 'event' => $delivery->event],
            );

            DeliverWebhook::dispatch($replay->id);

            return $replay;
        });
    }

    /**
     * Dispatch every delivery whose next attempt is due.
     *
     * 🛑 The self-healing half of §8.19.4's retry. A job dispatched with a
     * six-hour delay is a job that can be lost — a queue flushed, a worker
     * killed, a Valkey restart — and a delivery whose job vanished would sit
     * `pending` for ever with a `next_attempt_at` in the past, which is a
     * silent failure of the thing retries exist to prevent. The row is the
     * source of truth and this is what reads it.
     *
     * @return int how many were dispatched
     */
    public function drainDue(int $limit = 250): int
    {
        /*
         * 🛑 First, take back the rows a dead worker is still holding. The
         * claim in `attempt()` makes a double delivery impossible; this is
         * what keeps it from making a lost one permanent.
         */
        $this->context->acrossAllOrganisations(
            fn (): int => WebhookDelivery::query()
                ->where('state', 'delivering')
                ->where('last_attempt_at', '<', now()->subMinutes(self::STUCK_AFTER_MINUTES))
                // 🛑 One that has had all its attempts ends here (RM-585), not in another one.
                ->where('attempts', '>=', self::MAX_ATTEMPTS)
                ->update([
                    'state' => 'dead',
                    'next_attempt_at' => null,
                    'dead_lettered_at' => now(),
                    'failure' => 'webhook.delivery_attempt_abandoned',
                    'updated_at' => now(),
                ]),
        );

        $this->context->acrossAllOrganisations(
            fn (): int => WebhookDelivery::query()
                ->where('state', 'delivering')
                ->where('last_attempt_at', '<', now()->subMinutes(self::STUCK_AFTER_MINUTES))
                ->update([
                    'state' => 'pending',
                    'next_attempt_at' => now(),
                    'failure' => 'webhook.delivery_attempt_abandoned',
                    'updated_at' => now(),
                ]),
        );

        /** @var list<WebhookDelivery> $due */
        $due = $this->context->acrossAllOrganisations(
            fn (): array => array_values(
                WebhookDelivery::query()
                    ->where('state', 'pending')
                    ->where('next_attempt_at', '<=', now())
                    ->orderBy('next_attempt_at')
                    ->limit($limit)
                    ->get()
                    ->all(),
            ),
        );

        foreach ($due as $delivery) {
            DeliverWebhook::dispatch($delivery->id);
        }

        return count($due);
    }

    /**
     * Whether this endpoint should receive this event.
     *
     * The project rule: an organisation-wide endpoint receives everything it
     * subscribed to; a project-scoped one receives only events that name its
     * project, and never an event that is not about a project at all
     * ({@see NotificationEvent::isProjectScoped()} says which those are).
     */
    private function reaches(WebhookEndpoint $endpoint, NotificationEvent $event, ?string $projectId): bool
    {
        if (! $endpoint->subscribesTo($event)) {
            return false;
        }

        if ($endpoint->project_id === null) {
            return true;
        }

        return $event->isProjectScoped() && $endpoint->project_id === $projectId;
    }

    /** @param array<string, mixed> $data */
    private function enqueue(
        WebhookEndpoint $endpoint,
        NotificationEvent $event,
        ?string $projectId,
        array $data,
    ): WebhookDelivery {
        $deliveryId = Uuid::v7();

        $delivery = new WebhookDelivery;

        $delivery->forceFill([
            'id' => $deliveryId,
            'organisation_id' => $endpoint->organisation_id,
            'endpoint_id' => $endpoint->id,
            'event' => $event->value,
            /*
             * Encoded here, once, with the delivery id already decided —
             * which is why the id is generated above rather than left to the
             * model. The body names the delivery it is, so a receiver's
             * idempotency key is inside the bytes it verified.
             */
            /*
             * 🛑 The shape decides the bytes and nothing else. §8.18.3's
             * chat integrations are this same delivery with a third party's
             * JSON in it — same hardened client, same retry schedule, same
             * dead-letter queue, same replay — which is why the choice is
             * made here, at the one place a body is built, rather than in a
             * channel of its own that would have had to repeat all four.
             */
            'body' => $endpoint->shape->isChatHook()
                ? (string) json_encode(
                    ChatHookPayload::forShape($endpoint->shape, $event, $data),
                    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
                )
                : NotificationPayload::encode(
                    $event,
                    $deliveryId,
                    $endpoint->organisation_id,
                    $projectId,
                    $data,
                ),
            'state' => 'pending',
            'attempts' => 0,
            'next_attempt_at' => now(),
        ])->save();

        DeliverWebhook::dispatch($deliveryId);

        return $delivery;
    }

    private function succeed(WebhookDelivery $delivery, WebhookEndpoint $endpoint, int $status): void
    {
        $delivery->forceFill([
            'state' => 'delivered',
            'delivered_at' => now(),
            'response_status' => $status,
            'next_attempt_at' => null,
            'failure' => null,
        ])->save();

        $endpoint->forceFill([
            'consecutive_failures' => 0,
            'last_delivery_at' => now(),
            'last_success_at' => now(),
        ])->save();
    }

    /**
     * One failed attempt: back off, or dead-letter if the attempts are spent.
     */
    private function recordFailure(
        WebhookDelivery $delivery,
        WebhookEndpoint $endpoint,
        string $failure,
        ?int $status,
    ): void {
        // Every attempt touches this, successful or not: an endpoint whose
        // `last_delivery_at` is recent and whose `last_success_at` is not is
        // exactly the silently-dead destination an operator wants surfaced.
        $endpoint->forceFill(['last_delivery_at' => now()])->save();

        $attempts = $delivery->attempts;

        if ($attempts >= self::MAX_ATTEMPTS) {
            $this->penalise($endpoint);
            $this->deadLetter($delivery, $failure, $status);

            return;
        }

        /*
         * `$attempts - 1` because the first attempt has already been counted
         * by the claim: one failed attempt waits BACKOFF_SECONDS[0].
         */
        $delay = self::BACKOFF_SECONDS[$attempts - 1] ?? self::BACKOFF_SECONDS[count(self::BACKOFF_SECONDS) - 1];

        $delivery->forceFill([
            'state' => 'pending',
            'failure' => $failure,
            'response_status' => $status,
            'next_attempt_at' => now()->addSeconds($delay),
        ])->save();

        /*
         * Dispatched with the delay as well as left for the sweeper, so a
         * retry is prompt when the queue is healthy and still happens when it
         * is not. The claim in {@see self::attempt()} is what makes the
         * belt-and-braces safe.
         */
        DeliverWebhook::dispatch($delivery->id)->delay(now()->addSeconds($delay));
    }

    /** 🛑 §8.19.4's dead-letter queue: a terminal state a replay reads from. */
    private function deadLetter(WebhookDelivery $delivery, string $failure, ?int $status): void
    {
        $delivery->forceFill([
            'state' => 'dead',
            'failure' => $failure,
            'response_status' => $status,
            'next_attempt_at' => null,
            'dead_lettered_at' => now(),
        ])->save();
    }

    /**
     * Count a whole delivery lost against the endpoint, and auto-disable it
     * once the destination has clearly stopped existing.
     *
     * 🛑 Deliberately **not** called when the endpoint was already disabled:
     * a disabled destination's queue draining into the dead-letter queue is
     * housekeeping, and penalising it would make the counter a record of how
     * long it has been switched off.
     */
    private function penalise(WebhookEndpoint $endpoint): void
    {
        $failures = $endpoint->consecutive_failures + 1;
        $pausing = $failures >= self::AUTO_DISABLE_AFTER && $endpoint->state !== 'auto_disabled';

        /*
         * 🛑 A pause is audited, with the change, and its organisation's
         * owners are told. It was neither, so later events left no delivery
         * row to replay and nobody knew when they stopped (RM-793, B16-10).
         * The host and not the address, which may carry a token.
         */
        DB::transaction(function () use ($endpoint, $failures, $pausing): void {
            $endpoint->forceFill([
                'consecutive_failures' => $failures,
                'last_delivery_at' => now(),
                'state' => $failures >= self::AUTO_DISABLE_AFTER ? 'auto_disabled' : $endpoint->state,
            ])->save();

            if ($pausing) {
                Audit::record(
                    action: 'webhook.endpoint.auto_disabled',
                    actorType: ActorType::System,
                    organisationId: $endpoint->organisation_id,
                    subjectType: 'webhook_endpoint',
                    subjectId: $endpoint->id,
                    payload: ['consecutive_failures' => $failures, 'host' => (string) parse_url($endpoint->url, PHP_URL_HOST)],
                );
            }
        });

        if ($pausing) {
            app(Notifications::class)->dispatch(
                event: NotificationEvent::WebhookEndpointDisabled,
                organisationId: $endpoint->organisation_id,
                data: [
                    'host' => (string) parse_url($endpoint->url, PHP_URL_HOST),
                    'consecutive_failures' => $failures,
                ],
            );
        }
    }
}
