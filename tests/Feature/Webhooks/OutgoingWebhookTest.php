<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Webhooks;

use App\Auth\ApiTokens;
use App\Auth\Capability;
use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Builds\Jobs\RunBuild;
use App\Egress\AddressGuard;
use App\Egress\EgressOptions;
use App\Egress\HardenedEgressClient;
use App\Egress\IpAddressClassifier;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Notifications\NotificationAudience;
use App\Notifications\NotificationEvent;
use App\Support\Uuid;
use App\Webhooks\Outgoing\EndpointRefused;
use App\Webhooks\Outgoing\EndpointRejection;
use App\Webhooks\Outgoing\Endpoints;
use App\Webhooks\Outgoing\EndpointSecrets;
use App\Webhooks\Outgoing\Jobs\DeliverWebhook;
use App\Webhooks\Outgoing\OutgoingWebhooks;
use App\Webhooks\Outgoing\Signature;
use App\Webhooks\Outgoing\WebhookShape;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AbuseCorpus;
use Tests\Support\FakeDnsResolver;
use Tests\Support\FakeTransport;
use Tests\TestCase;

/**
 * §8.19.4's outgoing webhooks, and two of Phase 33's exit criteria.
 *
 * > "An external listener verifies the signature header and rejects a
 * > tampered body. A failed delivery retries with backoff and lands in the
 * > dead-letter queue, then replays successfully."
 *
 * 🛑 **The listener derives the signature itself and never calls DocUp's
 * code.** {@see self::listenerVerifies()} is seven lines of
 * `hash_hmac('sha256', $body, $secret)` written from §8.19.4's sentence —
 * because a test that verified by calling {@see Signature::compute()} would
 * pass for any self-consistent scheme, including one no third party could
 * implement. That is the whole content of the criterion: somebody else, with
 * only the secret and the algorithm name, can tell a real body from a
 * tampered one.
 */
final class OutgoingWebhookTest extends TestCase
{
    use DatabaseTransactions;

    private const URL = 'https://hooks.example.test/docup';

    private OrganisationContext $context;

    protected function setUp(): void
    {
        parent::setUp();

        $this->context = app(OrganisationContext::class);

        /*
         * 🛑 The suite's real queue connection is `database`, not the `sync`
         * that `phpunit.xml` declares: PHPUnit 13 removed the attribute that
         * let an `<env>` element overwrite a variable the container has
         * already set, and the note at the top of `phpunit.xml` says so for
         * `DB_DATABASE` — this is the same trap one key over.
         *
         * Named here rather than relied upon, because the delivery tests
         * below need the job to RUN, and a connection that enqueues without
         * running would make every one of them assert that nothing happened.
         * {@see self::test_a_queued_delivery_survives_the_payload_encoder()}
         * is the one test that deliberately uses the real connection.
         */
        config(['queue.default' => 'sync']);
    }

    protected function tearDown(): void
    {
        $this->context->forget();

        parent::tearDown();
    }

    // ------------------------------------------------------ exit criterion one

    public function test_an_external_listener_verifies_the_signature_and_rejects_a_tampered_body(): void
    {
        [$organisation, $project] = $this->tenant();

        $transport = $this->receiverAnswering(200);

        [$endpoint, $secret] = app(Endpoints::class)->create(
            organisationId: $organisation->id,
            url: self::URL,
            events: [NotificationEvent::BuildFailed->value],
        );

        $deliveries = app(OutgoingWebhooks::class)->queue(
            NotificationEvent::BuildFailed,
            $organisation->id,
            $project->id,
            ['project' => $project->slug, 'version' => 'latest'],
        );

        $this->assertCount(1, $deliveries);

        // The sync queue ran the attempt inline, so the request is on the wire.
        $request = $transport->requests[0] ?? null;
        $this->assertIsArray($request, 'nothing reached the transport');
        $this->assertSame('POST', $request['method']);
        $this->assertSame(self::URL, $request['url']);

        $body = (string) $request['body'];
        $header = (string) ($request['headers'][Signature::HEADER] ?? '');

        $this->assertNotSame('', $header, 'no '.Signature::HEADER.' was sent');

        // 🛑 The external listener's whole implementation.
        $this->assertTrue(
            $this->listenerVerifies($body, $header, $secret->reveal()),
            'a listener holding the secret could not verify the body DocUp sent',
        );

        /*
         * 🛑 One byte, inside the first key, so the JSON is still JSON and
         * still parses — a tampered body that failed to parse would be
         * rejected by the parser rather than by the signature, which is the
         * thing being tested. The last byte was replaced before, which
         * dropped the closing brace and contradicted this note (RM-768,
         * B66-5).
         */
        $tampered = (string) preg_replace('/"([a-z])/', '"X', $body, 1);

        $this->assertNotSame($body, $tampered);
        $this->assertNotNull(json_decode($tampered), 'the tampered body must still parse');
        $this->assertFalse(
            $this->listenerVerifies($tampered, $header, $secret->reveal()),
            'a tampered body verified against the signature of the original',
        );

        // The signed bytes are also the stored bytes, which is what makes a
        // replay a replay (§8.19.4).
        $this->assertSame($body, $deliveries[0]->refresh()->body);
        $this->assertSame('delivered', $deliveries[0]->state);
        $this->assertSame(200, $deliveries[0]->response_status);

        // And the unsigned convenience headers agree with the signed body.
        $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($decoded);
        $this->assertSame($decoded['id'], $request['headers'][Signature::DELIVERY_HEADER] ?? null);
        $this->assertSame($decoded['event'], $request['headers'][Signature::EVENT_HEADER] ?? null);
        $this->assertSame(NotificationEvent::BuildFailed->value, $decoded['event']);

        $this->assertSame('active', $endpoint->refresh()->state);
        $this->assertSame(0, $endpoint->consecutive_failures);
    }

