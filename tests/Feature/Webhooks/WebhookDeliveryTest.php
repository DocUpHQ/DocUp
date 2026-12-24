<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Webhooks;

use App\Auth\AccessLevel;
use App\Auth\OrganisationContext;
use App\Builds\Jobs\RunBuild;
use App\Credentials\CredentialKind;
use App\Credentials\CredentialVault;
use App\Egress\DnsResolver;
use App\Egress\Transport;
use App\Models\BuildRequest;
use App\Models\Component;
use App\Models\ComponentMount;
use App\Models\ComponentSource;
use App\Models\IncomingWebhookDelivery;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\Repository;
use App\Models\WebhookIntegration;
use App\Source\Provider;
use App\Support\Uuid;
use App\Webhooks\IntegrationSecrets;
use App\Webhooks\SignatureScheme;
use App\Webhooks\WebhookProvisioner;
use App\Webhooks\WebhookRejection;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\AbuseCorpus;
use Tests\Support\FakeDnsResolver;
use Tests\Support\FakeTransport;
use Tests\TestCase;

/**
 * 🛑 Phase 11's exit criteria, over the real route.
 *
 * > "A real push builds within 5 seconds. A forged signature, and a valid
 * > signature replayed outside the window, each return 401 and are audited."
 *
 * The signature mathematics is {@see SignatureVerificationTest}; this file
 * is what the HTTP endpoint does with it — the status, the audit event, the
 * enqueued job and the `build_requests` row.
 */
final class WebhookDeliveryTest extends TestCase
{
    use DatabaseTransactions;

    private Organisation $organisation;

    private Project $project;

    private Repository $repository;

    private ProjectVersion $version;

    private WebhookIntegration $integration;

    private string $secret;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();

        app(OrganisationContext::class)->spanAllOrganisations();

        $this->organisation = Organisation::query()->create([
            'name' => 'Hooks Co',
            'slug' => 'hooks-'.bin2hex(random_bytes(4)),
        ]);

        app(OrganisationContext::class)->for($this->organisation->id);

        $this->project = Project::query()->create([
            'slug' => 'docs-'.bin2hex(random_bytes(3)),
            'name' => 'Docs',
            'visibility' => 'public',
        ]);

