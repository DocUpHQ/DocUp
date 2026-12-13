<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Builds;

use App\Support\Refusal;

/** A component-variable write that will not be performed (§8.7.25). */
final class VariableRefused extends \RuntimeException implements Refusal
{
    private function __construct(
        public readonly VariableRejection $rejection,
        public readonly string $detail = '',
    ) {
        parent::__construct($rejection->value.($detail === '' ? '' : ': '.$detail));
    }

    /**
     * A variable refused, naming the rule it broke.
     *
     * @param  string  $detail  what the caller needs to act on it
     */
    public static function of(VariableRejection $rejection, string $detail = ''): self
    {
        return new self($rejection, $detail);
    }

    public function identifier(): string
    {
        return $this->rejection->value;
    }
}
