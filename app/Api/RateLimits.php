<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Api;

/**
 * §8.19.2's rate limits, as **one declaration**.
 *
 * 🛑 §8.19.2 asks for "documented rate limits per token and per IP, and
 * `Retry-After` on 429". The limits existed as four integer literals inside
 * `AppServiceProvider::defineRateLimiters()` and were documented nowhere a
 * caller could read them, which makes "documented" false in the only sense
 * that matters: a CI script learns the number by being refused.
 *
 * 🛑 And the rule this phase keeps rediscovering is that **a published limit
 * and an enforced limit must be the same declaration**. Publishing 120 from a
 * controller while the limiter enforces 100 is worse than publishing nothing,
 * because a client that trusts the document paces itself to a budget it does
 * not have and reports the 429s as a server fault. So the limiter reads these
 * constants and {@see DiscoveryController} publishes the same ones, and no
 * third copy exists.
 *
 * The numbers are deliberately generous, for the reason that provider's
 * docblock gives: a publish uploads a whole documentation tree, so a build
 * pipeline makes very few requests, and abuse is bounded by §8.8.2's caps and
 * §8.8.10's quota rather than by this.
 */
final class RateLimits
{
    /**
     * Per credential, keyed on the token's **id** and never on the bearer
     * value — a limiter key reaches the cache, and a cache key holding a live
     * secret is a secret written somewhere nobody audits.
     */
    public const int PER_TOKEN_PER_MINUTE = 120;

    /**
     * Per address, for a caller presenting no credential.
     *
     * 🛑 Lower than the per-token limit on purpose, and the gap is what makes
     * the ordering of the middleware stack **observable**. If `throttle:api`
     * ever sorts ahead of authentication — which has happened once already,
     * recorded in `bootstrap/app.php` — the limiter stops seeing a token and
     * every credentialed caller silently drops to this number.
     * `RateLimitTest` makes more than this many credentialed requests and
     * fails if any is refused, which is the only way that regression is
     * visible from outside.
     */
    public const int ANONYMOUS_PER_MINUTE = 30;

    /** The backstop, applied to every request from an address whatever it presents. */
    public const int PER_ADDRESS_PER_MINUTE = 600;

    /**
     * 🛑 The stable identifier a 429 carries (§8.19.1).
     *
     * Laravel's own 429 body is `{"message": "Too Many Attempts."}` and a
     * message is prose: it may be reworded, localised or changed by a
     * framework upgrade. §8.19.1's contract is an `error` a caller may branch
     * on, and a caller that cannot distinguish "slow down" from "your request
     * was wrong" retries the wrong one.
     */
    public const string REFUSAL = 'rate_limited';

    /**
     * The published shape, read by {@see DiscoveryController}.
     *
     * `retry_after_header` is named rather than assumed because the whole
     * point of publishing a limit is that a client does not have to discover
     * the protocol by being refused.
     *
     * @return array<string, int|string>
     */
    public static function published(): array
    {
        return [
            'per_token_per_minute' => self::PER_TOKEN_PER_MINUTE,
            'anonymous_per_minute' => self::ANONYMOUS_PER_MINUTE,
            'per_address_per_minute' => self::PER_ADDRESS_PER_MINUTE,
            'error' => self::REFUSAL,
            'retry_after_header' => 'Retry-After',
        ];
    }
}
