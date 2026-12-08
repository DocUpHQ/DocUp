<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Metrics;

use App\Audit\Audit;

/**
 * 🛑 §15.1's scrape credential, and the rule about what counts as one.
 *
 * A class rather than a constant and a comparison inside the middleware,
 * because two callers need the same answer: the middleware decides whether a
 * request may read the exposition, and `doctor` reports whether the endpoint is
 * exposed at all. The second is a console command, and a console command
 * reaching into `App\Http\Middleware` for a constant is a layering inversion
 * that `PresetsTest`'s `laravel` preset catches — correctly, and it caught this
 * one. The precedent is {@see Audit::isConfigured()}: the rule about
 * the audit key lives with the audit concern, and `doctor` asks it.
 *
 * ## 🛑 Why this is configuration rather than a hashed database row
 *
 * §9.1.4 requires enumerable security tokens — share links, API tokens, webhook
 * secrets — to be CSPRNG bytes stored as hashes. This one is in the same class
 * as `APP_KEY` and `DOCUP_AUDIT_KEY` instead: it belongs to the operator rather
 * than to a tenant, §15.2's backup set already accounts for `.env`, and the
 * alternative costs a database query on an endpoint scraped every fifteen
 * seconds forever — including during the database incident an operator most
 * needs graphs for.
 *
 * ## 🛑 Why there is no default and nothing generated at boot
 *
 * A shipped default would be in every installation and therefore secure in none
 * of them. A value generated at boot would differ between §15.5's replicas and
 * change on every container restart, which is a scrape configuration that
 * breaks itself. So an unconfigured installation has no endpoint, and `doctor`
 * is where an operator finds that out.
 */
final readonly class MetricsToken
{
    /**
     * 🛑 32 bytes of CSPRNG, base64-encoded, is 44 characters. A shorter
     * value is REFUSED rather than accepted weakly: the endpoint's whole
     * protection is this one string, so a value short enough to have been typed
     * by hand is short enough to be guessed — and honouring it would leave an
     * operator believing the endpoint was protected.
     */
    public const int MINIMUM_LENGTH = 32;

    /** The configured token, or null when there is none worth honouring. */
    public function configured(): ?string
    {
        $token = config('docup.metrics.token');

        if (! is_string($token)) {
            return null;
        }

        $token = trim($token);

        return strlen($token) >= self::MINIMUM_LENGTH ? $token : null;
    }

    /** Whether a token is set at all, however short — for `doctor` to tell the two apart. */
    public function isSet(): bool
    {
        $token = config('docup.metrics.token');

        return is_string($token) && trim($token) !== '';
    }

    /** How long the configured value is, for `doctor`. Never the value itself. */
    public function length(): int
    {
        $token = config('docup.metrics.token');

        return is_string($token) ? strlen(trim($token)) : 0;
    }

    /**
     * Whether a presented bearer token is the configured one.
     *
     * 🛑 `hash_equals`, because the comparison is against a secret. A `===`
     * leaks the token's prefix through timing. The window is small over a
     * network and everything below this line is unauthenticated, which is
     * exactly the combination that makes it worth not having to think about.
     *
     * False when nothing is configured, so an unconfigured installation cannot
     * be scraped by presenting the empty string.
     */
    public function matches(string $presented): bool
    {
        $configured = $this->configured();

        return $configured !== null && hash_equals($configured, $presented);
    }
}
