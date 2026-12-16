<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Source\Hosting;

use App\Support\Refusal;

/**
 * A provider's API refused, or answered something DocUp will not use.
 *
 * 🛑 The message carries the reason and the host. It never carries the
 * provider's own words, which are untrusted text (§8.3.7) and may repeat the
 * request back, credential included.
 */
final class HostingRefused extends \RuntimeException implements Refusal
{
    /**
     * @param  string|null  $host  the provider's host, when one was asked
     * @param  int|null  $status  the HTTP status it answered
     */
    public function __construct(
        public readonly HostingRejection $rejection,
        public readonly ?string $host = null,
        public readonly ?int $status = null,
    ) {
        parent::__construct($rejection->value.($host === null ? '' : ' ('.$host.')'));
    }

    public function identifier(): string
    {
        return $this->rejection->value;
    }

    /** The sentence a person is shown, in their language (§9.5.2). */
    public function userMessage(): string
    {
        $message = __('dashboard.repositories.reasons.'.substr($this->rejection->value, strlen('hosting.')));

        return is_string($message) ? $message : $this->rejection->value;
    }
}
