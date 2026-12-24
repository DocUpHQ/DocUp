<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Artifacts\Exceptions\IngestRejected;
use App\Artifacts\Publisher;
use App\Auth\Invitations;
use App\Auth\OrganisationContext;
use App\Auth\Providers\Bindings;
use App\Auth\Role;
use App\Credentials\EnvelopeCipher;
use App\Domains\Domains;
use App\Egress\TlsHandshake;
use App\Models\CertificateIssuanceAttempt;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\User;
use App\Notifications\CatalogueNotification;
use App\Notifications\NotificationEvent;
use App\Support\Uuid;
use App\Tls\Acme\AcmeAccountKey;
use App\Tls\TlsProber;
use App\Webhooks\Outgoing\Endpoints;
use App\Webhooks\Outgoing\OutgoingWebhooks;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\PendingCommand;
use Laravel\Fortify\Events\TwoFactorAuthenticationConfirmed;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\ArchiveWriter;
use Tests\TestCase;

/**
 * §8.18.1's catalogue events reach someone from the code path they describe (RM-192).
 *
 * The catalogue declared sixteen events and nine had no producer, so a
 * subscription to any of them was a promise nothing kept. Each test here drives
 * the real code path and asserts the event reached its default audience,
 * which is the only proof a producer exists: an enum case that nothing
 * dispatches passes every test of the dispatcher.
 */
final class CatalogueProducersTest extends TestCase
{
    use DatabaseTransactions;

    private Organisation $organisation;

    private Project $project;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        Storage::fake('artifacts');

        $context = app(OrganisationContext::class);
        $context->spanAllOrganisations();

        $this->organisation = Organisation::query()->create([
            'name' => 'Produced',
            'slug' => 'prod-'.bin2hex(random_bytes(4)),
        ]);

        $context->for($this->organisation->id);

        $this->project = Project::query()->create([
            'slug' => 'prod-'.bin2hex(random_bytes(3)),
            'name' => 'Produced',
            'visibility' => 'public',
        ]);

        // An organisation administrator owns the organisation and, through
        // the role model, every project in it: one default recipient for
        // both audiences these events use.
        $this->owner = User::query()->create([
            'name' => 'Owner',
            'email' => 'owner-'.bin2hex(random_bytes(4)).'@example.test',
            'password' => 'x',
        ]);

        DB::table('role_assignments')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'subject_type' => 'user',
            'subject_id' => $this->owner->id,
            'scope_type' => 'organisation',
            'scope_id' => $this->organisation->id,
            'role' => Role::OrgAdmin->value,
            'source' => 'manual',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    protected function tearDown(): void
    {
        app(OrganisationContext::class)->forget();

        parent::tearDown();
    }

    #[Test]
    public function an_upload_over_the_byte_quota_tells_the_projects_owners(): void
    {
        config(['artifacts.quotas.organisation_artifact_bytes' => 8]);

        // project_id is not fillable, as in PublishPointerTest.
        $version = new ProjectVersion;
        $version->forceFill([
            'organisation_id' => $this->organisation->id,
            'project_id' => $this->project->id,
            'slug' => 'latest',
            'kind' => 'channel',
            'language' => 'en',
            'publish_mode' => ProjectVersion::defaultPublishModeFor('channel'),
        ])->save();

        try {
            app(Publisher::class)->publishUpload($version, $this->archive());
            $this->fail('the quota did not refuse the upload');
        } catch (IngestRejected $refused) {
            $this->assertSame('contract.quota_exceeded', $refused->rejection->value);
        }

        $this->assertEvent('quota.exceeded', [
            'version: latest',
            'quota: organisation_artifact_bytes',
            'limit: 8',
            'identifier: contract.quota_exceeded',
        ]);
    }

