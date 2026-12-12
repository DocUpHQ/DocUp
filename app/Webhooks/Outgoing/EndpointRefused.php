<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Webhooks\Outgoing;

use App\Support\Refusal;

/**
 * An outgoing-webhook write that will not be performed.
 *
 * Thrown rather than returned, for the reason `DomainRefused` and
 * `EgressRefused` are: a result object that must be inspected is one somebody
 * eventually does not inspect. One `$exceptions->render()` in
 * `bootstrap/app.php` turns it into §8.19.1's 422 naming the identifier.
 */
final class EndpointRefused extends \RuntimeException implements Refusal
{
    private function __construct(
        public readonly EndpointRejection $rejection,
        public readonly string $detail = '',
    ) {
        parent::__construct($rejection->identifier().($detail === '' ? '' : ': '.$detail));
    }

    /**
     * Refuse for one of {@see EndpointRejection}'s reasons.
     *
     * @param  string  $detail  appended to the identifier after a colon; empty adds nothing
     */
    public static function of(EndpointRejection $rejection, string $detail = ''): self
    {
        return new self($rejection, $detail);
    }

    public function identifier(): string
    {
        return $this->rejection->identifier();
    }
}
