<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Notifications;

use App\Support\Refusal;

/**
 * A §8.18.4 preference the application will not store.
 *
 * The message is a stable reason code (§8.2.2's grammar), not prose: the API
 * returns it verbatim as `error`, and a client that branches on it must not
 * have to parse an English sentence that a later phase rewords.
 */
final class SubscriptionRefused extends \RuntimeException implements Refusal
{
    /**
     * @param  string  $reasonCode  the stable `area.reason` code, which is also the message
     */
    public function __construct(public readonly string $reasonCode)
    {
        parent::__construct($reasonCode);
    }

    /**
     * The reason code the API already answers with (§8.19.1), unchanged.
     */
    public function identifier(): string
    {
        return $this->reasonCode;
    }
}
