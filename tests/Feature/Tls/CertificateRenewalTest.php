<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Tls;

use App\Auth\OrganisationContext;
use App\Credentials\EnvelopeCipher;
use App\Models\AcmeAccount;
use App\Models\CertificateIssuanceAttempt;
use App\Models\Domain;
use App\Models\Organisation;
use App\Support\Uuid;
use App\Tls\Acme\AcmeAccountKey;
use App\Tls\CertificateSourceKind;
use App\Tls\CertificateStore;
use App\Tls\DevelopmentCertificateSource;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

/**
 * 🛑 §8.10.14 (RM-609): a certificate DocUp obtained over ACME is renewed at
 * two thirds of its life. Nothing renewed one, so an air-gapped
 * installation's certificates expired and its sites went down.
 */
final class CertificateRenewalTest extends TestCase
{
    use DatabaseTransactions;

    private OrganisationContext $context;

    private Organisation $organisation;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();
        $this->organisation = Organisation::query()->create(['name' => 'Renewed Co', 'slug' => 'renew-'.bin2hex(random_bytes(4))]);
        $this->context->for($this->organisation->id);
    }

    protected function tearDown(): void
    {
        $this->context->forget();

        parent::tearDown();
    }

    /** Due is past two thirds of its life; younger ones, and uploads, are left alone. */
    public function test_only_acme_certificates_past_two_thirds_of_their_life_are_due(): void
    {
        $account = $this->account();
        $due = $this->stored('due-'.bin2hex(random_bytes(3)).'.example', CertificateSourceKind::InternalAcme, $account, livedDays: 61, lifeDays: 90);
        $young = $this->stored('young-'.bin2hex(random_bytes(3)).'.example', CertificateSourceKind::InternalAcme, $account, livedDays: 30, lifeDays: 90);
        $uploaded = $this->stored('up-'.bin2hex(random_bytes(3)).'.example', CertificateSourceKind::Uploaded, null, livedDays: 80, lifeDays: 90);

        $output = new BufferedOutput;
        $this->assertSame(0, Artisan::call('docup:tls:renew', ['--dry-run' => true], $output));
        $listed = $output->fetch();

        $this->assertStringContainsString('due: '.$due.' (account '.$account->label.')', $listed, '🛑 a certificate past two thirds of its life is not due');
        $this->assertStringNotContainsString($young, $listed);
        $this->assertStringNotContainsString($uploaded, $listed, 'an uploaded certificate is the operator\'s to replace');
    }

    /**
     * 🛑 A renewal is an issuance: it goes through `docup:tls:certificate`,
     * so it is recorded, spends the budget and opens the breaker when the
     * authority refuses. The authority here is unreachable, a refusal like
     * any other.
     */
    public function test_a_due_certificate_is_renewed_through_the_issuance_command(): void
    {
        $host = 'renew-'.bin2hex(random_bytes(3)).'.example';
        $this->stored($host, CertificateSourceKind::InternalAcme, $this->account(), livedDays: 61, lifeDays: 90);

        $this->assertSame(1, Artisan::call('docup:tls:renew'), 'a refused renewal is a failed run');

        $this->assertSame(1, CertificateIssuanceAttempt::query()->where('host', $host)->where('outcome', 'failed')->count(), '🛑 the scheduled run never asked for a new certificate');
        $this->assertNotNull(Domain::query()->where('host', $host)->value('issuance_blocked_until'), 'the breaker counts a failed renewal');
    }

    private function account(): AcmeAccount
    {
        $id = Uuid::v7();
        [, $sealed] = (new AcmeAccountKey(app(EnvelopeCipher::class)))->create($id);
        $account = new AcmeAccount;
        $account->forceFill([
            'id' => $id,
            'label' => 'renew-'.bin2hex(random_bytes(4)),
            'kind' => 'internal',
            'directory_url' => 'https://acme.invalid/directory',
            'contact' => 'tls@docup.test',
            'envelope_version' => $sealed->version,
            'kek_fingerprint' => $sealed->kekFingerprint,
            'wrapped_key' => $sealed->wrappedKey,
            'ciphertext' => $sealed->ciphertext,
            'state' => 'registered',
        ])->save();

        return $account;
    }

    /** A stored, active certificate for a new domain, aged as asked. */
    private function stored(string $host, CertificateSourceKind $kind, ?AcmeAccount $account, int $livedDays, int $lifeDays): string
    {
        $domain = new Domain;
        $domain->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'host' => $host,
            'kind' => 'custom',
            'state' => 'active',
            'verified_at' => Carbon::now(),
        ])->save();

        $certificate = (new CertificateStore(app(EnvelopeCipher::class)))->store(
            $host,
            (new DevelopmentCertificateSource('testing'))->issue($host),
            $kind,
            $domain,
            $account?->id,
        );
        $certificate->forceFill([
            'not_before' => Carbon::now()->subDays($livedDays),
            'not_after' => Carbon::now()->subDays($livedDays)->addDays($lifeDays),
        ])->save();

        return $host;
    }
}
