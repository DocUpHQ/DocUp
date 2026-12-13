<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Redirects;

use App\Support\Refusal;

/**
 * A redirect rule that will not be saved.
 *
 * Thrown rather than returned, for the reason `DomainRefused`,
 * `CertificateRefused` and `EgressRefused` are: a result object that must be
 * inspected is one somebody eventually does not inspect — and what goes
 * unchecked here is §8.11.2's open redirect.
 */
final class RedirectRefused extends \RuntimeException implements Refusal
{
    /**
     * @param  RedirectRejection  $rejection  the rule the redirect broke
     * @param  string  $detail  what the caller needs to fix it
     */
    public function __construct(
        public readonly RedirectRejection $rejection,
        public readonly string $detail = '',
    ) {
        parent::__construct($rejection->identifier().($detail === '' ? '' : ': '.$detail));
    }

    /**
     * Refuse for one of {@see RedirectRejection}'s reasons.
     *
     * @param  string  $detail  appended to the identifier after a colon; empty adds nothing
     */
    public static function of(RedirectRejection $rejection, string $detail = ''): self
    {
        return new self($rejection, $detail);
    }

    public function identifier(): string
    {
        return $this->rejection->identifier();
    }
}
