<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Readers;

use App\Support\Refusal;

/**
 * §8.12.10's handoff refusing to proceed.
 *
 * 🛑 One exception with a fixed reason vocabulary, because every one of these
 * is a 404 to the reader and a distinct audit event to the operator. §8.12.23
 * forbids the response varying with what the client sent, so the *reason* must
 * not reach the response — and keeping it on the exception rather than in the
 * message is what makes that easy to hold.
 */
final class HandoffRefused extends \RuntimeException implements Refusal
{
    private function __construct(
        public readonly HandoffRejection $rejection,
        string $detail,
    ) {
        parent::__construct($detail);
    }

    /**
     * Refuse a reader handoff.
     *
     * @param  string  $detail  the message, for the log; empty uses the rejection's value
     */
    public static function of(HandoffRejection $rejection, string $detail = ''): self
    {
        return new self($rejection, $detail === '' ? $rejection->value : $detail);
    }

    /**
     * §8.19.1's stable identifier, `handoff.<reason>`.
     *
     * Prefixed here rather than in the enum, because the audit chain already
     * records the bare value as `reader.handoff.refused`'s reason.
     */
    public function identifier(): string
    {
        return 'handoff.'.$this->rejection->value;
    }
}
