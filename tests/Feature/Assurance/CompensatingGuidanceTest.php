<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Assurance;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * 🛑 §9.3.1 (RM-714): a compensating control that rests on guidance rests on
 * a sentence somebody can read.
 *
 * Four ASVS rows said the operator guide said something it did not: that a
 * database on another host must be reached over TLS and how, that built
 * documentation can be scanned at the storage layer, that two-step sign-in is
 * the whole control for local accounts, and that the self-assessment names
 * request smuggling as untested. Each row's page is checked for its sentence,
 * whitespace folded, so a rewrite that drops it fails here.
 */
final class CompensatingGuidanceTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function guidance(): iterable
    {
        yield 'V12.3.3: TLS for a database on another host' => ['docs/operator/docs/operations.md', 'set `MYSQL_ATTR_SSL_CA` to the path of the CA certificate inside the container'];
        yield 'V12.3.3: what has no TLS setting' => ['docs/operator/docs/operations.md', 'Valkey and the search engine have no TLS setting in DocUp'];
        yield 'V12.3.3: compose passes the setting' => ['compose.yaml', 'MYSQL_ATTR_SSL_CA: ${MYSQL_ATTR_SSL_CA:-}'];
        yield 'V12.3.3: the nginx profile passes it too' => ['compose.nginx.yaml', 'MYSQL_ATTR_SSL_CA: ${MYSQL_ATTR_SSL_CA:-}'];
        yield 'V5.4.3: scanning at the storage layer' => ['docs/operator/docs/storage.md', '## Scan built documentation for malware'];
        yield 'V8.4.2: the whole control for local accounts' => ['docs/operator/docs/authentication.md', "turning on two-step sign-in for everyone is the whole of DocUp's protection against a stolen password"];
        yield 'V4.2.1: framing named as untested' => ['resources/assurance/security-self-assessment.md', 'HTTP message framing and request smuggling, untested'];
    }

    #[DataProvider('guidance')]
    public function test_the_page_a_compensating_control_relies_on_says_it(string $path, string $sentence): void
    {
        $text = (string) preg_replace('/\s+/', ' ', (string) file_get_contents(base_path($path)));

        $this->assertStringContainsString($sentence, $text, '🛑 '.$path.' no longer says what its ASVS row relies on');
    }
}
