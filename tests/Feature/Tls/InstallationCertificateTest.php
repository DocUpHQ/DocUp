<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Tls;

use App\Auth\OrganisationContext;
use App\Models\Certificate;
use App\Tls\CertificateSourceKind;
use App\Tls\CertificateStore;
use App\Tls\Csr;
use App\Tls\IssuedCertificate;
use App\Tls\WildcardZones;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Testing\PendingCommand;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * 🛑 RM-381: the certificates an operator brings for the installation itself
 * (§8.10.10 as amended, §8.10.14).
 *
 * The manual asks the operator for a wildcard and says this command imports
 * it. It refused every name the installation serves under, because none of
 * them has a domain row, so the dashboard and every project's own address
 * failed their TLS handshake on an installation with nothing in front of it.
 */
final class InstallationCertificateTest extends TestCase
{
    use DatabaseTransactions;

    private OrganisationContext $context;

    protected function setUp(): void
    {
        parent::setUp();

        $this->context = app(OrganisationContext::class);

        config(['docup.origins' => [
            'app' => 'admin.dashboard-381.example',
            'docs' => 'docs-381.example',
            'preview' => 'previews-381.example',
            'assets' => 'assets.docs-381.example',
        ]]);
    }

    protected function tearDown(): void
    {
        $this->context->forget();

        parent::tearDown();
    }

    /** @return array<string, array{string, string}> an own name, and a hostname a browser would ask for under it */
    public static function ownNames(): array
    {
        return [
            'the dashboard' => ['admin.dashboard-381.example', 'admin.dashboard-381.example'],
            'the asset host' => ['assets.docs-381.example', 'assets.docs-381.example'],
            'the documentation apex' => ['docs-381.example', 'docs-381.example'],
            'every project' => ['*.docs-381.example', 'handbook.docs-381.example'],
            'the preview apex' => ['previews-381.example', 'previews-381.example'],
            'every preview' => ['*.previews-381.example', 'pr-7.previews-381.example'],
        ];
    }

    #[DataProvider('ownNames')]
    public function test_the_installations_own_name_is_imported_and_served(string $name, string $asked): void
    {
        $this->assertSame(204, $this->handshake($asked)->getStatusCode(), 'nothing may be served before the import');

        [$chain, $key] = Csr::selfSigned($name, Csr::key(), 30);
        $this->import($name, $chain, $key)->expectsOutputToContain($name.' now serves')->assertSuccessful()->run();

        $stored = $this->held($name);
        $this->assertNotNull($stored);
        $this->assertSame(CertificateSourceKind::Uploaded, $stored->source);
        $this->assertNull($stored->organisation_id, 'the installation’s certificate belongs to no organisation');
        $this->assertFalse($this->context->isDeclared(), 'the command left an organisation declared behind it');

        $served = $this->handshake($asked);
        $served->assertOk();
        $this->assertStringContainsString(trim($chain), (string) $served->getContent());
    }

    /** 🛑 The wildcard answers for one label under its own apex, and for nobody else's hostname. */
    public function test_the_wildcard_answers_only_for_the_installations_own_addresses(): void
    {
        [$chain, $key] = Csr::selfSigned('*.docs-381.example', Csr::key(), 30);
        $this->import('*.docs-381.example', $chain, $key)->assertSuccessful()->run();

        $this->handshake('handbook.docs-381.example')->assertOk();

        foreach (['a.handbook.docs-381.example', 'docs-381.example', 'notdocs-381.example', 'docs.customer.example'] as $other) {
            $this->assertSame(204, $this->handshake($other)->getStatusCode(), $other.' was answered with the installation’s wildcard');
        }
    }

    /** A project with a certificate of its own keeps it. */
    public function test_an_exact_certificate_comes_before_the_wildcard(): void
    {
        [$wildcard, $wildcardKey] = Csr::selfSigned('*.docs-381.example', Csr::key(), 30);
        [$exact, $exactKey] = Csr::selfSigned('handbook.docs-381.example', Csr::key(), 30);

        $this->context->acrossAllOrganisations(function () use ($wildcard, $wildcardKey, $exact, $exactKey): void {
            $store = app(CertificateStore::class);
            $store->store('*.docs-381.example', IssuedCertificate::fromPem($wildcard, $wildcardKey), CertificateSourceKind::Uploaded);
            $store->store('handbook.docs-381.example', IssuedCertificate::fromPem($exact, $exactKey), CertificateSourceKind::Uploaded);
        });

        $this->assertStringContainsString(trim($exact), (string) $this->handshake('handbook.docs-381.example')->getContent());
        $this->assertStringContainsString(trim($wildcard), (string) $this->handshake('other.docs-381.example')->getContent());
    }

