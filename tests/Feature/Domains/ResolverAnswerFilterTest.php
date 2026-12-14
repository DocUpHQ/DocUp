<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Domains;

use App\Domains\AgreeingResolvers;
use App\Domains\Outcome;
use Tests\Support\FakeDnsRecords;
use Tests\TestCase;

/**
 * RM-125 (§8.10.6): which resolver answers count, read directly rather than
 * through the verdicts built on them.
 */
final class ResolverAnswerFilterTest extends TestCase
{
    /**
     * 🛑 Private, link-local, metadata and documentation-range answers are
     * not answers. The raw answers are still observed, so a caller can say
     * why an agreed answer is empty.
     */
    public function test_only_public_or_declared_addresses_count(): void
    {
        config(['domains.ingress_addresses' => ['10.0.0.9']]);
        $raw = ['169.254.169.254', '10.0.0.5', '93.184.215.14', '10.0.0.9', '203.0.113.7', '::1'];

        $answer = $this->pair(['docs.example.test' => $raw])->addresses('docs.example.test');

        $this->assertSame(Outcome::Answered, $answer->outcome);
        $this->assertSame(['10.0.0.9', '93.184.215.14'], $answer->values);
        $this->assertSame($raw, $answer->observed['alpha']);
    }

    /** Agreement is on what counts: two resolvers differing only in refused answers agree. */
    public function test_resolvers_agree_on_the_answers_that_count(): void
    {
        config(['domains.ingress_addresses' => []]);

        $answer = (new AgreeingResolvers([
            (new FakeDnsRecords('alpha'))->withAddresses('docs.example.test', ['93.184.215.14', '10.0.0.5']),
            (new FakeDnsRecords('beta'))->withAddresses('docs.example.test', ['93.184.215.14']),
        ]))->addresses('docs.example.test');

        $this->assertSame(Outcome::Answered, $answer->outcome);
        $this->assertSame(['93.184.215.14'], $answer->values);
    }

    /**
     * The declaration is read once, here, in the form the resolvers answer
     * in: trimmed, canonical, and with anything that is not an address
     * dropped rather than ending the list.
     */
    public function test_the_declared_ingress_is_canonical_and_tolerant(): void
    {
        config(['domains.ingress_addresses' => [42, 'not-an-address', ' 10.0.0.5 ', '2001:0db8:0:0:0:0:0:0001']]);

        $this->assertSame(['10.0.0.5', '2001:db8::1'], AgreeingResolvers::declaredIngress());
    }

    /** @param  array<string, list<string>>  $addresses */
    private function pair(array $addresses): AgreeingResolvers
    {
        $resolvers = [];

        foreach (['alpha', 'beta'] as $label) {
            $resolver = new FakeDnsRecords($label);

            foreach ($addresses as $name => $answer) {
                $resolver->withAddresses($name, $answer);
            }

            $resolvers[] = $resolver;
        }

        return new AgreeingResolvers($resolvers);
    }
}
