<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Source;

use App\Support\Refusal;

/** An account at a provider that repositories still read with (§8.3.3). */
final class AccountInUse extends \RuntimeException implements Refusal
{
    /** @param  int  $repositories  how many use it */
    public function __construct(public readonly int $repositories)
    {
        parent::__construct("{$repositories} repositories still use this account");
    }

    public function identifier(): string
    {
        return 'source.account_in_use';
    }

    /** The sentence a person is shown, in their language (§9.5.2). */
    public function userMessage(): string
    {
        $message = __('dashboard.repositories.connection_in_use', ['count' => (string) $this->repositories]);

        return is_string($message) ? $message : $this->getMessage();
    }
}
