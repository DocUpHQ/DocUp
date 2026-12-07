<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Organisations;

use App\Support\Refusal;

/** A team write that will not be performed (§8.2.3). */
final class TeamRefused extends \RuntimeException implements Refusal
{
    private function __construct(
        public readonly TeamRejection $rejection,
        public readonly string $detail = '',
    ) {
        parent::__construct($rejection->value.($detail === '' ? '' : ': '.$detail));
    }

    public static function of(TeamRejection $rejection, string $detail = ''): self
    {
        return new self($rejection, $detail);
    }

    public function identifier(): string
    {
        return $this->rejection->value;
    }
}