    /** Renewing is importing again: the new certificate is the only active one. */
    public function test_a_renewal_replaces_the_certificate(): void
    {
        [$old, $oldKey] = Csr::selfSigned('admin.dashboard-381.example', Csr::key(), 10);
        [$new, $newKey] = Csr::selfSigned('admin.dashboard-381.example', Csr::key(), 90);

        $this->import('admin.dashboard-381.example', $old, $oldKey)->assertSuccessful()->run();
        // As typed by hand: the name is a hostname, so its case and a trailing dot say nothing.
        $this->import('Admin.Dashboard-381.example.', $new, $newKey)->assertSuccessful()->run();

        $this->assertStringContainsString(trim($new), (string) $this->handshake('admin.dashboard-381.example')->getContent());
        $this->assertSame(['active', 'superseded'], $this->context->acrossAllOrganisations(
            static fn (): array => Certificate::query()->where('host', 'admin.dashboard-381.example')->orderBy('state')->pluck('state')->all(),
        ));
    }

    /** 🛑 §8.10.10: DocUp never issues for these names, and the refusal says what to do instead. */
    public function test_docup_does_not_issue_for_its_own_names(): void
    {
        foreach (['acme', 'development'] as $source) {
            /** @var PendingCommand $command */
            $command = $this->artisan('docup:tls:certificate', ['host' => '*.docs-381.example', '--source' => $source]);
            $command->expectsOutputToContain('--source=upload')->assertFailed()->run();
        }

        $this->assertNull($this->held('*.docs-381.example'));
    }

    public function test_a_certificate_for_another_name_is_refused(): void
    {
        [$chain, $key] = Csr::selfSigned('somewhere-else.example', Csr::key(), 30);
        $this->import('admin.dashboard-381.example', $chain, $key)->assertFailed()->run();

        $this->assertNull($this->held('admin.dashboard-381.example'));
    }

    /** A file that is not there, or is closed to the command, is an answer and not a stack trace. */
    public function test_a_file_the_command_cannot_read_is_named(): void
    {
        [$chain, $key] = Csr::selfSigned('admin.dashboard-381.example', Csr::key(), 30);

        foreach (['chain', 'key'] as $missing) {
            /** @var PendingCommand $command */
            $command = $this->artisan('docup:tls:certificate', [
                'host' => 'admin.dashboard-381.example',
                '--source' => 'upload',
                '--chain' => $missing === 'chain' ? '/nowhere/chain.pem' : $this->write('chain', $chain),
                '--key' => $missing === 'key' ? '/nowhere/key.pem' : $this->write('key', $key),
            ]);
            $command->expectsOutputToContain('--'.$missing.' must name a file this command can read')->assertFailed()->run();
        }
    }

    /** The names the operator guide tells the operator to import, for this configuration. */
    public function test_the_names_an_operator_imports(): void
    {
        $this->assertSame([
            'admin.dashboard-381.example',
            'docs-381.example', '*.docs-381.example',
            'previews-381.example', '*.previews-381.example',
            'assets.docs-381.example',
        ], WildcardZones::certificateNames());

        // Previews are off without an apex (§8.1.4), and a shared asset host is one name, not two.
        config(['docup.origins.preview' => null, 'docup.origins.assets' => 'docs-381.example']);
        $this->assertSame(
            ['admin.dashboard-381.example', 'docs-381.example', '*.docs-381.example'],
            WildcardZones::certificateNames(),
        );
        $this->assertNull(WildcardZones::wildcardFor('pr-7.previews-381.example'));
    }

    // ------------------------------------------------------------- helpers

    /** @return TestResponse<Response> what the edge is told at a handshake */
    private function handshake(string $host): TestResponse
    {
        return $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
            ->get('http://127.0.0.1/_/edge/certificate?server_name='.rawurlencode($host));
    }

    private function held(string $host): ?Certificate
    {
        return $this->context->acrossAllOrganisations(
            static fn (): ?Certificate => Certificate::query()->where('active_host', $host)->first(),
        );
    }

    private function import(string $host, string $chain, string $key): PendingCommand
    {
        /** @var PendingCommand $command */
        $command = $this->artisan('docup:tls:certificate', [
            'host' => $host,
            '--source' => 'upload',
            '--chain' => $this->write('chain', $chain),
            '--key' => $this->write('key', $key),
        ]);

        return $command;
    }

    /** One PEM file for the command to read, removed when the test ends. */
    private function write(string $what, string $pem): string
    {
        $directory = storage_path('framework/testing');

        if (! is_dir($directory)) {
            mkdir($directory, 0o755, true);
        }

        $path = $directory.'/rm381-'.bin2hex(random_bytes(4)).'.'.$what.'.pem';
        file_put_contents($path, $pem);
        $this->beforeApplicationDestroyed(static fn (): bool => unlink($path));

        return $path;
    }
}