    // ------------------------------------------------------ exit criterion two

    public function test_a_failed_delivery_retries_with_backoff_then_dead_letters_and_replays(): void
    {
        Queue::fake();

        /*
         * 🛑 Frozen, and frozen on a whole second.
         *
         * Frozen because the gaps below are otherwise the schedule minus
         * however long the test took. On a whole second because the columns
         * are `DATETIME(3)`: with sub-millisecond precision in `now()`, the
         * stored `next_attempt_at` lands a fraction below the computed one
         * and `diffInSeconds` truncates to one second short — which made this
         * test pass or fail on where in the millisecond it started.
         */
        $this->travelTo(now()->startOfSecond());

        [$organisation, $project] = $this->tenant();

        // 500 for every attempt: a receiver that is up and broken, which is
        // the case the backoff exists for.
        $transport = $this->receiverAnswering(500);

        [$endpoint, $secret] = app(Endpoints::class)->create(
            organisationId: $organisation->id,
            url: self::URL,
            events: [NotificationEvent::BuildFailed->value],
        );

        $webhooks = app(OutgoingWebhooks::class);

        $deliveries = $webhooks->queue(
            NotificationEvent::BuildFailed,
            $organisation->id,
            $project->id,
            ['project' => $project->slug],
        );

        $delivery = $deliveries[0];

        Queue::assertPushed(DeliverWebhook::class);

        /*
         * 🛑 Driven one attempt at a time, deliberately. The sync queue would
         * recurse through every attempt in one call and overwrite each
         * `next_attempt_at` before anything could read it — so the backoff
         * would be "tested" by a suite that never saw a single gap.
         */
        $gaps = [];

        for ($i = 1; $i <= OutgoingWebhooks::MAX_ATTEMPTS; $i++) {
            // Each retry when it is due, as the sweeper would (RM-584).
            $due = $delivery->refresh()->next_attempt_at;

            if ($due !== null && $due->isFuture()) {
                $this->travelTo($due);
            }

            $before = now();

            $webhooks->attempt($delivery->refresh());

            $delivery->refresh();

            $this->assertSame($i, $delivery->attempts);

            if ($i < OutgoingWebhooks::MAX_ATTEMPTS) {
                $this->assertSame('pending', $delivery->state, "attempt {$i} should have backed off");
                $this->assertNotNull($delivery->next_attempt_at);
                $gaps[] = (int) round($delivery->next_attempt_at->diffInSeconds($before, absolute: true));
            }
        }

        // The specified schedule, read off the rows rather than off the class.
        $this->assertSame(OutgoingWebhooks::BACKOFF_SECONDS, $gaps);

        // 🛑 Each gap is longer than the one before it: "exponential backoff"
        // asserted as a property, not as a list that happens to match.
        for ($i = 1, $n = count($gaps); $i < $n; $i++) {
            $this->assertGreaterThan($gaps[$i - 1], $gaps[$i]);
        }

        // 🛑 The dead-letter queue.
        $this->assertSame('dead', $delivery->state);
        $this->assertSame('webhook.delivery_status_rejected', $delivery->failure);
        $this->assertSame(500, $delivery->response_status);
        $this->assertNotNull($delivery->dead_lettered_at);
        $this->assertNull($delivery->next_attempt_at);
        $this->assertSame(OutgoingWebhooks::MAX_ATTEMPTS, $transport->callsFor(self::URL));

        // One whole delivery lost counts against the endpoint, once.
        $this->assertSame(1, $endpoint->refresh()->consecutive_failures);
        $this->assertSame('active', $endpoint->state);

        // ---- then replays successfully

        $this->receiverAnswering(200);

        /*
         * 🛑 Re-resolved after the swap. The service holds the egress
         * client, so the instance captured above is still pointed at the
         * receiver that was answering 500 — the first draft of this test
         * replayed through it and asserted that a replay fails.
         */
        $webhooks = app(OutgoingWebhooks::class);

        $replay = $webhooks->replay($delivery);

        $this->assertNotSame($delivery->id, $replay->id);
        $this->assertSame($delivery->id, $replay->replay_of_id);
        $this->assertSame($delivery->body, $replay->body, 'a replay must re-send the same bytes');
        $this->assertSame('pending', $replay->state);

        $webhooks->attempt($replay->refresh());

        $this->assertSame('delivered', $replay->refresh()->state);
        $this->assertSame(200, $replay->response_status);
        $this->assertSame(1, $replay->attempts);

        // 🛑 The original keeps its history: the record that it failed is the
        // evidence an operator came to the log for.
        $delivery->refresh();
        $this->assertSame('dead', $delivery->state);
        $this->assertSame(OutgoingWebhooks::MAX_ATTEMPTS, $delivery->attempts);

        // The success resets the endpoint, and the replay verifies too.
        $this->assertSame(0, $endpoint->refresh()->consecutive_failures);

        $replayRequest = null;

        foreach (app(FakeTransport::class)->requests as $sent) {
            $replayRequest = $sent;
        }

        $this->assertIsArray($replayRequest);
        $this->assertTrue($this->listenerVerifies(
            (string) $replayRequest['body'],
            (string) $replayRequest['headers'][Signature::HEADER],
            $secret->reveal(),
        ));
    }

