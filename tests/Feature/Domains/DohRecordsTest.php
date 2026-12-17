<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Domains;

use App\Domains\DohRecords;
use App\Egress\AddressGuard;
use App\Egress\EgressOptions;
use App\Egress\HardenedEgressClient;
use App\Egress\IpAddressClassifier;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeDnsResolver;
use Tests\Support\FakeTransport;
use Tests\TestCase;

/**
 * §8.10.6, §18.19: what a resolver's answer means. A proof that is missing and
 * a resolver that did not answer are different facts, and only the first may
 * ever count against a domain.
 *
 * The answers have the shape Cloudflare's and Google's services gave on
 * 2026-12-16, to the same questions about real names.
 */
final class DohRecordsTest extends TestCase
{
    private const string ENDPOINT = 'https://resolver.example.test/dns-query';

    /** 🛑 NXDOMAIN is an answer: the name is not there. */
    public function test_a_name_that_does_not_exist_is_answered_with_nothing(): void
    {
        $records = $this->answering(['Status' => 3]);

        $this->assertSame([], $records->txt('docs.example.com'));
        $this->assertSame('', $records->cname('docs.example.com'));
        $this->assertSame([], $records->addresses('docs.example.com'));
    }

    /**
     * 🛑 SERVFAIL, which is also how both services answer for a name whose
     * DNSSEC signatures do not verify, is no answer.
     *
     * @param  array<string, mixed>  $document
     */
    #[DataProvider('unanswered')]
    public function test_a_resolver_that_did_not_answer_says_so(array $document, int $status): void
    {
        $records = $this->answering($document, $status);

        $this->assertNull($records->txt('docs.example.com'));
        $this->assertNull($records->cname('docs.example.com'));
        $this->assertNull($records->addresses('docs.example.com'));
    }

    /** @return iterable<string, array{array<string, mixed>, int}> */
    public static function unanswered(): iterable
    {
        yield 'SERVFAIL' => [['Status' => 2], 200];
        yield 'REFUSED' => [['Status' => 5], 200];
        yield 'no status at all' => [['Answer' => []], 200];
        yield 'an HTTP error' => [['Status' => 0], 503];
    }

    /** A chain arrives whole, so each question reads only the records it asked for. */
    public function test_a_chain_of_aliases_is_read_to_its_end(): void
    {
        $records = $this->answering(['Status' => 0, 'Answer' => [
            ['name' => 'docs.example.com', 'type' => 5, 'data' => 'Alias.Example.NET.'],
            ['name' => 'alias.example.net', 'type' => 5, 'data' => 'ingress.example.org.'],
            ['name' => 'ingress.example.org', 'type' => 1, 'data' => '93.184.216.34'],
            ['name' => 'ingress.example.org', 'type' => 28, 'data' => '2606:2800:0220:0001:0000:0000:0000:0001'],
            ['name' => 'ingress.example.org', 'type' => 16, 'data' => '"docup-verify=abc" "def"'],
        ]]);

        $this->assertSame('alias.example.net', $records->cname('docs.example.com'));
        $this->assertSame(['93.184.216.34', '2606:2800:220:1::1'], $records->addresses('docs.example.com'));
        $this->assertSame(['docup-verify=abcdef'], $records->txt('docs.example.com'));
    }

    /** @param  array<string, mixed>  $document  the answer to every question */
    private function answering(array $document, int $status = 200): DohRecords
    {
        $transport = new FakeTransport;

        foreach ([1, 5, 16, 28] as $type) {
            $transport->json(self::ENDPOINT.'?name=docs.example.com&type='.$type, $document, $status);
        }

        return new DohRecords(
            new HardenedEgressClient(
                new AddressGuard(
                    (new FakeDnsResolver)->stable('resolver.example.test', ['93.184.216.34']),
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
            ),
            self::ENDPOINT,
            'fixture',
        );
    }
}
