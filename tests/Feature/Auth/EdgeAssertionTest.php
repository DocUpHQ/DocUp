<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Auth\Providers\EdgeAssertion;
use Illuminate\Http\Request;
use Tests\TestCase;

/**
 * 🛑 §8.9.4 and §8.12.17: what the edge may assert, asked directly.
 *
 * The header-trust and mTLS suites show a login admitted or refused. They
 * cannot show which check refused it, and several refusals look alike from
 * outside: a header never read, a header read and empty, a header sent
 * twice, a peer that is not the terminator. This file tells them apart.
 */
final class EdgeAssertionTest extends TestCase
{
    private const string TERMINATOR = '127.0.0.1';

    /** @var string[] */
    private array $proxies = [];

    /** @var int<0, 63> */
    private int $headerSet = 0;

    protected function setUp(): void
    {
        parent::setUp();

        /* `from()` asks Symfony, whose trusted proxies are static: kept here and put back after. */
        $this->proxies = Request::getTrustedProxies();
        /* Symfony's never-set -1 is put back as 0: with no proxy trusted, the set is never read. */
        $this->headerSet = max(0, min(63, Request::getTrustedHeaderSet()));
        Request::setTrustedProxies([self::TERMINATOR], Request::HEADER_X_FORWARDED_FOR);

        config()->set('docup.auth.asserted_identity.subject_header', 'X-Remote-User');
        config()->set('docup.auth.asserted_identity.secret_header', 'X-Assertion-Secret');
        config()->set('docup.auth.client_certificate.header', 'X-Client-Cert');
        config()->set('docup.auth.client_certificate.verdict_header', 'X-Client-Verify');
    }

    protected function tearDown(): void
    {
        Request::setTrustedProxies($this->proxies, $this->headerSet);

        parent::tearDown();
    }

    public function test_the_terminator_asserts_each_configured_header(): void
    {
        $assertion = EdgeAssertion::from($this->request([
            'X-Remote-User' => 'ada',
            'X-Assertion-Secret' => 'shared',
            'X-Client-Cert' => 'PEM',
            'X-Client-Verify' => 'SUCCESS',
        ]));

        $this->assertTrue($assertion->fromTrustedProxy);
        $this->assertSame('ada', $assertion->assertedSubject);
        $this->assertSame('shared', $assertion->assertionSecret);
        $this->assertSame('PEM', $assertion->clientCertificate);
        $this->assertSame('SUCCESS', $assertion->certificateVerdict);
    }

    /**
     * 🛑 Anybody can send these headers. Only the pinned terminator's are
     * read, and an assertion from anyone else is no assertion at all.
     */
    public function test_a_peer_that_is_not_the_terminator_asserts_nothing(): void
    {
        $assertion = EdgeAssertion::from($this->request(['X-Remote-User' => 'ada'], '203.0.113.9'));

        $this->assertFalse($assertion->fromTrustedProxy);
        $this->assertNull($assertion->assertedSubject);
        $this->assertFalse(EdgeAssertion::none()->fromTrustedProxy, '🛑 no assertion is not a trusted one');
    }

    /**
     * 🛑 §8.9.4: a header the edge never reads stays unread when an operator
     * configures it, even from the terminator. The probe is what tells the
     * operator; this yields nothing rather than a 500.
     */
    public function test_a_configured_name_the_edge_never_reads_yields_nothing(): void
    {
        config()->set('docup.auth.asserted_identity.subject_header', 'X-Forwarded-For');
        $this->assertNull(EdgeAssertion::from($this->request(['X-Forwarded-For' => 'ada']))->assertedSubject, '🛑 a never-read name');

        config()->set('docup.auth.asserted_identity.subject_header', null);
        $this->assertNull(EdgeAssertion::from($this->request(['X-Remote-User' => 'ada']))->assertedSubject, 'an unset name');
    }

    /** A value sent empty, or sent twice, is no value: neither names one reader. */
    public function test_an_empty_or_repeated_value_is_no_value(): void
    {
        $this->assertNull(EdgeAssertion::from($this->request(['X-Remote-User' => '']))->assertedSubject, 'an empty value');

        $twice = $this->request([]);
        $twice->headers->set('X-Remote-User', ['ada', 'grace']);
        $this->assertNull(EdgeAssertion::from($twice)->assertedSubject, 'two values');
    }

    /**
     * A name configured with spaces around it is the name without them: the
     * probe judges it trimmed, so it is read trimmed. It once passed the
     * probe and then read nothing.
     */
    public function test_a_padded_name_is_read_under_the_name_the_probe_judged(): void
    {
        config()->set('docup.auth.asserted_identity.subject_header', ' X-Remote-User ');

        $this->assertTrue(EdgeAssertion::mayRead(' X-Remote-User '));
        $this->assertSame('ada', EdgeAssertion::from($this->request(['X-Remote-User' => 'ada']))->assertedSubject);
    }

    /** 🛑 §8.9.4: an `X-` header, and none that names a host, a path or an address, in any case. */
    public function test_only_an_x_header_outside_the_never_read_list_may_be_read(): void
    {
        $this->assertTrue(EdgeAssertion::mayRead('X-Remote-User'));

        foreach (['', 'x-', 'Authorization', 'X-Forwarded-For', 'X-Forwarded-Host', ' x-real-ip '] as $name) {
            $this->assertFalse(EdgeAssertion::mayRead($name), (string) json_encode($name));
        }
    }

    /**
     * 🛑 §8.12.19: a terminator trusted by the shape of its address is one
     * anybody of that shape can be. Unset is as loose as `*`, and neither
     * case nor padding disguises a loose value.
     */
    public function test_the_terminator_is_pinned_only_by_address(): void
    {
        foreach ([null, '', '*', ' * ', 'private', 'Private'] as $loose) {
            config()->set('docup.edge.trusted_proxies', $loose);
            $this->assertFalse(EdgeAssertion::terminatorIsPinned(), (string) json_encode($loose));
        }

        config()->set('docup.edge.trusted_proxies', '10.0.0.5');
        $this->assertTrue(EdgeAssertion::terminatorIsPinned());
    }

    /** @param  array<string, string>  $headers */
    private function request(array $headers, string $peer = self::TERMINATOR): Request
    {
        $request = Request::create('https://docs.example.test/', 'GET', [], [], [], ['REMOTE_ADDR' => $peer]);

        foreach ($headers as $name => $value) {
            $request->headers->set($name, $value);
        }

        return $request;
    }
}