    // ------------------------------------------------------------- the controls

    public function test_a_rotation_keeps_the_previous_secret_verifying_until_the_overlap_closes(): void
    {
        [$organisation, $project] = $this->tenant();

        $transport = $this->receiverAnswering(200);

        [$endpoint, $first] = app(Endpoints::class)->create(
            organisationId: $organisation->id,
            url: self::URL,
            events: [NotificationEvent::BuildFailed->value],
        );

        $second = app(Endpoints::class)->rotate($endpoint);

        $this->assertNotSame($first->reveal(), $second->reveal());
        $this->assertTrue($endpoint->refresh()->hasOverlappingSecret());

        app(OutgoingWebhooks::class)->queue(
            NotificationEvent::BuildFailed,
            $organisation->id,
            $project->id,
        );

        $sent = $transport->requests[0];
        $header = (string) $sent['headers'][Signature::HEADER];

        // 🛑 A receiver that has been updated and one that has not must BOTH
        // verify, which is the only thing that makes rotation performable.
        $this->assertTrue($this->listenerVerifies((string) $sent['body'], $header, $second->reveal()));
        $this->assertTrue($this->listenerVerifies((string) $sent['body'], $header, $first->reveal()));
        $this->assertStringContainsString(',', $header, 'the overlap should carry two values');

        // ---- and the window closes by the clock
        $this->travel(EndpointSecrets::OVERLAP_HOURS + 1)->hours();

        $this->assertFalse($endpoint->refresh()->hasOverlappingSecret());

        app(OutgoingWebhooks::class)->queue(
            NotificationEvent::BuildFailed,
            $organisation->id,
            $project->id,
        );

        $after = (string) $transport->requests[1]['headers'][Signature::HEADER];

        $this->assertTrue($this->listenerVerifies((string) $transport->requests[1]['body'], $after, $second->reveal()));
        $this->assertFalse(
            $this->listenerVerifies((string) $transport->requests[1]['body'], $after, $first->reveal()),
            'the retired secret still verified after the overlap closed',
        );
        $this->assertStringNotContainsString(',', $after);
    }

    public function test_a_mail_only_event_cannot_be_subscribed_to(): void
    {
        [$organisation] = $this->tenant();

        foreach (NotificationEvent::cases() as $event) {
            // Break-glass happens in an organisation, whose endpoints may hear it.
            $ofNoOrganisation = $event === NotificationEvent::WildcardExpiring;

            $this->assertSame(
                $event->defaultAudience() !== NotificationAudience::Subject && ! $ofNoOrganisation,
                $event->deliverableToWebhook(),
                "{$event->value}: an event about one person, or about no organisation, goes to no URL",
            );
        }

        try {
            app(Endpoints::class)->create(
                organisationId: $organisation->id,
                url: self::URL,
                events: [NotificationEvent::PasswordReset->value],
            );

            $this->fail('a password-reset webhook was accepted');
        } catch (EndpointRefused $refused) {
            $this->assertSame(
                EndpointRejection::EventNotDeliverable->value,
                $refused->identifier(),
            );
        }

        /*
         * 🛑 And the fan-out refuses it even if a row claims it, because a row
         * can arrive by import or by hand. Subscribed to a deliverable event,
         * then asked to deliver one that is not.
         */
        app(Endpoints::class)->create(
            organisationId: $organisation->id,
            url: self::URL,
            events: [NotificationEvent::BuildFailed->value],
        );

        $this->context->spanAllOrganisations();
        WebhookEndpoint::query()->update(['events' => json_encode([NotificationEvent::PasswordReset->value])]);
        $this->context->forget();

        $this->receiverAnswering(200);

        $this->assertSame([], app(OutgoingWebhooks::class)->queue(
            NotificationEvent::PasswordReset,
            $organisation->id,
        ));

        $this->context->spanAllOrganisations();
        $this->assertSame(0, WebhookDelivery::query()->count());
        $this->context->forget();
    }

    public function test_a_project_scoped_endpoint_receives_only_its_own_projects_events(): void
    {
        [$organisation, $project] = $this->tenant();

        $this->context->for($organisation->id);
        $other = Project::query()->create(['slug' => 'other-'.bin2hex(random_bytes(3)), 'name' => 'Other']);
        $this->context->forget();

        $this->receiverAnswering(200);

        [$scoped] = app(Endpoints::class)->create(
            organisationId: $organisation->id,
            url: self::URL,
            events: [NotificationEvent::BuildFailed->value, NotificationEvent::DomainVerificationFailing->value],
            projectId: $project->id,
        );

        $webhooks = app(OutgoingWebhooks::class);

        $this->assertCount(1, $webhooks->queue(
            NotificationEvent::BuildFailed,
            $organisation->id,
            $project->id,
        ));

        $this->assertSame([], $webhooks->queue(
            NotificationEvent::BuildFailed,
            $organisation->id,
            $other->id,
        ), "a project-scoped endpoint received another project's event");

        /*
         * 🛑 And an event that is not about a project at all does not reach a
         * project-scoped endpoint, even though it subscribed to it: there is
         * no project to attribute a domain to.
         */
        $this->assertSame([], $webhooks->queue(
            NotificationEvent::DomainVerificationFailing,
            $organisation->id,
        ));

        $this->assertSame('active', $scoped->refresh()->state);
    }