    #[Test]
    public function a_failed_certificate_issuance_tells_the_organisations_owners(): void
    {
        $domain = app(Domains::class)->add($this->organisation->id, 'tls-'.bin2hex(random_bytes(4)).'.example');

        /*
         * An ACME issuance that fails, because only asking an authority trips
         * the breaker that counts it (RM-613): an upload the operator ran is
         * answered at their terminal. The authority is not reachable from the
         * test, which is a refusal like any other.
         */
        $label = 'notify-'.bin2hex(random_bytes(3));
        $id = Uuid::v7();
        [, $sealed] = (new AcmeAccountKey(app(EnvelopeCipher::class)))->create($id);

        DB::table('acme_accounts')->insert([
            'id' => $id,
            'label' => $label,
            'kind' => 'internal',
            'directory_url' => 'https://acme.invalid/directory',
            'contact' => 'ops@example.test',
            'envelope_version' => $sealed->version,
            'kek_fingerprint' => $sealed->kekFingerprint,
            'wrapped_key' => $sealed->wrappedKey,
            'ciphertext' => $sealed->ciphertext,
            'state' => 'registered',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        /** @var PendingCommand $command */
        $command = $this->artisan('docup:tls:certificate', [
            'host' => $domain->host,
            '--source' => 'acme',
            '--account' => $label,
            '--force' => true,
        ]);
        $command->assertFailed();
        $command->run();

        $this->assertEvent('certificate.issuance_failing', [
            'host: '.$domain->host,
            'count: 1',
        ]);
    }

    /** RM-607: the proxy's failed issuance, found by the prober, is told as the command's is. */
    #[Test]
    public function a_failed_on_demand_issuance_tells_the_organisations_owners(): void
    {
        $domain = app(Domains::class)->add($this->organisation->id, 'edge-'.bin2hex(random_bytes(4)).'.example');
        $domain->forceFill(['state' => 'active', 'verified_at' => now()])->save();
        CertificateIssuanceAttempt::query()->create([
            'host' => $domain->host, 'registered_domain' => 'x', 'source' => 'edge',
            'outcome' => 'permitted', 'attempted_at' => now()->subMinute(),
        ]);

        $handshake = new class implements TlsHandshake
        {
            public function probe(string $host, int $port = 443): array
            {
                return ['trusted' => false, 'error' => 'tls: no certificate available', 'certificate' => null];
            }
        };
        (new TlsProber($handshake))->probe($domain);

        $this->assertEvent('certificate.issuance_failing', [
            'host: '.$domain->host,
            'count: 1',
            'failure_identifier: tls.no_certificate_served',
        ]);
    }

    #[Test]
    public function a_new_organisation_binding_tells_the_organisations_owners(): void
    {
        app(Bindings::class)->create(
            scopeType: 'organisation',
            scopeId: $this->organisation->id,
            type: 'reader_token',
            name: 'Partner tokens',
            organisationId: $this->organisation->id,
        );

        $this->assertEvent('installation.idp_binding_created', ['identifier: reader_token']);
    }

    #[Test]
    public function an_installation_binding_has_no_organisation_to_tell(): void
    {
        app(Bindings::class)->create(
            scopeType: 'installation',
            scopeId: null,
            type: 'reader_token',
            name: 'Installation tokens',
        );

        Notification::assertNothingSentTo($this->owner);
    }

    /** 🛑 The role and nothing else: not the address, and never the code. */
    #[Test]
    public function an_invitation_tells_the_organisations_owners(): void
    {
        [, $code] = app(Invitations::class)->issue($this->organisation, 'newcomer@example.test', Role::OrgMember, $this->owner);

        $this->assertEvent('member.invited', ['role: org_member']);

        Notification::assertSentTo(
            $this->owner,
            CatalogueNotification::class,
            function (CatalogueNotification $sent) use ($code): bool {
                $mail = json_encode($sent->toMail($this->owner)->toArray(), JSON_THROW_ON_ERROR);

                $this->assertStringNotContainsString($code, $mail);
                $this->assertStringNotContainsString('newcomer@example.test', $mail);

                return true;
            },
        );
    }

    #[Test]
    public function a_password_reset_tells_the_account_holder_and_nobody_else(): void
    {
        $member = $this->person();

        $this->post('/reset-password', [
            'token' => Password::broker()->createToken($member),
            'email' => $member->email,
            'password' => 'A long enough passphrase 42',
            'password_confirmation' => 'A long enough passphrase 42',
        ])->assertSessionHasNoErrors();

        $this->assertTold($member, 'user.password_reset');
    }

    /** Fortify's own event, as its confirm action fires it inside the audited transaction. */
    #[Test]
    public function turning_on_two_step_sign_in_tells_the_account_holder_and_nobody_else(): void
    {
        $member = $this->person();

        DB::transaction(function () use ($member): void {
            TwoFactorAuthenticationConfirmed::dispatch($member);
            Notification::assertNothingSent();
        });

        $this->assertTold($member, 'user.mfa_enrolled');
    }

    /** One message, to the person's address, naming the event. */
    private function assertTold(User $person, string $event): void
    {
        Notification::assertNothingSentTo($this->owner);
        Notification::assertSentOnDemandTimes(CatalogueNotification::class, 1);
        Notification::assertSentOnDemand(
            CatalogueNotification::class,
            static fn (CatalogueNotification $sent, array $channels, AnonymousNotifiable $to): bool => $to->routes['mail'] === $person->email
                && $sent->toArray($to)['event'] === $event,
        );
    }

    private function person(): User
    {
        return User::query()->create([
            'name' => 'Member',
            'email' => 'member-'.bin2hex(random_bytes(4)).'@example.test',
            'password' => 'x',
        ]);
    }

    /**
     * 🛑 A paused webhook endpoint is audited and its organisation's owners
     * are told. It was neither, so events silently stopped reaching it and
     * left nothing to replay (RM-793, B16-10). The host, never the address.
     */
    #[Test]
    public function a_paused_webhook_endpoint_tells_the_organisations_owners(): void
    {
        [$endpoint] = app(Endpoints::class)->create(
            organisationId: $this->organisation->id,
            url: 'https://hooks.example.com/docup/T0K3N',
            events: [NotificationEvent::BuildFailed->value],
        );
        $endpoint->forceFill(['consecutive_failures' => OutgoingWebhooks::AUTO_DISABLE_AFTER - 1])->save();

        $penalise = new \ReflectionMethod(OutgoingWebhooks::class, 'penalise');
        $penalise->invoke(app(OutgoingWebhooks::class), $endpoint);

        $this->assertSame('auto_disabled', $endpoint->refresh()->state);

        $audit = DB::table('audit_events')->where('action', 'webhook.endpoint.auto_disabled')->where('subject_id', $endpoint->id)->sole();
        $payload = json_decode((string) $audit->payload, true);
        $this->assertSame('hooks.example.com', $payload['host'] ?? null);
        $this->assertSame(OutgoingWebhooks::AUTO_DISABLE_AFTER, $payload['consecutive_failures'] ?? null);

        $this->assertEvent('webhook.endpoint_disabled', ['host: hooks.example.com']);

        // A failure after the pause is not a second pause.
        $penalise->invoke(app(OutgoingWebhooks::class), $endpoint->refresh());
        $this->assertSame(1, DB::table('audit_events')->where('action', 'webhook.endpoint.auto_disabled')->where('subject_id', $endpoint->id)->count());
    }

    /**
     * The event reached the owner, and its mail states each fact given.
     *
     * @param  list<string>  $facts  lines the mail must carry
     */
    private function assertEvent(string $event, array $facts): void
    {
        Notification::assertSentTo(
            $this->owner,
            CatalogueNotification::class,
            function (CatalogueNotification $sent) use ($event, $facts): bool {
                if ($sent->toArray($this->owner)['event'] !== $event) {
                    return false;
                }

                $lines = array_map(strval(...), $sent->toMail($this->owner)->introLines);

                foreach ($facts as $fact) {
                    $this->assertContains($fact, $lines);
                }

                return true;
            },
        );
    }

    /** A built tree larger than the eight-byte quota above, in the shape an upload takes. */
    private function archive(): string
    {
        $directory = storage_path('framework/testing');

        if (! is_dir($directory)) {
            mkdir($directory, 0o755, true);
        }

        return (new ArchiveWriter)
            ->add('html/index.html', '<!doctype html><title>x</title><p>more than eight bytes</p>')
            ->toTarGz($directory.'/producers-'.bin2hex(random_bytes(4)).'.tar.gz');
    }
}
