<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Tls;

use App\Auth\OrganisationContext;
use App\Credentials\EnvelopeCipher;
use App\Models\Domain;
use App\Models\Organisation;
use App\Support\Uuid;
use App\Tls\CertificateSourceKind;
use App\Tls\CertificateStore;
use App\Tls\Csr;
use App\Tls\IssuedCertificate;
use App\Tls\PermittedHosts;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Tests\Support\FailsUnderEndToEnd;
use Tests\TestCase;

/**
 * 🛑 The edge's negotiated protocol floor and forward secrecy, measured
 * against a certificate this test put there itself (§9.3, ASVS 5.0.0 V12.1.1,
 * V12.1.2, V12.2.1).
 *
 * Phase 37 first wrote this as a shell probe in the TLS CI job, and the probe
 * was wrong in the way that matters: it opened handshakes against a hostname
 * with **no certificate**. Every legacy protocol was refused, so the probe
 * reported the floor holding, while what it had actually measured was a
 * missing certificate. Then TLS 1.2 was refused for the same reason and the
 * job went red, which is the only reason anybody looked.
 *
 * That is the exact failure mode the corpus job's driver-count floor exists to
 * prevent, arrived at from the other direction: a gate whose failure mode is
 * "silently measured nothing" is worse than no gate, because it is believed.
 *
 * So the premise is established rather than assumed. The test uploads a
 * self-signed certificate for its own host, asserts a handshake completes at
 * all, and only then asks the questions worth asking - and when the local
 * OpenSSL cannot even offer a deprecated protocol, that is a FAILURE, because
 * a client that cannot ask the question cannot answer it either.
 */
final class ProtocolFloorTest extends TestCase
{
    use FailsUnderEndToEnd;

    /**
     * Protocols that must not negotiate.
     *
     * TLS 1.0 and 1.1 are deprecated by RFC 8996. SSLv3 is absent because
     * OpenSSL 3 removes the client code entirely, so its refusal could only
     * ever be the client's.
     *
     * @var list<string>
     */
    private const array DEPRECATED = ['-tls1', '-tls1_1'];

    /** @var list<string> */
    private const array CURRENT = ['-tls1_2', '-tls1_3'];

    private OrganisationContext $context;

    private Organisation $organisation;

    /** @var list<string> */
    private array $hosts = [];

    private string $host = '';

    protected function setUp(): void
    {
        parent::setUp();

        if (! $this->proxyIsListening()) {
            $this->skipOrFailEndToEnd('nothing is listening on 127.0.0.1:443 in this container');
        }

        config(['cache.default' => 'redis']);

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $this->organisation = Organisation::query()->firstOrCreate(
            ['slug' => 'tls-protocol-floor'],
            ['name' => 'TLS Protocol Floor'],
        );

        $this->context->for($this->organisation->id);

        $this->host = $this->certifiedDomain('floor-'.bin2hex(random_bytes(4)).'.example.test');
    }

    protected function tearDown(): void
    {
        if (isset($this->context)) {
            $this->context->spanAllOrganisations();

            foreach ($this->hosts as $host) {
                Domain::query()->where('host', $host)->delete();
                Cache::forget('tls:permit:'.hash('sha256', $host));
            }

            PermittedHosts::invalidate();
        }

        parent::tearDown();
    }

    /**
     * 🛑 The premise, asserted first and on its own.
     *
     * Every other assertion in this file reads a refusal as evidence about the
     * protocol. That inference is only valid if a handshake to this host
     * completes when nothing is being withheld - so this is the test that
     * makes the rest of the file mean anything, and it is deliberately the
     * first one.
     */
    public function test_a_handshake_completes_when_nothing_is_restricted(): void
    {
        $output = $this->probe([]);

        $this->assertNotSame(
            '',
            $this->negotiated($output),
            'the edge presented no certificate for its own host, so this file can measure '
            .'nothing: '.$this->summarise($output),
        );
    }