    public function test_an_unencrypted_destination_is_refused_at_the_write(): void
    {
        [$organisation] = $this->tenant();

        foreach (['http://hooks.example.test/x', 'ftp://hooks.example.test/x'] as $url) {
            try {
                app(Endpoints::class)->create(
                    organisationId: $organisation->id,
                    url: $url,
                    events: [NotificationEvent::BuildFailed->value],
                );

                $this->fail("{$url} was accepted");
            } catch (EndpointRefused $refused) {
                $this->assertSame(
                    EndpointRejection::UrlSchemeUnsupported->value,
                    $refused->identifier(),
                );
            }
        }

        // 🛑 A credential in the URL is refused before it can be written to a
        // column the API publishes.
        try {
            app(Endpoints::class)->create(
                organisationId: $organisation->id,
                url: 'https://user:t0ken@hooks.example.test/x',
                events: [NotificationEvent::BuildFailed->value],
            );

            $this->fail('a URL carrying a credential was accepted');
        } catch (EndpointRefused $refused) {
            $this->assertSame(EndpointRejection::UrlMalformed->value, $refused->identifier());
        }

        // 🛑 RM-579: a host libcurl would percent-decode before resolving is
        // refused when saved, so it never reaches the egress client's pin.
        try {
            app(Endpoints::class)->create(
                organisationId: $organisation->id,
                url: 'https://a%2eb.hooks.example.test:6379/',
                events: [NotificationEvent::BuildFailed->value],
            );

            $this->fail('a percent-encoded host was accepted');
        } catch (EndpointRefused $refused) {
            $this->assertSame(EndpointRejection::UrlMalformed->value, $refused->identifier());
        }
    }

    /**
     * 🛑 A changed address is audited with where it went: the hosts and a
     * keyed fingerprint of each address, never the address, which may hold a
     * token. The audit said only `changed: [url]` (RM-793, B16-16).
     */
    public function test_a_changed_address_is_audited_with_its_hosts_and_not_its_path(): void
    {
        [$organisation] = $this->tenant();
        $this->receiverAnswering(200);

        [$endpoint] = app(Endpoints::class)->create(organisationId: $organisation->id, url: self::URL, events: [NotificationEvent::BuildFailed->value]);
        app(Endpoints::class)->update($endpoint, url: 'https://elsewhere.example.net/hook/S3CR3T');

        $audit = DB::table('audit_events')->where('action', 'webhook.endpoint.updated')->where('subject_id', $endpoint->id)->orderByDesc('id')->first();
        $this->assertNotNull($audit);
        $payload = (string) $audit->payload;
        $decoded = json_decode($payload, true);

        $this->assertSame('elsewhere.example.net', $decoded['to']['host'] ?? null);
        $this->assertSame((string) parse_url(self::URL, PHP_URL_HOST), $decoded['from']['host'] ?? null);
        $this->assertNotSame($decoded['from']['url_fingerprint'] ?? null, $decoded['to']['url_fingerprint'] ?? null);
        $this->assertStringNotContainsString('S3CR3T', $payload, 'the address reached the audit log');
    }

    public function test_auto_disabled_is_a_consequence_an_operator_cannot_declare(): void
    {
        [$organisation] = $this->tenant();

        $this->receiverAnswering(200);

        [$endpoint] = app(Endpoints::class)->create(
            organisationId: $organisation->id,
            url: self::URL,
            events: [NotificationEvent::BuildFailed->value],
        );

        try {
            app(Endpoints::class)->update($endpoint, state: 'auto_disabled');

            $this->fail('an operator declared a receiver auto-disabled');
        } catch (EndpointRefused $refused) {
            $this->assertSame(
                EndpointRejection::StateNotSettable->value,
                $refused->identifier(),
            );
        }

        $this->assertSame('active', $endpoint->refresh()->state);

        /*
         * 🛑 And re-enabling clears the failure counter, or an operator who
         * fixed the receiver would be auto-disabled again on the next single
         * failure — the endpoint would survive exactly one delivery.
         */
        $endpoint->forceFill(['state' => 'disabled', 'consecutive_failures' => 4])->save();

        app(Endpoints::class)->update($endpoint, state: 'active');

        $this->assertSame('active', $endpoint->refresh()->state);
        $this->assertSame(0, $endpoint->consecutive_failures);
    }

    public function test_a_delivery_that_has_not_failed_cannot_be_replayed(): void
    {
        [$organisation, $project] = $this->tenant();

        $this->receiverAnswering(200);

        app(Endpoints::class)->create(
            organisationId: $organisation->id,
            url: self::URL,
            events: [NotificationEvent::BuildFailed->value],
        );

        $delivered = app(OutgoingWebhooks::class)->queue(
            NotificationEvent::BuildFailed,
            $organisation->id,
            $project->id,
        )[0];

        $this->assertSame('delivered', $delivered->refresh()->state);

        try {
            app(OutgoingWebhooks::class)->replay($delivered);

            $this->fail('a delivered delivery was replayed');
        } catch (EndpointRefused $refused) {
            $this->assertSame(
                EndpointRejection::DeliveryNotReplayable->value,
                $refused->identifier(),
            );
        }
    }

