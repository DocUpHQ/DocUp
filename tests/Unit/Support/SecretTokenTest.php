<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\SecretToken;
use PHPUnit\Framework\TestCase;

/**
 * 🛑 RM-712 (§9.1.4, ASVS V11.5.1): a minted secret carries 256 bits.
 *
 * The entropy test the ASVS rows cite read only literal random_bytes() sizes,
 * so the generator every credential comes from was never measured. This is
 * the direct measurement: 32 bytes are 43 base64url characters.
 */
final class SecretTokenTest extends TestCase
{
    public function test_a_secret_carries_43_base64url_characters_after_its_prefix(): void
    {
        $token = SecretToken::generate('docup_test');

        $this->assertSame(1, preg_match('/^docup_test_([A-Za-z0-9_-]+)$/', $token, $random), $token);
        $this->assertSame(43, strlen($random[1] ?? ''), '🛑 a secret carries less than 256 bits');
    }
}
