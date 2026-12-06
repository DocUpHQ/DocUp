<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Previews\Announce;

use App\Egress\EgressResponse;

/**
 * Whether a provider is rate-limiting us (§8.20.5).
 *
 * 🛑 **This class is the whole of §8.20.5's hardest clause** — "degrading
 * gracefully, never failing a build, when a provider's API rate limit is
 * hit" — and the reason it is a class rather than a `=== 429` is that **429
 * is not how the limit usually arrives**.
 *
 * - GitHub's secondary and primary limits are a **403** with
 *   `x-ratelimit-remaining: 0`. Read as an authorisation failure, which is
 *   what 403 means everywhere else, the operator is told their credential
 *   was rejected and rotates a working token.
 * - GitHub also sends `retry-after` on an abuse-detection 403 with the
 *   quota untouched, so the remaining-count check alone is not enough.
 * - GitLab and Bitbucket Cloud use 429 with `retry-after`.
 * - A reverse proxy in front of a self-hosted GitLab, Gitea or Bitbucket
 *   Data Center may answer 429 with no header at all.
 *
 * So the test is "429, or a 403 that carries evidence of a limit", and the
 * evidence is either an exhausted quota or a retry hint.
 */
final readonly class RateLimit
{
    /** Whether this response is a rate limit rather than a refusal. */
    public static function describes(EgressResponse $response): bool
    {
        if ($response->status === 429) {
            return true;
        }

        if ($response->status !== 403) {
            return false;
        }

        /*
         * 🛑 `=== '0'`, not falsy. A missing header reads as null and an
         * untouched quota reads as a positive number; treating "absent" as
         * "exhausted" would turn every genuine 403 — a revoked token, a
         * credential without `repo:status` scope — into a silent degradation
         * that never reaches an operator, which is the opposite failure and
         * the worse one.
         */
        return $response->header('x-ratelimit-remaining') === '0'
            || $response->header('ratelimit-remaining') === '0'
            || $response->header('retry-after') !== null;
    }

    /**
     * When the provider says to come back, for the audit trail.
     *
     * Reported and **not acted on**: nothing here sleeps, retries or
     * schedules. §8.20.5 asks for graceful degradation, and a retry inside a
     * webhook request is the opposite — it holds a provider's delivery open
     * until it times out, which is how a rate limit becomes a failed
     * delivery and then a failed build.
     */
    public static function retryAfter(EgressResponse $response): ?string
    {
        return $response->header('retry-after')
            ?? $response->header('x-ratelimit-reset')
            ?? $response->header('ratelimit-reset');
    }
}
