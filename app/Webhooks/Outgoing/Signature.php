<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Webhooks\Outgoing;

use App\Credentials\SecretString;
use App\Webhooks\SignatureScheme;

/**
 * §8.19.4's `X-DocUp-Signature`, and the only place it is computed.
 *
 * > "Outgoing webhooks MUST be signed (`X-DocUp-Signature`, HMAC-SHA256 over
 * > the raw body, with a rotating secret)."
 *
 * 🛑 **HMAC over the raw body and nothing else.** Not over `timestamp.body`,
 * which is what Stripe and Standard Webhooks sign (GitHub signs the raw body
 * alone, as {@see SignatureScheme} says) — and the difference is
 * deliberate. Those schemes sign a value that also travels in a header, so a receiver has
 * to reconstruct the signing string correctly to verify at all; get the
 * concatenation wrong and verification fails for a reason that looks like a
 * wrong secret. §8.19.4 says "over the raw body", so a receiver's whole
 * implementation is `hash_hmac('sha256', $rawBody, $secret)` and there is no
 * signing string to get wrong.
 *
 * 🛑 **Replay protection is therefore INSIDE the body, not in a header.**
 * {@see NotificationPayload} puts the delivery id and `occurred_at` in the
 * signed JSON, where tampering with either invalidates the signature. Not
 * `sent_at`: a receiver must not reject on age (RM-793, B16-17). The Slack
 * and Teams shapes carry neither, so for them the body holds no replay key. Headers
 * carrying the same two values are a convenience for a receiver routing
 * before it parses — they are outside the MAC and a receiver MUST NOT trust
 * them, which {@see self::DELIVERY_HEADER}'s own note says and the operator
 * documentation repeats. A timestamp in an unsigned header is the shape that
 * makes a replay window enforceable by an attacker.
 *
 * 🛑 **Two signatures during a rotation overlap.** §8.19.4 asks for a
 * *rotating* secret, and a rotation that broke every receiver until a human
 * pasted the new value in at the far end would be a rotation no operator
 * performs. So for the overlap window the header carries both values,
 * comma-separated, in the `v1=<hex>` form a receiver can iterate without
 * knowing how many there are. A receiver accepting ANY listed value is the
 * documented contract; one that pins to the first is working by accident.
 */
final readonly class Signature
{
    /** §8.19.4 names this header; it is contract, not convention. */
    public const HEADER = 'X-DocUp-Signature';

    /**
     * The delivery identifier, for a receiver's own idempotency.
     *
     * 🛑 Outside the MAC, and the same value is inside the signed body. A
     * receiver deduplicating on the header alone is deduplicating on a value
     * an attacker chose; the body's copy is the one the signature covers.
     */
    public const DELIVERY_HEADER = 'X-DocUp-Delivery';

    /** The event name, for routing before parsing. Also inside the body. */
    public const EVENT_HEADER = 'X-DocUp-Event';

    /**
     * The algorithm tag.
     *
     * Versioned so a future SHA-3 or a keyed BLAKE2 can be added beside
     * `v1` rather than replacing it — the same overlap mechanism the rotating
     * secret uses, applied to the algorithm. A receiver that iterates the
     * list and verifies what it recognises needs no change on the day that
     * happens.
     */
    private const VERSION = 'v1';

    /**
     * One signature value, as it appears in the header.
     *
     * Hex rather than base64 because §8.19.3's own GitHub-compatible scheme
     * is hex and an operator writing both a receiver and a sender should not
     * have to notice that DocUp chose differently for its own direction.
     */
    public static function compute(string $body, SecretString $secret): string
    {
        return self::VERSION.'='.hash_hmac('sha256', $body, $secret->reveal());
    }

    /**
     * The full header value: the current secret, then any overlapping one.
     *
     * Current first because a receiver that has already been updated matches
     * on its first comparison, and the overlap exists for the one that has
     * not.
     */
    public static function header(string $body, SecretString $current, ?SecretString $previous = null): string
    {
        $values = [self::compute($body, $current)];

        if ($previous instanceof SecretString) {
            $values[] = self::compute($body, $previous);
        }

        return implode(',', $values);
    }
}