    public function test_a_lost_job_is_recovered_by_the_sweeper(): void
    {
        Queue::fake();

        [$organisation, $project] = $this->tenant();

        $this->receiverAnswering(500);

        app(Endpoints::class)->create(
            organisationId: $organisation->id,
            url: self::URL,
            events: [NotificationEvent::BuildFailed->value],
        );

        $webhooks = app(OutgoingWebhooks::class);

        $delivery = $webhooks->queue(
            NotificationEvent::BuildFailed,
            $organisation->id,
            $project->id,
        )[0];

        $webhooks->attempt($delivery->refresh());

        $this->assertSame('pending', $delivery->refresh()->state);

        // Nothing is due yet, so the sweeper leaves it alone.
        $this->context->spanAllOrganisations();
        $this->assertSame(0, $webhooks->drainDue());

        // 🛑 Once the backoff has elapsed the row is picked up whether or not
        // the delayed job survived.
        $this->travel(OutgoingWebhooks::BACKOFF_SECONDS[0] + 1)->seconds();

        $this->assertSame(1, $webhooks->drainDue());
        $this->context->forget();
    }

    public function test_a_delivery_stranded_by_a_dead_worker_is_taken_back(): void
    {
        Queue::fake();

        [$organisation, $project] = $this->tenant();

        $this->receiverAnswering(200);

        app(Endpoints::class)->create(
            organisationId: $organisation->id,
            url: self::URL,
            events: [NotificationEvent::BuildFailed->value],
        );

        $webhooks = app(OutgoingWebhooks::class);

        $delivery = $webhooks->queue(
            NotificationEvent::BuildFailed,
            $organisation->id,
            $project->id,
        )[0];

        /*
         * 🛑 The state a worker killed between the claim and the response
         * leaves behind: claimed, one attempt consumed, no outcome, and no
         * delayed job because the attempt never finished. Written directly
         * because there is no way to kill a worker from a test, and the row
         * IS the hole.
         */
        $delivery->forceFill([
            'state' => 'delivering',
            'attempts' => 1,
            'last_attempt_at' => now(),
            'next_attempt_at' => null,
        ])->save();

        $this->context->spanAllOrganisations();

        // Still within the window: a slow attempt must not be reclaimed
        // underneath a worker that is simply taking its time.
        $this->assertSame(0, $webhooks->drainDue());
        $this->assertSame('delivering', $delivery->refresh()->state);

        $this->travel(OutgoingWebhooks::STUCK_AFTER_MINUTES + 1)->minutes();

        $this->assertSame(1, $webhooks->drainDue());

        $delivery->refresh();

        $this->assertSame('pending', $delivery->state);
        $this->assertSame('webhook.delivery_attempt_abandoned', $delivery->failure);

        // 🛑 The consumed attempt is not given back: it happened.
        $this->assertSame(1, $delivery->attempts);

        $webhooks->attempt($delivery);

        $this->assertSame('delivered', $delivery->refresh()->state);
        $this->assertSame(2, $delivery->attempts);

        $this->context->forget();
    }

    /**
     * 🛑 RM-584 (§8.19.4): a delivery is attempted only when it is due. The
     * sweeper queues a job for a due delivery every minute, so a worker busy
     * with a build collected several, and each claimed the row the moment the
     * last had set it pending again: six attempts in seconds.
     */
    public function test_a_delivery_that_is_not_due_is_not_attempted(): void
    {
        Queue::fake();

        [$organisation, $project] = $this->tenant();
        $transport = $this->receiverAnswering(500);
        app(Endpoints::class)->create(organisationId: $organisation->id, url: self::URL, events: [NotificationEvent::BuildFailed->value]);

        $webhooks = app(OutgoingWebhooks::class);
        $delivery = $webhooks->queue(NotificationEvent::BuildFailed, $organisation->id, $project->id)[0];
        $this->context->spanAllOrganisations();

        $webhooks->attempt($delivery);
        $this->assertSame(1, $delivery->refresh()->attempts);
        $this->assertSame('pending', $delivery->state);

        // A second job for the same delivery, as the sweeper's would be: the row is not due.
        $webhooks->attempt($delivery);
        $webhooks->attempt($delivery);

        $this->assertSame(1, $delivery->refresh()->attempts, '🛑 a delivery was attempted before it was due');
        $this->assertCount(1, $transport->requests);

        $this->context->forget();
    }

    /**
     * 🛑 RM-585 (§8.19.4): a secret no key can open is a failed attempt, and
     * a delivery stranded after its last attempt is dead-lettered. It threw
     * past the claim and was tried for ever.
     */
    public function test_an_unreadable_secret_is_a_failed_attempt_and_attempts_run_out(): void
    {
        Queue::fake();

        [$organisation, $project] = $this->tenant();
        $this->receiverAnswering(200);
        [$endpoint] = app(Endpoints::class)->create(organisationId: $organisation->id, url: self::URL, events: [NotificationEvent::BuildFailed->value]);

        $webhooks = app(OutgoingWebhooks::class);
        $delivery = $webhooks->queue(NotificationEvent::BuildFailed, $organisation->id, $project->id)[0];
        $this->context->spanAllOrganisations();

        $endpoint->forceFill(['ciphertext' => random_bytes(48)])->save();
        $webhooks->attempt($delivery);

        $delivery->refresh();
        $this->assertSame('pending', $delivery->state);
        $this->assertSame('webhook.secret_unreadable', $delivery->failure);
        $this->assertSame(1, $delivery->attempts);

        // Stranded after its last attempt: dead, not taken back for another.
        $delivery->forceFill(['state' => 'delivering', 'attempts' => OutgoingWebhooks::MAX_ATTEMPTS, 'last_attempt_at' => now()])->save();
        $this->travel(OutgoingWebhooks::STUCK_AFTER_MINUTES + 1)->minutes();
        $webhooks->drainDue();

        $this->assertSame('dead', $delivery->refresh()->state, '🛑 a delivery past its attempts was tried again');

        $this->context->forget();
    }