    /** No deprecated protocol negotiates, and the client could offer each one. */
    public function test_no_deprecated_protocol_negotiates(): void
    {
        foreach (self::DEPRECATED as $protocol) {
            /*
             * 🛑 `DEFAULT@SECLEVEL=0`, because OpenSSL 3.5 answers `-tls1`
             * with "no protocols available" at its default security level -
             * the CLIENT refuses, and a gate reading that as the server's
             * refusal would pass against an edge that happily accepts TLS
             * 1.0.
             */
            $output = $this->probe([$protocol, '-cipher', 'DEFAULT@SECLEVEL=0']);

            $this->assertStringNotContainsString(
                'no protocols available',
                $output,
                'this OpenSSL would not offer '.ltrim($protocol, '-').', so the floor was NOT '
                .'tested; the gate must fail rather than report a pass it did not earn',
            );

            $this->assertSame(
                '',
                $this->negotiated($output),
                'the edge completed a handshake at '.ltrim($protocol, '-').': '
                .$this->summarise($output),
            );
        }
    }

    /**
     * Both current protocols negotiate, and each negotiates forward secrecy.
     *
     * 🛑 Read from the suite actually negotiated rather than from a cipher
     * list, because this installation configures no cipher list at all - the
     * shipped edge takes its defaults, which `EdgeTlsPolicyTest` asserts, and
     * a test that read a configured list would be reading nothing.
     */
    public function test_both_current_protocols_negotiate_forward_secrecy(): void
    {
        foreach (self::CURRENT as $protocol) {
            $output = $this->probe([$protocol]);
            $cipher = $this->negotiated($output);

            $this->assertNotSame(
                '',
                $cipher,
                'the edge refused '.ltrim($protocol, '-').': '.$this->summarise($output),
            );

            $this->assertMatchesRegularExpression(
                '/^(TLS_AES_|TLS_CHACHA20_|ECDHE-|DHE-)/',
                $cipher,
                ltrim($protocol, '-').' negotiated a suite with no forward secrecy: '.$cipher,
            );
        }
    }

    /**
     * A verified, serving domain with a certificate of its own in the database.
     *
     * Self-signed on purpose: what is under test is the protocol the edge will
     * negotiate, not whether a client would trust the chain, and an uploaded
     * certificate removes the ACME dependency that made the first version of
     * this measurement meaningless.
     */
    private function certifiedDomain(string $host): string
    {
        $this->hosts[] = $host;

        Domain::query()->where('host', $host)->delete();

        $domain = new Domain;
        $domain->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'host' => $host,
            'kind' => 'custom',
            'state' => 'active',
            'verified_at' => Carbon::now(),
        ])->save();

        PermittedHosts::invalidate();

        // §8.10.11's live-DNS condition cannot be met for a name that exists
        // only in this container, so the verdict is warmed; see
        // `EdgeHandshakeTest` for why that is the right seam.
        Cache::put('tls:permit:'.hash('sha256', $host), 'permitted', 600);

        [$chain, $key] = Csr::selfSigned($host, Csr::key(), 30);

        (new CertificateStore(app(EnvelopeCipher::class)))->store(
            $host,
            IssuedCertificate::fromPem($chain, $key),
            CertificateSourceKind::Uploaded,
        );

        return $host;
    }

    /**
     * One handshake attempt against the local edge.
     *
     * @param  list<string>  $arguments  extra `s_client` arguments
     */
    private function probe(array $arguments): string
    {
        $command = sprintf(
            'timeout 30 openssl s_client %s -connect 127.0.0.1:443 -servername %s 2>&1 </dev/null',
            implode(' ', array_map(escapeshellarg(...), $arguments)),
            escapeshellarg($this->host),
        );

        return (string) shell_exec($command);
    }

    /**
     * The suite actually negotiated, or an empty string.
     *
     * 🛑 `s_client` prints `Cipher is (NONE)` on a FAILED handshake, so
     * matching on `Cipher is` alone inverts every assertion in this file at
     * once. A negotiated connection is one whose cipher is not `(NONE)`.
     */
    private function negotiated(string $output): string
    {
        if (preg_match('/Cipher is ([^\s]+)/', $output, $m) !== 1) {
            return '';
        }

        return $m[1] === '(NONE)' ? '' : $m[1];
    }

    /** The lines worth putting in a failure message. */
    private function summarise(string $output): string
    {
        $kept = [];

        foreach (explode("\n", $output) as $line) {
            if (preg_match('/(Cipher is|Protocol|alert|error|CN ?=)/i', $line) === 1) {
                $kept[] = trim($line);
            }
        }

        return implode(' | ', array_slice($kept, 0, 6));
    }

    private function proxyIsListening(): bool
    {
        $socket = @fsockopen('127.0.0.1', 443, $errno, $error, 2);

        if ($socket === false) {
            return false;
        }

        fclose($socket);

        return true;
    }
}
