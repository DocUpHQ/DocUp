<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Analytics;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

/**
 * 🛑 §8.17.3's visitor hash, and §8.17.2's last-byte IP truncation.
 *
 * `HMAC-SHA256(day_salt, truncated_ip)` — computed in memory, with neither
 * input ever written anywhere. The schema has no IP column precisely because
 * this function is the only thing that ever sees one.
 *
 * ## 🛑 The truncated address is the only input
 *
 * The tempting second input is the user-agent family: it separates two readers
 * behind one NAT and the schema still holds no user-agent column, because an
 * HMAC input is not a column. It is deliberately absent.
 *
 * Against it: §8.17.2's profile requires "anonymous statistics only" and "no
 * cross-site identifier", and every bit of entropy added here moves the value
 * along the line from a coarse counter toward a device fingerprint. A coarse
 * browser family adds roughly three bits, which is too little to separate two
 * colleagues on the same /24 and enough to start the argument about what else
 * might be worth adding.
 *
 * For it: nothing that survives the previous paragraph.
 *
 * So the inputs are the day's salt and the truncated address, which is also the
 * shape §8.13.1 already specifies for the delivery-plane decision log
 * (`ip_hash = HMAC(daily_salt, ip)`). One sentence describes it, an operator can
 * check it against this file, and the known consequence — readers sharing a
 * truncated address count as one visitor — errs toward under-counting, which is
 * the direction an audience figure should err in.
 *
 * ## 🛑 Truncation goes further than §8.17.2's words for IPv6
 *
 * §8.17.2 says "last-byte IP truncation", which is CNIL's own formulation and
 * was written for IPv4, where one byte is a quarter of the address. For IPv6 it
 * is one byte of sixteen: SLAAC gives every host a 64-bit interface identifier,
 * so zeroing one byte leaves 56 bits of it intact and the "truncated" address
 * still names a single network card.
 *
 * So: IPv4 keeps 24 bits and IPv6 keeps 64, discarding the whole interface
 * identifier. §8.17.2 is amended in place to say so (2026-12-06),
 * because implementing more than a requirement says is still a divergence from
 * it, and a reader of the specification is entitled to find the behaviour the
 * product has.
 *
 * ## 🛑 This depends on `TrustEdgeProxies` being registered on this origin
 *
 * `$request->ip()` behind the edge returns the edge container's address unless
 * the proxy headers have been resolved. On the documentation origin that does
 * not happen by default, because §8.1.4 gives that origin no middleware group —
 * which is the defect §8.12.17's `ip_allowlist` gate once had,
 * where the consequence was that an operator allowlisted the address from their
 * logs and the gate was then satisfied for every reader on the internet.
 *
 * Here the consequence is quieter and worse for the figure: every reader in the
 * world would share the edge's address, truncate to the same /24, and hash to
 * one visitor. The installation would report one unique visitor per day, for
 * ever, and nothing would look broken.
 *
 * `App\Http\Middleware\TrustEdgeProxies` is first in each group in
 * `routes/docs.php`; a test asserts the beacon's recorded hash differs for two
 * different forwarded addresses. 🛑 Named in prose rather than linked with
 * `{@see}`, because the Laravel architecture preset forbids domain code from
 * depending on middleware — and it is right to: a `use` statement here for the
 * sake of a docblock would be a real compile-time edge from the analytics
 * domain to the HTTP layer, which is the direction that makes a hash function
 * untestable without a kernel.
 */
