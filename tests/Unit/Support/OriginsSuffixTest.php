<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\Origins;
use Tests\TestCase;

/**
 * 🛑 §8.1.4 (RM-669): two domains registered under a country's public suffix
 * DocUp's short list lacks were refused at every boot as one, and the
 * refusal pointed only at the unsafe mode.
 */
final class OriginsSuffixTest extends TestCase
{
    protected function tearDown(): void
    {
        config()->set('tls.public_suffixes', []);

        parent::tearDown();
    }

    public function test_an_unknown_country_suffix_is_named_in_the_refusal(): void
    {
        try {
            Origins::assert('docup.acme.com.pl', 'docs.acmedocs.com.pl', null, false);
            $this->fail('the shared value was not refused, so this proves nothing');
        } catch (\RuntimeException $refused) {
            $this->assertStringContainsString('DOCUP_PUBLIC_SUFFIXES=com.pl', $refused->getMessage(), '🛑 the refusal still points only at the unsafe mode');
        }
    }

    public function test_a_declared_suffix_separates_two_registered_domains_and_no_more(): void
    {
        config()->set('tls.public_suffixes', ['com.pl']);

        Origins::assert('docup.acme.com.pl', 'docs.acmedocs.com.pl', null, false);

        try {
            Origins::assert('a.acme.com.pl', 'b.acme.com.pl', null, false);
            $this->fail('🛑 one registered domain under a declared suffix counted as two');
        } catch (\RuntimeException $refused) {
            $this->assertStringContainsString('"acme.com.pl"', $refused->getMessage());
            $this->assertStringNotContainsString('DOCUP_PUBLIC_SUFFIXES', $refused->getMessage(), 'acme.com.pl is not a suffix to declare');
        }
    }

    /** 🛑 An entry of any other shape is the budget's alone: honoured here, it would split one domain in two. */
    public function test_a_suffix_that_is_not_a_countrys_does_not_separate_origins(): void
    {
        config()->set('tls.public_suffixes', ['acme.com']);

        $this->assertSame('acme.com', Origins::registrable('app.acme.com'));

        try {
            Origins::assert('app.acme.com', 'docs.acme.com', null, false);
            $this->fail('🛑 declaring acme.com let app.acme.com and docs.acme.com count as two domains');
        } catch (\RuntimeException $refused) {
            $this->assertStringContainsString('"acme.com"', $refused->getMessage());
        }
    }
}