        $this->repository = new Repository;
        $this->repository->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'provider' => 'github',
            'provider_host' => 'github.com',
            'clone_url' => 'https://github.com/docup/docs.git',
            'normalised_url' => 'https://github.com/docup/docs',
            'default_branch' => 'main',
            'provider_repo_id' => '4242',
            'webhook_state' => 'provisioned',
        ])->save();

        $this->version = new ProjectVersion;
        $this->version->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'project_id' => $this->project->id,
            'slug' => 'main',
            'kind' => 'channel',
            'language' => 'en',
            'active' => true,
            'listed' => true,
            'published' => false,
            'visibility' => AccessLevel::Public->value,
            'ref_name' => 'main',
            'ref_kind' => 'branch',
            'ref_commit_sha' => str_repeat('0', 40),
        ])->save();

        $this->project->forceFill(['default_version_id' => $this->version->id])->save();

        $this->attachComponent();

        [$integration, $secret] = IntegrationSecrets::make()->provision($this->repository);

        $this->integration = $integration;
        $this->secret = $secret->reveal();
    }

    protected function tearDown(): void
    {
        app(OrganisationContext::class)->forget();

        parent::tearDown();
    }

    /**
     * 🛑 "A real push builds within 5 seconds."
     *
     * Measured over the whole endpoint — verification, parse, ref sync,
     * automation rules, skip rules, request, enqueue — because that is what
     * stands between a `git push` and a build starting. The job is faked:
     * what the criterion bounds is the latency the provider sees and the
     * enqueue, not how long Sphinx then takes.
     */
    #[Group('timing')]
    public function test_a_real_push_is_accepted_and_enqueued_within_five_seconds(): void
    {
        $body = $this->pushBody('refs/heads/main', 'cafebabe'.str_repeat('0', 32));

        $started = microtime(true);

        $response = $this->postJson(
            $this->url(),
            $this->decode($body),
            $this->githubHeaders($body, 'delivery-real-push'),
        );

        $elapsed = microtime(true) - $started;

        $response->assertStatus(202);
        $this->assertLessThan(5.0, $elapsed, '§17 Phase 11: a real push builds within 5 seconds');

        Queue::assertPushed(RunBuild::class, 1);

        $request = BuildRequest::query()->where('project_version_id', $this->version->id)->sole();

        $this->assertSame('webhook', $request->trigger);
        $this->assertSame('queued', $request->state);
        $this->assertSame($this->integration->id, $request->integration_id);
    }

    /**
     * 🛑 §17: "A push to a provisioned repository triggers a build within 5
     * seconds with no webhook set up by hand" (RM-39).
     *
     * Nobody here pastes anything. DocUp creates the webhook at the provider,
     * and the push is addressed and signed only with what the provider was
     * sent, as a real one is.
     */
    #[Group('timing')]
    public function test_a_push_builds_through_a_webhook_docup_set_up_itself(): void
    {
        $this->integration->forceDelete();
        $this->repository->forceFill([
            'webhook_state' => 'unprovisioned',
            'credential_id' => app(CredentialVault::class)->store(
                $this->organisation->id,
                CredentialKind::PersonalAccessToken,
                Provider::GitHub,
                'github.com',
                'A token',
                ['token' => 'test-token-for-a-webhook'],
            )->id,
        ])->save();

        $github = new FakeTransport;
        $github->json('https://api.github.com/repos/docup/docs/hooks?per_page=100', []);
        $github->json('https://api.github.com/repos/docup/docs/hooks', ['id' => 9], 201);
        $this->app->instance(Transport::class, $github);
        $this->app->instance(DnsResolver::class, (new FakeDnsResolver)->stable('api.github.com', ['140.82.121.6']));

        $this->assertSame('provisioned', app(WebhookProvisioner::class)->provision($this->repository)->state);

        $created = (array) json_decode((string) $github->requests[1]['body'], true);
        $this->assertIsArray($created['config']);
        $this->secret = $created['config']['secret'];

        $body = $this->pushBody('refs/heads/main', 'cafebabe'.str_repeat('2', 32));
        $started = microtime(true);

        $this->postJson((string) parse_url($created['config']['url'], PHP_URL_PATH), $this->decode($body), $this->githubHeaders($body, 'delivery-provisioned'))
            ->assertStatus(202);

        $this->assertLessThan(5.0, microtime(true) - $started);
        Queue::assertPushed(RunBuild::class, 1);
        $this->assertSame('webhook', BuildRequest::query()->where('project_version_id', $this->version->id)->sole()->trigger);
    }

    /**
     * 🛑 S2-22 (RM-191): a body that declares a length over the cap is
     * refused before anything reads it, with the ingestor's own answer. The
     * delivery is otherwise valid and signed, so only the declared length
     * can be what refuses it; before the fix it was read whole and accepted.
     */
    public function test_a_body_declared_over_the_cap_is_refused_before_it_is_read(): void
    {
        $body = $this->pushBody('refs/heads/main', 'cafebabe'.str_repeat('1', 32));

        foreach ([(string) (config('webhooks.max_body_bytes') + 1), '9999999999999999999999'] as $declared) {
            $this->call('POST', $this->url(), [], [], [], [
                ...$this->serverHeaders($this->githubHeaders($body, 'delivery-declared-'.strlen($declared))),
                'CONTENT_TYPE' => 'application/json',
                'CONTENT_LENGTH' => $declared,
            ], $body)
                ->assertStatus(401)
                ->assertExactJson(['error' => 'webhook.body_too_large']);
        }

        Queue::assertNothingPushed();
        $this->assertSame(0, BuildRequest::query()->count());
    }

    /**
     * 🛑 S2-22 (RM-191): a body sent with no declared length is read no
     * further than one byte past the cap, which the ingestor then refuses.
     * A body of exactly the cap is still accepted, so the bound is the cap
     * and not one byte short of it.
     */
    public function test_an_undeclared_body_is_read_only_to_the_cap(): void
    {
        $body = $this->pushBody('refs/heads/main', 'cafebabe'.str_repeat('2', 32));
        $send = fn (string $delivery) => $this->call('POST', $this->url(), [], [], [], [
            ...$this->serverHeaders($this->githubHeaders($body, $delivery)),
            'CONTENT_TYPE' => 'application/json',
        ], $body);

        config(['webhooks.max_body_bytes' => strlen($body) - 1]);
        $send('delivery-over-cap')->assertStatus(401)->assertExactJson(['error' => 'webhook.body_too_large']);

        config(['webhooks.max_body_bytes' => strlen($body)]);
        $send('delivery-at-cap')->assertStatus(202);
    }

    /** The early refusal is for the webhook path only; any other path is not its business. */
    public function test_an_oversized_declaration_elsewhere_is_left_alone(): void
    {
        $response = $this->call('GET', '/_/health', [], [], [], ['CONTENT_LENGTH' => (string) (config('webhooks.max_body_bytes') + 1)]);

        $this->assertStringNotContainsString('webhook.body_too_large', (string) $response->getContent());
    }

    /** 🛑 "A forged signature ... returns 401 and is audited." */
    public function test_a_forged_signature_is_refused_and_audited(): void
    {
        $body = $this->pushBody('refs/heads/main', 'deadbeef'.str_repeat('0', 32));

        $headers = $this->githubHeaders($body, 'delivery-forged');
        $headers['X-Hub-Signature-256'] = 'sha256='.hash_hmac('sha256', $body, 'not-the-secret');

        $this->postJson($this->url(), $this->decode($body), $headers)
            ->assertStatus(401)
            ->assertExactJson(['error' => WebhookRejection::UNAUTHORISED]);

        Queue::assertNothingPushed();

        $this->assertAudited('webhook.signature_invalid');
    }

    /**
     * 🛑 A forged delivery with a stray byte in its headers is still refused
     * with 401 and audited. The audit's JSON threw on the invalid UTF-8, so
     * the forgery answered 500 and left no record (RM-793, B16-12).
     */
    public function test_a_forged_delivery_with_a_stray_byte_in_a_header_is_audited(): void
    {
        $body = $this->pushBody('refs/heads/main', 'deadbeef'.str_repeat('0', 32));

        $headers = $this->githubHeaders($body, "delivery-\xFF-forged");
        $headers['X-GitHub-Event'] = "push\xFF";
        $headers['X-Hub-Signature-256'] = 'sha256='.hash_hmac('sha256', $body, 'not-the-secret');

        $this->call('POST', $this->url(), [], [], [], $this->serverHeaders($headers) + ['CONTENT_TYPE' => 'application/json'], $body)
            ->assertStatus(401);

        $this->assertAudited('webhook.signature_invalid');
    }

    /** A signed delivery whose event name is longer than its column is taken, not a 500 (RM-793, B16-12). */
    public function test_a_long_event_name_does_not_fail_the_ledger(): void
    {
        $body = $this->pushBody('refs/heads/main', 'deadbeef'.str_repeat('1', 32));
        $headers = $this->githubHeaders($body, 'delivery-long-event');
        $headers['X-GitHub-Event'] = str_repeat('e', 200);

        $status = $this->call('POST', $this->url(), [], [], [], $this->serverHeaders($headers) + ['CONTENT_TYPE' => 'application/json'], $body)->getStatusCode();

        $this->assertLessThan(500, $status);
    }

    /**
     * 🛑 "a valid signature replayed outside the window ... returns 401 and
     * is audited."
     *
     * GitHub supplies no timestamp, so §8.19.3's fallback applies: the
     * replay is caught by delivery-id uniqueness, and "outside the window"
     * means "after the first delivery was recorded" rather than "more than
     * five minutes old". The timestamped half is the GitLab test below.
     */
    /**
     * 🛑 RM-586 (§8.19.3): a push whose processing failed is accepted when
     * the provider sends it again. Its id was recorded before the fan-out
     * ran, so GitHub's Redeliver, which keeps the id, was refused as a replay
     * and audited as an attack, and the push was never built.
     */
    public function test_a_delivery_whose_processing_failed_is_accepted_when_sent_again(): void
    {
        $body = $this->pushBody('refs/heads/main', 'f00dface'.str_repeat('1', 32));
        $headers = $this->githubHeaders($body, 'delivery-that-failed');
        $payload = $this->decode($body);

        // The fan-out fails once, as a deadlock or a restart mid-deploy would make it.
        $failed = false;
        DB::listen(function ($query) use (&$failed): void {
            if (! $failed && str_contains($query->sql, 'component_sources')) {
                $failed = true;

                throw new \RuntimeException('the fan-out failed');
            }
        });

        $this->withoutExceptionHandling();

        try {
            $this->postJson($this->url(), $payload, $headers);
            $this->fail('the fan-out did not fail');
        } catch (\RuntimeException $expected) {
            $this->assertSame('the fan-out failed', $expected->getMessage());
        }

        $this->assertSame(0, IncomingWebhookDelivery::query()->where('delivery_id', 'delivery-that-failed')->count(), '🛑 a delivery nobody acted on stayed recorded');

        $this->postJson($this->url(), $payload, $headers)->assertStatus(202);
        $this->assertSame(0, $this->auditCount('webhook.delivery_replayed'));
    }

    public function test_a_replayed_delivery_is_refused_and_audited(): void
    {
        $body = $this->pushBody('refs/heads/main', 'f00dface'.str_repeat('0', 32));
        $headers = $this->githubHeaders($body, 'delivery-replayed');
        $payload = $this->decode($body);

        $this->postJson($this->url(), $payload, $headers)->assertStatus(202);

        // The same bytes, the same signature, the same delivery id. Every
        // part of it is genuine; only the fact that we have seen it is new.
        $this->postJson($this->url(), $payload, $headers)
            ->assertStatus(401)
            ->assertJson(['error' => 'webhook.delivery_replayed']);

        $this->assertAudited('webhook.delivery_replayed');

        $this->assertSame(
            1,
            IncomingWebhookDelivery::query()->where('delivery_id', 'delivery-replayed')->count(),
            'the ledger holds exactly one row per delivery, which is what makes the second one a replay',
        );
    }

    /** The timestamped half of the same criterion, over the route. */
    public function test_a_replayed_gitlab_delivery_outside_the_window_is_refused(): void
    {
        $this->repository->forceFill(['provider' => 'gitlab'])->save();

        // 🛑 RM-590: a real Standard Webhooks secret, `whsec_` and base64, as GitLab issues one.
        [$this->integration, $secret] = IntegrationSecrets::make()->provision($this->repository->refresh(), SignatureScheme::StandardWebhooks);
        $key = (string) SignatureScheme::standardWebhooksKey($secret->reveal());

        $body = (string) json_encode([
            'object_kind' => 'push',
            'ref' => 'refs/heads/main',
            'after' => 'abcdef12'.str_repeat('0', 32),
            'checkout_sha' => 'abcdef12'.str_repeat('0', 32),
            'project_id' => 4242,
            'total_commits_count' => 1,
            'commits' => [['id' => 'abcdef12', 'message' => 'docs: update', 'modified' => ['docs/index.md']]],
        ]);

        // Signed six minutes ago, which is a minute outside §8.19.3's window.
        $signedAt = time() - 360;
        $id = 'msg_stale';

        $this->call(
            'POST',
            $this->url(),
            [],
            [],
            [],
            $this->serverHeaders([
                'webhook-id' => $id,
                'webhook-timestamp' => (string) $signedAt,
                'webhook-signature' => 'v1,'.base64_encode(
                    hash_hmac('sha256', $id.'.'.$signedAt.'.'.$body, $key, true)
                ),
                'X-Gitlab-Event' => 'Push Hook',
                'Content-Type' => 'application/json',
            ]),
            $body,
        )->assertStatus(401);

        $this->assertAudited('webhook.timestamp_outside_window');
        Queue::assertNothingPushed();
    }

    /**
     * 🛑 RM-176: a Standard Webhooks delivery replayed INSIDE its window is
     * refused. The timestamp alone would accept it again for five minutes,
     * re-triggering whatever it triggered.
     */
    public function test_a_replayed_standard_webhooks_delivery_inside_the_window_is_refused(): void
    {
        [$body, $headers] = $this->gitlabStandardWebhooksDelivery('msg_fresh');

        $this->call('POST', $this->url(), [], [], [], $this->serverHeaders($headers), $body)->assertStatus(202);

        $this->call('POST', $this->url(), [], [], [], $this->serverHeaders($headers), $body)
            ->assertStatus(401)
            ->assertJson(['error' => AbuseCorpus::expect('webhook-001')]);

        $this->assertAudited('webhook.delivery_replayed');
        $this->assertSame(1, IncomingWebhookDelivery::query()->where('delivery_id', 'msg_fresh')->count());
    }

    /**
     * 🛑 RM-176: the ledger keys a Standard Webhooks delivery on the SIGNED
     * `webhook-id`. GitLab's own `X-Gitlab-Event-UUID` is not signed, so a
     * replay that changes it is still the same delivery.
     */
    public function test_a_standard_webhooks_replay_with_a_new_unsigned_id_is_still_refused(): void
    {
        [$body, $headers] = $this->gitlabStandardWebhooksDelivery('msg_signed');

        $this->call('POST', $this->url(), [], [], [], $this->serverHeaders($headers + ['X-Gitlab-Event-UUID' => 'first']), $body)
            ->assertStatus(202);

        $this->call('POST', $this->url(), [], [], [], $this->serverHeaders($headers + ['X-Gitlab-Event-UUID' => 'second']), $body)
            ->assertStatus(401)
            ->assertJson(['error' => 'webhook.delivery_replayed']);
    }

    /**
     * A long delivery id is accepted once and caught as a replay, rather
     * than failing an insert with a 500 (RM-176).
     *
     * 180 characters fits the ledger but not the fan-out's per-version key,
     * which adds 33; that overflowed before. 300 fits neither and is stored
     * by its digest.
     */
    #[DataProvider('longDeliveryIds')]
    public function test_a_long_delivery_id_is_still_a_replay_key(int $length, string $stored): void
    {
        $body = $this->pushBody('refs/heads/main', 'cafe0123'.str_repeat('0', 32));
        $headers = $this->githubHeaders($body, str_repeat('d', $length));
        $payload = $this->decode($body);

        $this->postJson($this->url(), $payload, $headers)->assertStatus(202);
        $this->postJson($this->url(), $payload, $headers)
            ->assertStatus(401)
            ->assertJson(['error' => 'webhook.delivery_replayed']);

        $this->assertSame(1, IncomingWebhookDelivery::query()->where('delivery_id', $stored)->count());
    }

    /** @return array<string, array{int, string}> */
    public static function longDeliveryIds(): array
    {
        return [
            'too long for the fan-out key' => [180, str_repeat('d', 180)],
            'too long for the column' => [300, 'sha256:'.hash('sha256', str_repeat('d', 300))],
        ];
    }

    /**
     * 🛑 An unknown integration answers exactly as a bad signature does.
     *
     * A 404 here beside a 401 for a wrong secret would turn the URL into an
     * oracle for which integrations exist, and the id is in the path where
     * anyone can try one.
     */
    public function test_an_unknown_integration_is_indistinguishable_from_a_bad_signature(): void
    {
        $body = $this->pushBody('refs/heads/main', 'aaaaaaaa'.str_repeat('0', 32));

        $unknown = $this->postJson(
            '/_/webhook/'.Uuid::toText(Uuid::v7()),
            $this->decode($body),
            $this->githubHeaders($body, 'delivery-unknown'),
        )->assertStatus(401);

        /*
         * 🛑 The body too, not only the status. An unknown id answered
         * `unknown_integration` and a real one `signature_missing`, so the
         * body was the oracle the status was not (RM-808, B16-11).
         */
        $unsigned = $this->githubHeaders($body, 'delivery-unsigned');
        unset($unsigned['X-Hub-Signature-256']);
        $missing = $this->postJson($this->url(), $this->decode($body), $unsigned)->assertStatus(401);

        $this->assertSame($unknown->json(), $missing->json());
        $this->assertSame(['error' => WebhookRejection::UNAUTHORISED], $unknown->json());
    }

    /**
     * 🛑 A verified delivery naming another repository is refused.
     *
     * The signature proves the sender holds this integration's secret. It
     * does not prove the payload describes this integration's repository,
     * and a provider misconfigured to point repository A's hook at
     * repository B's URL would otherwise let whoever controls A trigger
     * builds of B.
     */
    public function test_a_payload_naming_another_repository_is_refused(): void
    {
        $body = (string) json_encode([
            'ref' => 'refs/heads/main',
            'after' => 'bbbbbbbb'.str_repeat('0', 32),
            'deleted' => false,
            'repository' => ['id' => 9999],
            'commits' => [['id' => 'bbbbbbbb', 'message' => 'docs', 'modified' => ['docs/index.md']]],
        ]);

        $this->postJson($this->url(), $this->decode($body), $this->githubHeaders($body, 'delivery-wrong-repo'))
            ->assertStatus(401)
            ->assertJson(['error' => 'webhook.repository_mismatch']);

        $this->assertAudited('webhook.repository_mismatch');
        Queue::assertNothingPushed();
    }

    /**
     * A `ping` is accepted and does nothing — 202, not 4xx.
     *
     * A provider that got a 4xx for its own health event eventually
     * disables the hook, which is how a repository stops building for a
     * reason nobody connects to the ping.
     */
    public function test_a_ping_is_accepted_and_builds_nothing(): void
    {
        $body = (string) json_encode(['zen' => 'Non-blocking is better than blocking.']);

        $headers = $this->githubHeaders($body, 'delivery-ping');
        $headers['X-GitHub-Event'] = 'ping';

        $this->postJson($this->url(), $this->decode($body), $headers)
            ->assertStatus(202)
            ->assertJson(['error' => 'webhook.unsupported_event']);

        Queue::assertNothingPushed();

        $this->assertSame(
            0,
            $this->auditCount('webhook.unsupported_event'),
            'a ping is not a security event; auditing it would bury the forgeries',
        );
    }

    /**
     * 🛑 A webhook added by hand is recognised by the first signed push it
     * sends (§8.3.6). A ping or a forged push proves less than that, and
     * believing it would stop the poll that is still building the repository.
     */
    public function test_only_a_signed_push_confirms_a_webhook_added_by_hand(): void
    {
        $this->repository->forceFill(['webhook_state' => 'manual_required'])->save();
        $state = fn (): string => $this->repository->refresh()->webhook_state;

        $ping = (string) json_encode(['zen' => 'Design for failure.']);
        $this->postJson($this->url(), $this->decode($ping), [
            ...$this->githubHeaders($ping, 'delivery-confirm-ping'), 'X-GitHub-Event' => 'ping',
        ])->assertStatus(202);
        $this->assertSame('manual_required', $state());

        $push = $this->pushBody('refs/heads/main', 'dddddddd'.str_repeat('0', 32));
        $this->postJson($this->url(), $this->decode($push), [
            ...$this->githubHeaders($push, 'delivery-confirm-forged'), 'X-Hub-Signature-256' => 'sha256='.str_repeat('0', 64),
        ])->assertStatus(401);
        $this->assertSame('manual_required', $state());

        $this->postJson($this->url(), $this->decode($push), $this->githubHeaders($push, 'delivery-confirm-push'))->assertStatus(202);
        $this->assertSame('provisioned', $state());
    }

    /** A disabled integration refuses without looking at the signature. */
    public function test_a_disabled_integration_refuses(): void
    {
        $this->integration->forceFill(['state' => 'disabled'])->save();

        $body = $this->pushBody('refs/heads/main', 'cccccccc'.str_repeat('0', 32));

        $this->postJson($this->url(), $this->decode($body), $this->githubHeaders($body, 'delivery-disabled'))
            ->assertStatus(401)
            ->assertExactJson(['error' => WebhookRejection::UNAUTHORISED]);
    }

    /** 🛑 §8.3.6: "MUST re-provision idempotently without creating duplicates." */
    public function test_reprovisioning_rotates_in_place_and_keeps_the_url(): void
    {
        $before = $this->integration->id;

        [$again, $newSecret] = IntegrationSecrets::make()->provision($this->repository);

        $this->assertSame($before, $again->id, 'the integration id is in the URL the provider already has');
        $this->assertNotSame($this->secret, $newSecret->reveal(), 're-provisioning rotates the secret');
        $this->assertSame(1, WebhookIntegration::query()->where('repository_id', $this->repository->id)->count());

        // The old secret no longer verifies, which is what rotation means.
        $body = $this->pushBody('refs/heads/main', 'dddddddd'.str_repeat('0', 32));

        $this->postJson($this->url(), $this->decode($body), $this->githubHeaders($body, 'delivery-old-secret'))
            ->assertStatus(401);
    }

    /** The secret never leaves the model, even through `toArray()`. */
    public function test_the_integration_never_serialises_its_envelope(): void
    {
        $serialised = $this->integration->toArray();

        foreach (['ciphertext', 'wrapped_key', 'kek_fingerprint', 'envelope_version'] as $column) {
            $this->assertArrayNotHasKey($column, $serialised, $column.' must never reach a UI payload');
        }
    }

    // ------------------------------------------------------------- helpers

    private function url(): string
    {
        return '/_/webhook/'.Uuid::toText($this->integration->id);
    }

    private function pushBody(string $ref, string $after): string
    {
        return (string) json_encode([
            'ref' => $ref,
            'before' => str_repeat('0', 40),
            'after' => $after,
            'deleted' => false,
            'repository' => ['id' => 4242, 'full_name' => 'docup/docs'],
            'commits' => [
                ['id' => $after, 'message' => 'docs: update the guide', 'modified' => ['docs/index.md']],
            ],
        ]);
    }

    /**
     * 🛑 The signature is computed over `$body`, and `postJson` re-encodes
     * whatever array it is given — so the array has to round-trip from the
     * same bytes or every test here would be testing the re-encoding rather
     * than the signature.
     *
     * Laravel's `json_encode` of a decoded payload happens to reproduce the
     * original here because the fixtures are built by `json_encode` in the
     * first place. Where it would not — the GitLab test — `$this->call()`
     * sends the raw bytes instead.
     *
     * @return array<array-key, mixed>
     */
    private function decode(string $body): array
    {
        /** @var array<array-key, mixed> $decoded */
        $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);

        return $decoded;
    }

    /**
     * A GitLab push signed with Standard Webhooks, timestamped now.
     *
     * @return array{0: string, 1: array<string, string>}
     */
    private function gitlabStandardWebhooksDelivery(string $id): array
    {
        $this->repository->forceFill(['provider' => 'gitlab'])->save();

        // 🛑 RM-590: a real Standard Webhooks secret, `whsec_` and base64, as GitLab issues one.
        [$this->integration, $secret] = IntegrationSecrets::make()->provision($this->repository->refresh(), SignatureScheme::StandardWebhooks);
        $key = (string) SignatureScheme::standardWebhooksKey($secret->reveal());

        $body = (string) json_encode([
            'object_kind' => 'push',
            'ref' => 'refs/heads/main',
            'before' => str_repeat('0', 40),
            'after' => 'beef0123'.str_repeat('0', 32),
            'checkout_sha' => 'beef0123'.str_repeat('0', 32),
            'project_id' => 4242,
            'total_commits_count' => 1,
            'commits' => [['id' => 'beef0123', 'message' => 'docs: update', 'modified' => ['docs/index.md']]],
        ]);

        $signedAt = time();

        return [$body, [
            'webhook-id' => $id,
            'webhook-timestamp' => (string) $signedAt,
            'webhook-signature' => 'v1,'.base64_encode(
                hash_hmac('sha256', $id.'.'.$signedAt.'.'.$body, $key, true)
            ),
            'X-Gitlab-Event' => 'Push Hook',
            'Content-Type' => 'application/json',
        ]];
    }

    /** @return array<string, string> */
    private function githubHeaders(string $body, string $deliveryId): array
    {
        return [
            'X-Hub-Signature-256' => 'sha256='.hash_hmac('sha256', $body, $this->secret),
            'X-GitHub-Delivery' => $deliveryId,
            'X-GitHub-Event' => 'push',
        ];
    }

    /**
     * `$this->call()` takes CGI-style server variables, not header names.
     *
     * @param  array<string, string>  $headers
     * @return array<string, string>
     */
    private function serverHeaders(array $headers): array
    {
        $server = [];

        foreach ($headers as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }

        return $server;
    }

    private function assertAudited(string $reasonCode): void
    {
        $this->assertSame(
            1,
            $this->auditCount($reasonCode),
            '§8.19.3 requires the refusal to be audited, not merely refused',
        );
    }

    /**
     * 🛑 Read with raw SQL, as every other audit test does.
     *
     * §8.22's chain is append-only at the database level — the triggers
     * refuse an UPDATE or a DELETE from the application principal — and
     * there is deliberately no Eloquent model over it: a model invites a
     * `->save()` the trigger would reject at run time, in production, where
     * nobody is reading.
     */
    private function auditCount(string $reasonCode): int
    {
        return (int) DB::scalar(
            'SELECT COUNT(*) FROM `audit_events` WHERE `action` = ? AND `reason_code` = ?',
            ['webhook.delivery.refused', $reasonCode],
        );
    }

    /**
     * A component sourced from the repository and mounted on the version,
     * which is what makes the project a consumer of pushes to it.
     */
    private function attachComponent(): void
    {
        $component = new Component;
        $component->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'key' => 'docs-'.bin2hex(random_bytes(3)),
            'name' => 'Docs',
            'min_access' => AccessLevel::Public->value,
        ])->save();

        $source = new ComponentSource;
        $source->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'component_id' => $component->id,
            'repository_id' => $this->repository->id,
            'source_path' => '',
            'module' => 'ROOT',
            'priority' => 0,
            'state' => 'active',
        ])->save();

        $mount = new ComponentMount;
        $mount->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'project_version_id' => $this->version->id,
            'component_id' => $component->id,
            'mount_path' => '/',
            'selector_kind' => 'pinned_ref',
            'selector_value' => 'main',
            'is_required' => true,
            'is_primary' => true,
            'min_access_snapshot' => AccessLevel::Public->value,
        ])->save();
    }
}
