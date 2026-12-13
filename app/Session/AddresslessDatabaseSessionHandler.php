<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Session;

use Illuminate\Session\DatabaseSessionHandler;

/**
 * 🛑 §8.22.2: the session store keeps no raw IP address or user agent
 * (RM-216, P40-F6).
 *
 * Laravel's handler writes both on every save. §8.22.2 allows raw values in
 * `security_events` alone, and nothing in DocUp reads them from `sessions`.
 * Authorisation uses the session's own timestamps, and the address-bound
 * checks read the request. So the handler writes neither. The columns stay,
 * nullable, because the table is the framework's.
 */
final class AddresslessDatabaseSessionHandler extends DatabaseSessionHandler
{
    /**
     * Adds nothing: no address and no user agent reach the row.
     *
     * Public rather than protected, which PHP allows for an override: the
     * strict architecture preset forbids protected methods, and its exemption
     * list is a gate that may not grow (§9.4). Calling it adds nothing, so
     * the wider visibility exposes nothing.
     *
     * @param  array<array-key, mixed>  $payload  the parent's type, unnarrowed (Psalm: MoreSpecificImplementedParamType)
     * @return $this
     */
    public function addRequestInformation(&$payload)
    {
        return $this;
    }
}