    /**
     * 🛑 A label sent as null clears it, and one left out is kept. Null was
     * read as "not sent", so the 200 carried the old label and no request
     * could remove one (RM-806, B20-10).
     */
    public function test_a_null_label_clears_it_and_an_absent_one_keeps_it(): void
    {
        [, , $token] = $this->tenant(withToken: true);

        $id = (string) $this->withToken($token)
            ->postJson('/api/v3/webhook-endpoints', [
                'url' => self::URL,
                'events' => [NotificationEvent::BuildFailed->value],
                'label' => 'Chat',
            ])
            ->assertCreated()
            ->json('data.id');

        $this->withToken($token)
            ->patchJson('/api/v3/webhook-endpoints/'.$id, ['events' => [NotificationEvent::BuildFailed->value]])
            ->assertOk()
            ->assertJsonPath('data.label', 'Chat');

        $this->withToken($token)
            ->patchJson('/api/v3/webhook-endpoints/'.$id, ['label' => null])
            ->assertOk()
            ->assertJsonPath('data.label', null);

        $this->withToken($token)->getJson('/api/v3/webhook-endpoints/'.$id)->assertJsonPath('data.label', null);
    }

    public function test_the_api_never_returns_the_secret_after_the_mint(): void
    {
        [$organisation, , $token] = $this->tenant(withToken: true);

        $this->receiverAnswering(200);

        $created = $this->withToken($token)
            ->postJson('/api/v3/webhook-endpoints', [
                'url' => self::URL,
                'events' => [NotificationEvent::BuildFailed->value],
                'label' => 'Chat',
            ])
            ->assertCreated()
            ->json();

        $this->assertIsArray($created);
        $this->assertIsString($created['secret'] ?? null, 'the 201 must carry the secret once');

        $secret = (string) $created['secret'];
        $id = (string) $created['data']['id'];

        foreach ([
            '/api/v3/webhook-endpoints',
            '/api/v3/webhook-endpoints/'.$id,
            '/api/v3/webhook-endpoints/'.$id.'/deliveries',
        ] as $path) {
            $response = $this->withToken($token)->getJson($path)->assertOk();

            $this->assertStringNotContainsString(
                $secret,
                (string) $response->getContent(),
                $path.' published the signing secret',
            );
        }

        // Rotation is the one other place it appears, and it is a POST.
        $rotated = $this->withToken($token)
            ->postJson('/api/v3/webhook-endpoints/'.$id.'/rotate')
            ->assertOk()
            ->json();

        $this->assertIsArray($rotated);
        $this->assertIsString($rotated['secret'] ?? null);
        $this->assertNotSame($secret, $rotated['secret']);
        $this->assertIsString($rotated['data']['secret_overlap_until'] ?? null);
    }

    public function test_the_dead_letter_queue_and_replay_are_reachable_through_the_api(): void
    {
        Queue::fake();

        [$organisation, $project, $token] = $this->tenant(withToken: true);

        $this->receiverAnswering(500);

        $id = (string) $this->withToken($token)
            ->postJson('/api/v3/webhook-endpoints', [
                'url' => self::URL,
                'events' => [NotificationEvent::BuildFailed->value],
            ])
            ->assertCreated()
            ->json('data.id');

        $webhooks = app(OutgoingWebhooks::class);

        $delivery = $webhooks->queue(
            NotificationEvent::BuildFailed,
            $organisation->id,
            $project->id,
        )[0];

        for ($i = 0; $i < OutgoingWebhooks::MAX_ATTEMPTS; $i++) {
            $webhooks->attempt($delivery->refresh());
            $this->travel(OutgoingWebhooks::BACKOFF_SECONDS[0] + 1)->hours();
        }

        $this->assertSame('dead', $delivery->refresh()->state);

        $dead = $this->withToken($token)
            ->getJson('/api/v3/webhook-endpoints/'.$id.'/deliveries?state=dead')
            ->assertOk()
            ->json('data');

        $this->assertIsArray($dead);
        $this->assertCount(1, $dead);
        $this->assertSame($delivery->uuid, $dead[0]['id']);
        $this->assertSame('webhook.delivery_status_rejected', $dead[0]['failure']);

        $this->receiverAnswering(200);

        $replay = $this->withToken($token)
            ->postJson(sprintf(
                '/api/v3/webhook-endpoints/%s/deliveries/%s/replay',
                $id,
                $delivery->uuid,
            ))
            ->assertStatus(202)
            ->json('data');

        $this->assertIsArray($replay);
        $this->assertSame($delivery->uuid, $replay['replay_of']);
        $this->assertSame('pending', $replay['state']);

        // 🛑 And a second replay of the SAME delivery is still permitted —
        // it has not stopped being dead — while replaying the replay is not.
        $this->withToken($token)
            ->postJson(sprintf(
                '/api/v3/webhook-endpoints/%s/deliveries/%s/replay',
                $id,
                (string) $replay['id'],
            ))
            ->assertStatus(422)
            ->assertJsonPath('error', EndpointRejection::DeliveryNotReplayable->value);
    }

    public function test_a_token_without_the_webhook_capability_cannot_register_a_destination(): void
    {
        [, , $token] = $this->tenant(withToken: true, withWebhookCapability: false);

        $this->withToken($token)
            ->postJson('/api/v3/webhook-endpoints', [
                'url' => self::URL,
                'events' => [NotificationEvent::BuildFailed->value],
            ])
            ->assertForbidden();

        $this->context->spanAllOrganisations();
        $this->assertSame(0, WebhookEndpoint::query()->count());
        $this->context->forget();
    }

