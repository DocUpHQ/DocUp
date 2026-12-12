<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Auth\Providers;

use App\Access\PolicyRefused;
use App\Support\Refusal;

/**
 * A binding write refused at validation.
 *
 * 🛑 One exception with a fixed reason vocabulary, like §8.12.7's
 * {@see PolicyRefused}. The reason codes are §8.1.11 public
 * contract — they reach an operator's form and the API's error bodies — so they
 * are an enum rather than a message, and renaming one is a contract change.
 */
final class BindingRefused extends \RuntimeException implements Refusal
{
    private function __construct(
        public readonly BindingRejection $rejection,
        string $detail,
    ) {
        parent::__construct($detail);
    }

    /**
     * A binding change refused, naming the rule it broke.
     *
     * @param  string  $detail  for the operator; the rejection's value when empty
     */
    public static function of(BindingRejection $rejection, string $detail = ''): self
    {
        return new self($rejection, $detail === '' ? $rejection->value : $detail);
    }

    /**
     * The §8.1.11 reason code, which the API answers with (Phase 42: the
     * bindings and share-credential families made it reachable from a
     * request for the first time).
     */
    public function identifier(): string
    {
        return $this->rejection->value;
    }

    /** The operator-facing detail, for the API's `message`. */
    public function userMessage(): string
    {
        return $this->getMessage();
    }
}
