<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\OAuth;

use App\OAuth\MetadataDocuments;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * 🛑 §8.24.11, RM-842: a redirect a client registers is rebuilt from RFC
 * 3986's characters before it is stored, and every redirect the
 * authorization server sends is built from the stored value. What a client
 * really registers is unchanged; one character no URI may hold refuses the
 * whole registration.
 */
final class MetadataDocumentsRedirectsTest extends TestCase
{
    public function test_the_redirects_a_client_registers_are_kept_as_given(): void
    {
        $given = [
            'https://app.example.test/oauth/callback?x=1',
            'http://127.0.0.1:43123/cb',
            'http://[::1]:8080/cb',
            'http://localhost/cb',
        ];

        $this->assertSame($given, MetadataDocuments::redirects($given));
    }

    /** @return array<string, array{string}> */
    public static function refused(): array
    {
        return [
            'a quote' => ['https://app.example.test/cb"onload'],
            'an angle bracket' => ['https://app.example.test/<script>'],
            'a brace' => ['https://app.example.test/{cb}'],
            'a pipe' => ['https://app.example.test/c|b'],
            'a caret' => ['https://app.example.test/c^b'],
            'a backtick' => ['https://app.example.test/c`b'],
            'a fragment' => ['https://app.example.test/cb#x'],
            'a space' => ['https://app.example.test/c b'],
            'plain http off the loopback' => ['http://app.example.test/cb'],
        ];
    }

    #[DataProvider('refused')]
    public function test_a_character_no_uri_may_hold_refuses_the_registration(string $redirect): void
    {
        $this->assertNull(MetadataDocuments::redirects(['https://app.example.test/ok', $redirect]));
    }
}
