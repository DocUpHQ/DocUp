<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Notifications;

/**
 * A §8.18.4 preference the application will not store.
 *
 * The message is a stable reason code (§8.2.2's grammar), not prose: the API
 * returns it verbatim as `error`, and a client that branches on it must not
 * have to parse an English sentence that a later phase rewords.
 */
final class SubscriptionRefused extends \RuntimeException
{
    public function __construct(public readonly string $reasonCode)
    {
        parent::__construct($reasonCode);
    }
}
