<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Tls;

use App\Auth\OrganisationContext;
use App\Models\Certificate;
use App\Models\Domain;
use App\Models\Organisation;
use App\Support\Uuid;
use App\Tls\CertificateSourceKind;
use App\Tls\Csr;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Testing\PendingCommand;
use Tests\TestCase;

/**
 * RM-312: `docup:tls:certificate` as an operator runs it, with no
 * organisation declared.
 *
 * The one test that ran the command before declared a context first, as test
 * set-up does, so it passed while the command failed on every real host with
 * `TenancyContextMissing`. Here nothing is declared when the command starts.
 */
final class CertificateCommandContextTest extends TestCase
{
    use DatabaseTransactions;

    private OrganisationContext $context;

    protected function setUp(): void
    {
        parent::setUp();

        $this->context = app(OrganisationContext::class);
    }

    protected function tearDown(): void
    {
        $this->context->forget();

        parent::tearDown();
    }

    public function test_an_upload_works_with_no_organisation_declared(): void
    {
        $host = 'docs.tenant-'.bin2hex(random_bytes(4)).'.example';
        $organisation = $this->domainFor($host);
        [$chain, $key] = Csr::selfSigned($host, Csr::key(), 30);
        $files = $this->write($chain, $key);

        $this->context->forget();
        $this->assertFalse($this->context->isDeclared(), 'the test must start where an operator starts');

        try {
            /** @var PendingCommand $command */
            $command = $this->artisan('docup:tls:certificate', [
                'host' => $host,
                '--source' => 'upload',
                '--chain' => $files[0],
                '--key' => $files[1],
            ]);
            $command->assertSuccessful();
            $command->run();
        } finally {
            array_map(unlink(...), $files);
        }

        $stored = $this->context->acrossAllOrganisations(
            static fn (): ?Certificate => Certificate::query()->where('host', $host)->first(),
        );

        $this->assertNotNull($stored, '🛑 RM-312: the command stored nothing');
        $this->assertSame(CertificateSourceKind::Uploaded, $stored->source);
        $this->assertSame($organisation, $stored->organisation_id, 'the certificate was written outside the domain\'s organisation');
        $this->assertFalse($this->context->isDeclared(), 'the command left an organisation declared behind it');
    }

    /**
     * 🛑 RM-613 (§8.10.13): an upload is not ACME, so an open breaker does not
     * refuse it, and a wrong upload does not open the breaker. An operator who
     * bought a certificate because ACME kept failing was refused, and a file
     * for the wrong host blocked ACME for the host.
     */
    public function test_an_upload_ignores_the_acme_breaker_and_never_trips_it(): void
    {
        $host = 'docs.tenant-'.bin2hex(random_bytes(4)).'.example';
        $this->domainFor($host);
        $this->context->spanAllOrganisations();
        Domain::query()->where('host', $host)->update(['issuance_blocked_until' => now()->addDay()]);

        [$chain, $key] = Csr::selfSigned($host, Csr::key(), 30);
        [$wrongChain, $wrongKey] = Csr::selfSigned('elsewhere.example', Csr::key(), 30);
        $files = [...$this->write($chain, $key), ...$this->write($wrongChain, $wrongKey)];
        $this->context->forget();

        try {
            /** @var PendingCommand $upload */
            $upload = $this->artisan('docup:tls:certificate', ['host' => $host, '--source' => 'upload', '--chain' => $files[0], '--key' => $files[1]]);
            $upload->assertSuccessful();
            $upload->run();

            $this->context->spanAllOrganisations();
            Domain::query()->where('host', $host)->update(['issuance_blocked_until' => null]);
            $this->context->forget();

            /** @var PendingCommand $wrong */
            $wrong = $this->artisan('docup:tls:certificate', ['host' => $host, '--source' => 'upload', '--chain' => $files[2], '--key' => $files[3]]);
            $wrong->assertFailed();
            $wrong->run();
        } finally {
            array_map(unlink(...), $files);
        }

        $blocked = $this->context->acrossAllOrganisations(static fn () => Domain::query()->where('host', $host)->value('issuance_blocked_until'));
        $this->assertNull($blocked, '🛑 a wrong upload opened the ACME breaker');
    }

    public function test_an_unknown_host_is_refused_with_no_organisation_declared(): void
    {
        /** @var PendingCommand $command */
        $command = $this->artisan('docup:tls:certificate', [
            'host' => 'nobody-'.bin2hex(random_bytes(4)).'.example',
            '--source' => 'upload',
        ]);
        $command->expectsOutputToContain('No domain row for')->assertFailed();
        $command->run();
    }

    // ------------------------------------------------------------- fixtures

    /** A verified custom domain for the host; returns its organisation's id. */
    private function domainFor(string $host): string
    {
        $this->context->spanAllOrganisations();

        $organisation = Organisation::query()->create([
            'name' => 'Hosted Co',
            'slug' => 'hosted-'.bin2hex(random_bytes(4)),
        ]);

        $this->context->for($organisation->id);

        (new Domain)->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $organisation->id,
            'host' => $host,
            'kind' => 'custom',
            'state' => 'active',
            'verified_at' => Carbon::now(),
        ])->save();

        return $organisation->id;
    }

    /** @return array{0: string, 1: string} the chain's and the key's paths */
    private function write(string $chain, string $key): array
    {
        $directory = storage_path('framework/testing');

        if (! is_dir($directory)) {
            mkdir($directory, 0o755, true);
        }

        $stem = $directory.'/rm312-'.bin2hex(random_bytes(4));
        file_put_contents($stem.'.pem', $chain);
        file_put_contents($stem.'.key', $key);

        return [$stem.'.pem', $stem.'.key'];
    }
}
