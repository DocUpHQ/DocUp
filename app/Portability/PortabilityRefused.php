<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Portability;

use App\Support\Refusal;

/**
 * An import or export that will not be performed.
 *
 * Thrown rather than returned, for the reason `CollectionRefused` is: a result
 * object that must be inspected is one somebody eventually does not inspect.
 *
 * 🛑 This is **not** how a per-item problem is reported. An import of a real
 * project will meet redirects it cannot express and maintainers it has no
 * email for, and throwing on the first of those would abandon a migration
 * nine tenths of the way through. Those go in {@see ImportReport} as findings
 * the operator reads; this exception is for the cases where there is nothing
 * to continue with.
 */
final class PortabilityRefused extends \RuntimeException implements Refusal
{
    private function __construct(
        public readonly PortabilityRejection $rejection,
        public readonly string $detail = '',
    ) {
        parent::__construct($rejection->identifier().($detail === '' ? '' : ': '.$detail));
    }

    /**
     * Refuse for one of {@see PortabilityRejection}'s reasons.
     *
     * @param  string  $detail  appended to the identifier after a colon; empty adds nothing
     */
    public static function of(PortabilityRejection $rejection, string $detail = ''): self
    {
        return new self($rejection, $detail);
    }

    public function identifier(): string
    {
        return $this->rejection->identifier();
    }
}
