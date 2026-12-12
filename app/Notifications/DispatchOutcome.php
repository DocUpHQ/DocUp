<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Notifications;

/**
 * What one dispatch did (§8.18).
 *
 * 🛑 Returned rather than logged, and `suppressed` is counted rather than
 * swallowed. §8.18.5's whole complaint is silent failure, and "nobody was
 * notified" is a different fact from "nothing happened" — a caller that cannot
 * tell them apart cannot warn an operator that every recipient of their
 * build-failure mail has bounced.
 */
final readonly class DispatchOutcome
{
    /**
     * @param  NotificationEvent  $event  what was dispatched
     * @param  int  $sent  mails sent now
     * @param  int  $deferred  mails held back by their recipients' cadence
     * @param  int  $suppressed  recipients not mailed, because their address is suppressed
     * @param  int  $queued  outgoing webhook deliveries queued
     */
    public function __construct(
        public NotificationEvent $event,
        public int $sent,
        public int $deferred,
        public int $suppressed,
        public int $queued,
    ) {}

    /** Whether the event reached nobody at all, by any channel. */
    public function reachedNobody(): bool
    {
        return $this->sent === 0 && $this->deferred === 0 && $this->queued === 0;
    }

    /** @return array<string, int|string> */
    public function toArray(): array
    {
        return [
            'event' => $this->event->value,
            'sent' => $this->sent,
            'deferred' => $this->deferred,
            'suppressed' => $this->suppressed,
            'queued' => $this->queued,
        ];
    }
}