    /**
     * 🛑 The regression test for `api-010`, and the shape of test that
     * could have caught it.
     *
     * Laravel `json_encode`s a serialised job payload, so a job carrying a
     * raw `BINARY(16)` key throws `InvalidPayloadException` **at dispatch**
     * on every driver except `sync`. Every existing test of every build
     * trigger used `Queue::fake()`, which does not serialise — so the suite
     * was green while no webhook-triggered or scheduled build could be
     * enqueued at all. This pushes onto the configured connection, with
     * nothing faked, which is the only way the defect is visible.
     *
     * {@see RunBuild} is tested here beside the webhook job
     * deliberately: the two are the application's only queued jobs, the fix
     * is the same in both, and a test that covered only the new one would
     * leave the shipped defect uncovered.
     */
    public function test_a_queued_delivery_survives_the_payload_encoder(): void
    {
        // The corpus says what is required, and this is it (RM-772, B71-2).
        $this->assertSame('enqueued and the same 16 bytes come back', AbuseCorpus::expect('api-038'));

        config(['queue.default' => 'database']);

        DB::table('jobs')->delete();

        // 🛑 The RAW key, which is what all four call sites pass.
        Queue::push(new DeliverWebhook(Uuid::v7()));
        Queue::push(new RunBuild(Uuid::v7()));

        $this->assertSame(2, DB::table('jobs')->count());

        // And the canonical text, which is what the job stores.
        Queue::push(new DeliverWebhook(Uuid::toText(Uuid::v7())));
        Queue::push(new RunBuild(Uuid::toText(Uuid::v7())));

        $this->assertSame(4, DB::table('jobs')->count());

        /*
         * The round trip, so the fix is not "it encodes" but "it arrives":
         * the job the worker unserialises answers with the same 16 bytes the
         * dispatcher was given.
         */
        $id = Uuid::v7();
        $job = unserialize(serialize(new DeliverWebhook($id)));

        $this->assertInstanceOf(DeliverWebhook::class, $job);
        $this->assertSame($id, $job->deliveryId());

        DB::table('jobs')->delete();
    }

    // ------------------------------------------------------------------ fixtures

    /**
     * 🛑 The external listener, written from §8.19.4's sentence and nothing
     * else: HMAC-SHA256 over the raw body, compared constant-time, accepting
     * any of the values the header lists.
     *
     * It deliberately shares no code with the application.
     */
    /**
     * §8.18.3's chat integrations, delivered by §8.19.4's machinery.
     *
     * 🛑 **The shape changes the bytes and nothing else.** A Slack or Teams
     * subscription needs a destination URL, and a user-supplied URL is
     * §14's SSRF surface — so implementing the chat channels as channels of
     * their own means a second egress path with no hardened client, no retry
     * schedule, no dead-letter queue, no delivery log and no replay. The
     * first draft of this phase had exactly that: a `destination` column on
     * `notification_subscriptions` and a `toChatHook()` that posted to it.
     *
     * So the shape is a column on the endpoint, and this asserts the two
     * things that must both hold: the body is the provider's, and the
     * delivery is still the signed, logged, replayable one.
     */
    public function test_a_chat_shaped_endpoint_is_delivered_by_the_same_signed_path(): void
    {
        [$organisation, $project] = $this->tenant();

        $transport = $this->receiverAnswering(200);

        [, $secret] = app(Endpoints::class)->create(
            organisationId: $organisation->id,
            url: self::URL,
            events: [NotificationEvent::BuildFailed->value],
            shape: WebhookShape::Slack,
        );

        $deliveries = app(OutgoingWebhooks::class)->queue(
            NotificationEvent::BuildFailed,
            $organisation->id,
            $project->id,
            ['project' => $project->slug, 'version' => 'latest'],
        );

        $this->assertCount(1, $deliveries);

        $request = $transport->requests[0] ?? null;
        $this->assertIsArray($request, 'nothing reached the transport');

        $body = (string) $request['body'];
        $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);

        $this->assertIsArray($decoded);
        $this->assertSame(['text'], array_keys($decoded), "Slack's shape is a bare `text`");
        $this->assertStringContainsString($project->slug, (string) $decoded['text']);

        /*
         * 🛑 Still signed. A chat host ignores the header, but an endpoint that
         * silently stopped being signed because somebody changed its shape is
         * a signature nobody would miss until it mattered.
         */
        $header = (string) ($request['headers'][Signature::HEADER] ?? '');

        $this->assertNotSame('', $header);
        $this->assertTrue($this->listenerVerifies($body, $header, $secret->reveal()));

        // Still logged and still replayable: the same row as any other.
        $delivery = $deliveries[0]->refresh();