final readonly class VisitorHash
{
    /**
     * Between the project id and the address in the HMAC input.
     *
     * A NUL byte, because neither a UUID's 16 bytes nor `inet_pton`'s 4 or 16
     * can be relied upon to exclude any particular value, and the one thing
     * that matters is that the boundary is unambiguous rather than printable.
     */
    private const string SEPARATOR = "\0";

    /** @param  DailySalt  $salts  the visitor hash's daily salt (§8.17.3) */
    public function __construct(private DailySalt $salts) {}

    /**
     * The visitor hash for a request, or null when there is no usable address.
     *
     * 🛑 Null rather than a hash of the empty string. A request DocUp cannot
     * place must record nothing: hashing `''` would put every such request in
     * one bucket and report it as a single very busy visitor, which is a figure
     * that looks real.
     *
     * 🛑 Scoped to the project, and that is not cosmetic. The salt is one
     * per DAY, installation-wide, so hashing the address alone gave the same
     * reader the same 32 bytes in every project they visited - and the rows
     * sit in one table beside their `project_id`. Anybody who could read the
     * table could therefore join on `visitor_hash` and learn that one visitor
     * bucket read a customer's private documentation and a competitor's, which
     * is a cross-tenant correlation the operator's own analytics page promises
     * does not exist.
     *
     * The project id and not the domain: §8.17.8 reports per domain as a
     * dimension OF a project, so two hostnames serving one project must agree
     * on who a visitor is or the per-domain breakdown would count each reader
     * once per hostname.
     *
     * A separator the inputs cannot contain, so that a project id ending in
     * the bytes of an address cannot be confused for a shorter id and a longer
     * address - the ordinary length-extension footgun of concatenating two
     * binary fields.
     *
     * @param  string  $projectId  the project's raw UUID bytes
     * @param  CarbonImmutable|null  $day  the UTC day whose salt to use
     * @return string|null 32 raw bytes
     */
    public function for(Request $request, string $projectId, ?CarbonImmutable $day = null): ?string
    {
        $truncated = self::truncate((string) $request->ip());

        if ($truncated === null) {
            return null;
        }

        $salt = $this->salts->for($day);

        /*
         * 🛑 No salt, no hash, and no fallback. {@see DailySalt::for()} returns
         * null for a past day whose salt has been destroyed, and the only
         * alternatives here would be to hash with a fresh unpersisted salt —
         * putting one request in a hash space nothing can ever join — or to
         * hash without one, which would make the identifier recomputable from
         * an address for ever. The caller answers
         * {@see AnalyticsRefusal::NoVisitor} and the event is not recorded.
         */
        if ($salt === null) {
            return null;
        }

        return hash_hmac(
            'sha256',
            $projectId.self::SEPARATOR.$truncated,
            $salt,
            true,
        );
    }

    /**
     * The same hash for an AI agent, over the principal it acts as (§8.24.14).
     *
     * 🛑 Never its address. An agent calls from its service's servers, whose
     * addresses change from call to call, so one person's searches would count
     * as several visitors and pass §8.17.5's threshold alone. For the same
     * reason every agent without a sign-in counts as one principal between
     * them: nothing tells two of them apart.
     *
     * @param  string  $principal  who the agent acts as; never stored
     * @param  string  $projectId  raw 16 bytes
     */
    public function forAgent(string $principal, string $projectId, ?CarbonImmutable $day = null): ?string
    {
        $salt = $this->salts->for($day);

        // An address packs to 4 or 16 bytes, so the prefix keeps the two kinds apart.
        return $salt === null ? null : hash_hmac('sha256', $projectId.self::SEPARATOR.'agent'.self::SEPARATOR.$principal, $salt, true);
    }

    /**
     * §8.17.2's truncation: IPv4 to /24, IPv6 to /64.
     *
     * Returns the truncated address in packed form, or null when the input is
     * not an address at all.
     *
     * 🛑 Packed rather than presentation form, so `::ffff:192.0.2.1` and
     * `192.0.2.1` cannot hash differently. `inet_pton` normalises both the
     * compressed-zeroes spellings of IPv6 and the IPv4-mapped form, and two
     * spellings of one address hashing to two visitors would double that
     * reader in the figure.
     */
    public static function truncate(string $address): ?string
    {
        $packed = @inet_pton($address);

        if ($packed === false) {
            return null;
        }

        $length = strlen($packed);

        if ($length === 16) {
            /*
             * 🛑 An IPv4-mapped address is an IPv4 address and must truncate as
             * one. `::ffff:a.b.c.d` (RFC 4291 §2.5.5.2) is how a dual-stack
             * listener presents an IPv4 client, and a reader can arrive in the
             * mapped form on one request and the bare form on the next.
             *
             * Found by `VisitorHashTruncationTest` on its first run, and it was
             * the class of defect this file's own note warns about: the mapped
             * form's first eight bytes are all zero, so truncating it as IPv6
             * returned `::` for **every** mapped address. Every reader behind a
             * dual-stack edge would have hashed to one visitor, the
             * installation would have reported one unique visitor per day for
             * ever, and nothing would have looked broken.
             *
             * Reducing it to the 4-byte form rather than zeroing in place is
             * what makes the two spellings hash identically instead of merely
             * both being truncated.
             */
            if (str_starts_with($packed, str_repeat("\0", 10)."\xff\xff")) {
                $packed = substr($packed, 12);
                $length = 4;
            }
        }

        if ($length === 4) {
            /* IPv4: keep 24 bits — §8.17.2's last byte, discarded. */
            return substr($packed, 0, 3)."\0";
        }

        if ($length === 16) {
            /*
             * IPv6: keep the /64 routing prefix and discard the whole interface
             * identifier. See the class note for why one byte is not enough
             * here, and for the amendment this behaviour carries.
             *
             * 🛑 The deprecated IPv4-compatible form (`::a.b.c.d`, RFC 4291
             * §2.5.5.1) and NAT64's well-known prefix (`64:ff9b::/96`) are
             * deliberately **not** special-cased. Both land inside a single /64
             * and therefore truncate to a constant, which is the collapse the
             * mapped form was fixed for — but the IPv4-compatible form has been
             * deprecated since 2006 and is not produced by any listener DocUp
             * runs behind, and NAT64 traffic genuinely does share one translator
             * whose clients DocUp cannot distinguish without reading the
             * embedded address, which is 32 bits of client identity §8.17.2
             * requires it to discard a quarter of. Under-counting behind a
             * NAT64 translator is the correct outcome, not a defect.
             */
            return substr($packed, 0, 8).str_repeat("\0", 8);
        }

        /* Neither 4 nor 16 bytes is not an address `inet_pton` can produce. */
        return null;
    }
}
