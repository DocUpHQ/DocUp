<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Source;

use App\Credentials\SecretString;

/**
 * What git sends a provider to read a private repository over HTTPS.
 *
 * 🛑 It leaves here in two forms and no third: the credential helper's answer,
 * for the fetch container's FIFO, and an `Authorization` header, for the
 * branch lookup. §8.5.7 forbids the one everybody reaches for, which is
 * putting it in the URL.
 */
final readonly class GitLogin
{
    /**
     * @param  string  $username  the operator's, or the provider's own for a token
     * @param  SecretString  $password  the token
     */
    public function __construct(
        public string $username,
        private SecretString $password,
    ) {}

    /** git's credential-helper format. */
    public function helperAnswer(): string
    {
        return "username={$this->username}\npassword={$this->password->reveal()}\n";
    }

    /** The header git itself would send over HTTPS. */
    public function authorization(): string
    {
        return 'Basic '.base64_encode($this->username.':'.$this->password->reveal());
    }
}