        $this->assertSame($body, $delivery->body);
        $this->assertSame('delivered', $delivery->state);
        $this->assertSame(NotificationEvent::BuildFailed->value, $delivery->event);
    }

    /** Teams' legacy MessageCard, which is what an Office 365 connector accepts. */
    public function test_a_teams_shaped_endpoint_sends_a_message_card(): void
    {
        [$organisation, $project] = $this->tenant();

        $transport = $this->receiverAnswering(200);

        app(Endpoints::class)->create(
            organisationId: $organisation->id,
            url: self::URL,
            events: [NotificationEvent::BuildFailed->value],
            shape: WebhookShape::Teams,
        );

        app(OutgoingWebhooks::class)->queue(
            NotificationEvent::BuildFailed,
            $organisation->id,
            $project->id,
            ['project' => $project->slug],
        );

        $request = $transport->requests[0] ?? null;
        $this->assertIsArray($request);

        $decoded = json_decode((string) $request['body'], true, 512, JSON_THROW_ON_ERROR);

        $this->assertIsArray($decoded);
        $this->assertSame('MessageCard', $decoded['@type'] ?? null);
        $this->assertSame('https://schema.org/extensions', $decoded['@context'] ?? null);
    }

    /** The default is the signed envelope, so an existing endpoint is unchanged. */
    public function test_an_endpoint_registered_without_a_shape_keeps_the_docup_envelope(): void
    {
        [$organisation, $project] = $this->tenant();

        $transport = $this->receiverAnswering(200);

        [$endpoint] = app(Endpoints::class)->create(
            organisationId: $organisation->id,
            url: self::URL,
            events: [NotificationEvent::BuildFailed->value],
        );

        $this->assertSame(WebhookShape::Docup, $endpoint->shape);

        app(OutgoingWebhooks::class)->queue(
            NotificationEvent::BuildFailed,
            $organisation->id,
            $project->id,
            ['project' => $project->slug],
        );

        $request = $transport->requests[0] ?? null;
        $this->assertIsArray($request);

        $decoded = json_decode((string) $request['body'], true, 512, JSON_THROW_ON_ERROR);

        $this->assertIsArray($decoded);
        $this->assertArrayHasKey('id', $decoded);
        $this->assertArrayHasKey('event', $decoded);
        $this->assertArrayNotHasKey('text', $decoded);
    }

    private function listenerVerifies(string $body, string $header, string $secret): bool
    {
        $expected = hash_hmac('sha256', $body, $secret);

        foreach (explode(',', $header) as $candidate) {
            [$version, $value] = array_pad(explode('=', trim($candidate), 2), 2, '');

            if ($version === 'v1' && hash_equals($expected, $value)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A receiver at {@see self::URL} answering with this status.
     *
     * 🛑 Replaces the whole {@see HardenedEgressClient} rather than mocking a
     * client of its own, so §8.3.9's scheme allowlist, resolve-then-pin, port
     * policy and redirect refusal all still run: the test asserts that a
     * webhook is delivered *through the hardened path*, which is the property
     * §8.19.4 asks for. 93.184.216.34 is a routable public address, so the
     * address policy is left **on**.
     */
    private function receiverAnswering(int $status): FakeTransport
    {
        $transport = (new FakeTransport)->raw(self::URL, '', $status);

        $this->app->instance(FakeTransport::class, $transport);

        $this->app->instance(HardenedEgressClient::class, new HardenedEgressClient(
            new AddressGuard(
                (new FakeDnsResolver)->stable('hooks.example.test', ['93.184.216.34']),
                new IpAddressClassifier,
            ),
            $transport,
            new EgressOptions(
                allowedSchemes: ['https'],
                allowedPorts: [443],
                timeoutSeconds: 5,
                maxResponseBytes: 262144,
                enforceAddressPolicy: true,
            ),
        ));

        // The service holds the client, so it must be rebuilt after the swap.
        $this->app->forgetInstance(OutgoingWebhooks::class);

        return $transport;
    }

    /**
     * @return array{0: Organisation, 1: Project, 2: string}
     */
    private function tenant(bool $withToken = false, bool $withWebhookCapability = true): array
    {
        $this->context->spanAllOrganisations();

        $organisation = Organisation::query()->create([
            'name' => 'Hook Co',
            'slug' => 'hook-'.bin2hex(random_bytes(4)),
        ]);

        $this->context->for($organisation->id);

        $project = Project::query()->create([
            'slug' => 'docs-'.bin2hex(random_bytes(3)),
            'name' => 'Docs',
        ]);

        $token = '';

        if ($withToken) {
            $token = $this->mintFor($organisation, $withWebhookCapability);
        }

        $this->context->forget();

        return [$organisation, $project, $token];
    }

    private function mintFor(Organisation $organisation, bool $withWebhookCapability): string
    {
        $user = User::query()->create([
            'name' => 'Operator',
            'email' => 'hook-'.bin2hex(random_bytes(4)).'@example.test',
            'password' => 'x',
        ]);

        /*
         * 🛑 §8.13.6: a token may hold only what its minter holds, so the
         * minter needs the role first. `org_admin` is the role §12.2 gives
         * `organisation.webhook.manage` to, and granting it here rather than
         * reaching past `ApiTokens::mint()` is what keeps that check in the
         * test's path — a fixture that bypassed the mint would prove the
         * routes work for a credential the product cannot issue.
         */
        DB::table('role_assignments')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $organisation->id,
            'subject_type' => 'user',
            'subject_id' => $user->id,
            'scope_type' => 'organisation',
            'scope_id' => $organisation->id,
            'role' => Role::OrgAdmin->value,
            'source' => 'manual',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $capabilities = [Capability::OrganisationView, Capability::ProjectView];

        if ($withWebhookCapability) {
            $capabilities[] = Capability::OrganisationWebhookManage;
        }

        [, $plaintext] = app(ApiTokens::class)->mint(
            user: $user,
            organisation: $organisation,
            name: 'hooker-'.bin2hex(random_bytes(3)),
            capabilities: $capabilities,
        );

        return (string) $plaintext;
    }
}
