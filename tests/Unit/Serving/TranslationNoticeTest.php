<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Serving;

use App\Serving\TranslationNotice;
use PHPUnit\Framework\TestCase;

/**
 * 🛑 The translation notice's 404 page links only where a reader may safely
 * be sent: an https URL to a bare host, or a same-origin path.
 */
final class TranslationNoticeTest extends TestCase
{
    /**
     * A refused link is dropped and the list carries on: the links after it
     * are still offered. Stopping at the first refusal would leave a reader
     * with fewer ways out than the version actually has.
     */
    public function test_a_refused_link_is_dropped_and_the_rest_are_kept(): void
    {
        $body = (new TranslationNotice(
            code: TranslationNotice::PAGE_UNTRANSLATED,
            requestedLanguage: 'fr',
            available: [
                ['language' => 'xx', 'href' => 'javascript:alert(1)'],
                ['language' => 'de', 'href' => 'https://docs.example.test/de/latest/'],
                ['language' => 'es', 'href' => '/es/latest/'],
            ],
        ))->body();

        $this->assertStringNotContainsString('javascript:', $body, '🛑 no other scheme reaches an href');
        $this->assertStringNotContainsString('hreflang="xx"', $body);
        $this->assertStringContainsString('<a href="https://docs.example.test/de/latest/" hreflang="de">de</a>', $body);
        $this->assertStringContainsString('<a href="/es/latest/" hreflang="es">es</a>', $body);
        $this->assertStringContainsString('It is available in:', $body);
    }

    /** With every link refused, the page says there is nowhere else to go. */
    public function test_with_every_link_refused_no_alternative_is_offered(): void
    {
        $body = (new TranslationNotice(
            code: TranslationNotice::PAGE_UNTRANSLATED,
            requestedLanguage: 'fr',
            available: [['language' => 'xx', 'href' => 'data:text/html,hi']],
        ))->body();

        $this->assertStringContainsString('It is not available in another language either.', $body);
        $this->assertStringNotContainsString('<a ', $body);
    }
}
