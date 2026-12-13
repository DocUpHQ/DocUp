<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Automation;

use App\Support\Refusal;

/** An automation-rule or schedule write that will not be performed. */
final class AutomationRefused extends \RuntimeException implements Refusal
{
    private function __construct(
        public readonly AutomationRejection $rejection,
        public readonly string $detail = '',
    ) {
        parent::__construct($rejection->value.($detail === '' ? '' : ': '.$detail));
    }

    /**
     * Refuse for one of {@see AutomationRejection}'s reasons.
     *
     * @param  string  $detail  appended to the identifier after a colon; empty adds nothing
     */
    public static function of(AutomationRejection $rejection, string $detail = ''): self
    {
        return new self($rejection, $detail);
    }

    public function identifier(): string
    {
        return $this->rejection->value;
    }
}
