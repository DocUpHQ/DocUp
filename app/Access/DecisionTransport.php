<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Access;

use App\Analytics\DailySalt;
use App\Logging\RequestId;
use App\Metrics\SwallowedErrors;
use App\Metrics\SwallowSite;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

/**
 * 🛑 What §8.22.1 lets the decision log keep about the request a decision
 * answered: a keyed address, a user-agent family and the request's identifier.
 *
 * > §8.22.1: "a delivery-plane **access-decision log**: … `ip_hash =
 * > HMAC(daily_salt, ip)` and user-agent family only."
 * > §8.22.3: "Every response MUST carry a decision identifier header so a
 * > support question maps to a log row."
 *
 * ## 🛑 On the log's side of the decision, never the decision's
 *
 * These are read from the request, and §8.12.23 forbids an authorisation that
 * varies with one — an architecture test keeps `EffectiveAccess` and its
 * inputs from so much as mentioning a request or a header. That is why this is
 * a separate object which {@see DecisionLog} builds after the decision has been
 * made: nothing here can reach the function that decided, and nothing in the
 * decision could have depended on it.
 *
 * ## Why the address is keyed with the analytics salt
 *
 * §8.22.1 names a `daily_salt`, and §8.17.3's {@see DailySalt} is one: CSPRNG
 * bytes per UTC day, destroyed by `docup:analytics-retention` every night
 * whether analytics is enabled or not, and watched by a `doctor` check that
 * fails when the destruction stops. Within a day a source's refusals hash
 * alike, so an investigator can see that one address made two hundred of
 * them; once the salt is destroyed no address can be matched to a row again.
 * A second salt would be a second lifetime to get right and a second
 * destruction to watch.
 *
 * The two uses cannot be confused for one another. The visitor hash is keyed
 * over a project id, a separator and a truncated address — 21 or 33 bytes —
 * and this one over a whole address in packed form, 4 or 16 bytes, so no
 * input of one is ever an input of the other.
 */
final readonly class DecisionTransport
{
    /**
     * @param  string|null  $ipHash  32 raw bytes, or null when the request had
     *                               no address or the day has no salt
     * @param  UserAgentFamily|null  $userAgentFamily  null when nothing was
     *                                                 recorded
     * @param  string|null  $requestId  §15.1's identifier, 32 hex characters:
     *                                  the `X-Request-Id` the response carries
     */
    public function __construct(
        public ?string $ipHash = null,
        public ?UserAgentFamily $userAgentFamily = null,
        public ?string $requestId = null,
    ) {}

    /**
     * The request being handled, as the container holds it.
     *
     * In a console command that is the framework's synthetic request, which
     * reports the loopback address and the `Symfony` user agent — so a refusal
     * reached by a command is recorded as a script on the loopback, which is
     * where it came from.
     *
     * @param  int  $now  unix seconds: the decision's own clock picks the salt
     *                    of the day the row is filed under
     */
    public static function current(int $now): self
    {
        return self::of(request(), app(RequestId::class)->value(), self::salt($now));
    }

    /**
     * The facts of one request, given its identifier and the day's salt.
     *
     * @param  string|null  $salt  the day's salt, or null for none
     */
    public static function of(Request $request, ?string $requestId, ?string $salt): self
    {
        return new self(
            ipHash: self::ipHash($request->ip(), $salt),
            userAgentFamily: UserAgentFamily::of($request->userAgent()),
            requestId: $requestId,
        );
    }

    /**
     * §8.22.1's `HMAC(daily_salt, ip)`.
     *
     * 🛑 Over the **packed** address, with an IPv4-mapped IPv6 address reduced
     * to its IPv4 form. A dual-stack edge presents one client as
     * `::ffff:192.0.2.1` on one request and `192.0.2.1` on the next, and IPv6
     * has several spellings of every address; keyed as text, one source would
     * be several, and "how many refusals came from this address" would
     * undercount the source it is asked about.
     *
     * 🛑 No salt, no hash — and no fallback to an unsalted or a fresh one. An
     * unsalted digest of an address is reversible by enumerating the address
     * space, and a fresh unpersisted salt puts one row in a hash space nothing
     * else can join.
     *
     * @param  string|null  $salt  {@see DailySalt::BYTES} raw bytes
     * @return string|null 32 raw bytes
     */
    public static function ipHash(?string $address, ?string $salt): ?string
    {
        if ($address === null || $salt === null || $salt === '') {
            return null;
        }

        if (filter_var($address, FILTER_VALIDATE_IP) === false) {
            return null;
        }

        $packed = inet_pton($address);

        if ($packed === false) {
            return null;
        }

        if (strlen($packed) === 16 && str_starts_with($packed, str_repeat("\0", 10)."\xff\xff")) {
            $packed = substr($packed, 12);
        }

        return hash_hmac('sha256', $packed, $salt, true);
    }

    /**
     * The salt of the day `$now` falls in, or null.
     *
     * 🛑 A failure here costs the hash, not the row. A denial written without
     * its keyed address is still evidence of the denial; a denial lost because
     * the salt table was unreachable is not. So the error is caught here,
     * inside the decision log's own fail-open, and counted against it.
     */
    private static function salt(int $now): ?string
    {
        try {
            return app(DailySalt::class)->for(CarbonImmutable::createFromTimestampUTC($now));
        } catch (\Throwable $failure) {
            SwallowedErrors::report(SwallowSite::AccessDecisionLog, $failure);

            return null;
        }
    }
}
