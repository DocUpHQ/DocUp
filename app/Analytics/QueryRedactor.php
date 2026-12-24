<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Analytics;

/**
 * 🛑 §8.17.5's "query redaction **before** storage".
 *
 * > §8.17.5: "The system MUST report page traffic and search queries, with
 * > k-anonymity thresholds on displayed queries (a query seen by fewer than k
 * > visitors is never shown) and **query redaction before storage**."
 *
 * ## 🛑 Two defences, and they protect against different things
 *
 * The k-anonymity threshold ({@see AnalyticsReports}) stops a query **one
 * person** typed from being displayed. It does nothing about what is on disk:
 * the row is written either way, and a threshold is a `HAVING` clause somebody
 * can remove.
 *
 * Redaction stops the *content* from being written at all. It is the defence
 * that still works after a database dump, a backup restore, a binlog read or a
 * `SELECT` by whoever holds the credentials — none of which pass through the
 * report layer.
 *
 * §17's Phase 30 note records why no query rows may be written until both exist:
 * "raw reader queries — which
 * carry product names, customer names and occasionally credentials typed into
 * the wrong box — sit unredacted in a table with no k-threshold in front of
 * it".
 *
 * ## 🛑 What is redacted, and the shape of the decision
 *
 * Redaction here is **replacement by a category marker**, not deletion. A query
 * of `reset password for alice@example.com` becomes
 * `reset password for [email]`. The marker keeps the row useful — "readers
 * search for password resets" survives — while the identifying span does not.
 * Deleting the span instead would leave `reset password for ` and quietly
 * change what the operator reads.
 *
 * Five categories, each because of a specific thing readers really type into
 * documentation search:
 *
 * - `[email]` — the single most common accidental disclosure.
 * - `[token]` — a long run of base64url, hex or JWT-shaped text. Someone
 *   debugging an API pastes the failing bearer token into the search box of the
 *   page documenting it. This one is the reason the requirement exists.
 * - `[url]` — an absolute URL, which carries hosts, paths and often a token in
 *   its query string.
 * - `[ip]` — an address, which is personal data and is what §8.17.2's
 *   truncation rule is about elsewhere in this product.
 * - `[number]` — a long digit run: card numbers, account numbers, phone
 *   numbers, national identifiers. Short numbers are left alone because `v2`,
 *   `8080` and `404` are what documentation search is for.
 *
 * 🛑 The order matters and is not alphabetical. URLs are matched before tokens
 * and emails, because a URL containing either must be redacted as a whole
 * rather than left as `https://host/[token]` — the surviving host is itself the
 * disclosure in a private-network URL.
 *
 * ## 🛑 What this is not
 *
 * It is not a secret scanner and it does not claim to catch everything. A
 * password that looks like a word is a word. The honest framing is in
 * `docs/operator/docs/analytics.md`: redaction removes the shapes that are
 * recognisably identifying, the k-threshold hides what one person typed, and
 * an operator who needs neither should leave `analytics_enabled` false — which
 * is the default.
 */
final class QueryRedactor
{
    /**
     * Longest stored query, matching the `search_queries.query` column.
     *
     * 🛑 Truncation happens **after** redaction, not before. Cutting first
     * could split an email or a token in half and leave the surviving half
     * unmatched by the pattern that would have caught it whole.
     */
    public const int MAX_LENGTH = 255;

    /**
     * The ordered redaction table: pattern => marker.
     *
     * @var array<string, string>
     */
    private const PATTERNS = [
        /*
         * An absolute URL, first. The scheme anchors it, and everything up to
         * whitespace goes — host, path, query and fragment together, because
         * any of the four can carry the thing being protected.
         */
        '~\b[a-z][a-z0-9+.-]*://\S+~i' => '[url]',

        /*
         * An email address. Deliberately looser than RFC 5322: this is matching
         * what people type, and a pattern that insisted on correctness would
         * pass over the typo'd address that is just as identifying.
         */
        /*
         * 🛑 The `~` in the local-part class is escaped. It is also the
         * delimiter, and unescaped it terminates the pattern early — which
         * PCRE reports by refusing to compile, `preg_replace` reports by
         * returning null, and this class's fail-closed branch then turns into
         * every query being discarded. Caught by the corpus on its first run,
         * where twenty cases returned the empty string at once.
         */
        /*
         * 🛑 Any letter, in any script, on either side of the `@`, and `u` so
         * the letters are read as characters. `josé@example.com` and
         * `alice@bücher.example` were stored as typed (RM-797, B33-18).
         */
        '~[\p{L}\p{M}\p{N}_.!#$%&\'*+/=?^`{|}\~-]+@[\p{L}\p{N}]([\p{L}\p{M}\p{N}-]*[\p{L}\p{N}])?(\.[\p{L}\p{N}]([\p{L}\p{M}\p{N}-]*[\p{L}\p{N}])?)+~iu' => '[email]',

        /*
         * A JWT: three base64url segments separated by dots. Matched before the
         * generic token pattern so the whole thing goes as one unit rather than
         * leaving the dots and a tail behind.
         */
        '~\beyJ[\w-]{8,}\.[\w-]{8,}\.[\w-]*~' => '[token]',

        /*
         * A long opaque run: hex, base64url or anything else that mixes cases
         * and digits over 24 characters. 24 is the shortest length at which a
         * natural-language word is not a plausible explanation; it is above
         * every real documentation term and below every API key format in
         * common use.
         */
        '~\b[A-Za-z0-9_-]{24,}\b~' => '[token]',

        /*
         * 🛑 And a standard-base64 secret, which may hold `/`, `+` and `=`, or
         * a shorter key id: a run of twenty or more with a capital letter and
         * a digit in it. An AWS secret key, and its 20-character access key id,
         * were stored as typed (RM-797, B33-18, B67-4).
         */
        '~(?<![A-Za-z0-9+/=_-])(?=[A-Za-z0-9+/=_-]*[A-Z])(?=[A-Za-z0-9+/=_-]*[0-9])[A-Za-z0-9+/=_-]{20,}~' => '[token]',

        /*
         * An IPv4 address, and a loose net for colon-separated runs.
         *
         * 🛑 These are the BACKSTOP, not the defence. Real addresses are
         * removed before this loop runs, by {@see self::redactAddresses()},
         * because a regex for IPv6 is both unreadable and - as this one was -
         * quietly wrong. The pattern below matched `2001:db8:1::1` as far as
         * `2001:db8:1:` and left `::1` in the column, and did not match
         * `2001:db8::1234:5678` or `fe80::1` at all.
         */
        '~\b\d{1,3}(\.\d{1,3}){3}\b~' => '[ip]',
        '~\b([0-9a-f]{1,4}:){2,}[0-9a-f]{0,4}\b~i' => '[ip]',

        /*
         * A long digit run, with separators. Nine digits is above a year, a
         * port, an HTTP status and a version; it is at or below a phone number,
         * a card number and most account numbers.
         */
        // With brackets too, as `(555) 123-4567` is written (RM-797, B33-18).
        '~(?<![\w])\+?\(?\d[\d\s().-]{7,}\d\b~' => '[number]',
    ];

    /**
     * Redact a query for storage.
     *
     * 🛑 Returns the empty string when nothing survives, and the caller treats
     * that as "do not store". A row whose query is `[token]` and nothing else
     * tells an operator that somebody pasted a token, which is worth knowing;
     * a row whose query is empty tells them nothing and still costs a
     * visitor-linked write.
     *
     * @param  string  $query  exactly what the reader typed
     * @return string the value for `search_queries.query`
     */
    public static function redact(string $query): string
    {
        /*
         * Control characters first, including the newlines a paste brings with
         * it. Done before the patterns because `\S+` and `\b` both behave
         * differently either side of a stray newline, and a redactor whose
         * result depends on invisible characters is one nobody can test.
         */
        $value = preg_replace('~[\x00-\x1f\x7f]+~u', ' ', $query);

        if (! is_string($value)) {
            /*
             * `preg_replace` returns null on a malformed-UTF-8 subject under
             * the `u` modifier. 🛑 Fail closed: a query DocUp cannot read is
             * one it must not store, because the patterns below never ran on it
             * and "unredacted" is the state it is in.
             */
            return '';
        }

        /*
         * 🛑 Exact addresses first, before any pattern has a chance to
         * half-match one. The order is the fix: the loose colon pattern below
         * replaced the leading half of a compressed address and left the rest,
         * so the stored query carried `::1` - still identifying, and now
         * wearing a `[ip]` beside it that said the redaction had worked.
         */
        $value = self::redactAddresses($value);

        foreach (self::PATTERNS as $pattern => $marker) {
            $replaced = preg_replace($pattern, $marker, $value);

            if (! is_string($replaced)) {
                return '';
            }

            $value = $replaced;
        }

        /*
         * Collapse whitespace and lowercase. Lowercasing is not cosmetic: it is
         * what makes `Install` and `install` one row, and the k-anonymity count
         * is over distinct visitors **per query**, so two spellings of one
         * query are two counts of three visitors rather than one count of six —
         * and both would stay below the threshold and never be shown.
         */
        $value = preg_replace('~\s+~u', ' ', $value);
        $value = is_string($value) ? trim($value) : '';

        return mb_substr(mb_strtolower($value), 0, self::MAX_LENGTH);
    }

    /**
     * Replace anything PHP can parse as an IP address with `[ip]`.
     *
     * 🛑 The platform's own parser rather than a pattern, and that is the
     * whole point. The question "is this an IP address" has one correct answer
     * and PHP already knows it; every regex written for IPv6 is an
     * approximation of that answer which is wrong somewhere, and the place
     * this one was wrong was compressed notation - which is the spelling
     * people actually type.
     *
     * `filter_var` and not `inet_pton`, for one reason: `inet_pton` is
     * documented to raise a warning on input it cannot parse, and feeding it
     * every colon-bearing token in a search query means feeding it mostly
     * things that are not addresses. Suppressing that with `@` worked and was
     * the wrong shape - a silencing operator in a privacy path hides the next
     * diagnostic too, and `error_reporting()` returning 0 inside it is a
     * global this method does not own. `filter_var` returns false and says
     * nothing, by contract. Verified on this project's PHP that the two agree
     * on every corpus case, the IPv4-embedded forms included.
     *
     * It is also strictly more precise than the pattern it backs up. A time
     * like `12:30` matches the loose colon pattern and is not an address, so
     * the parser leaves it alone; `fe80::1` does not match the pattern and is
     * an address, so this removes it.
     *
     * The candidate net is wide - any run of hex digits, colons and dots
     * containing at least one colon - because the cost of handing the parser
     * something that is not an address is one failed parse, while the cost of
     * not offering it one is a reader's address in a column the schema test
     * swears holds none.
     *
     * 🛑 But it must match a WHOLE token, and the first version of this method
     * did not - which made it a privacy regression rather than a fix. Without
     * the boundary assertions, `token_GHIJKLMNOPQRSTdead::1` matched the
     * `dead::1` INSIDE it and became `token_ghijklmnopqrst[ip]`: the opaque
     * run left behind was then 20 characters, under the 24 the `[token]`
     * pattern needs, so twenty characters of somebody's pasted credential went
     * into the column. The previous behaviour stored `[token]::1`, which was
     * wrong in a far cheaper direction.
     *
     * It also ate ordinary text: `std::string` became `st[ip]string`.
     *
     * So the candidate may not be preceded or followed by anything that would
     * make it part of a larger identifier. `:` and `.` are in the lookbehind
     * as well as the word characters, so a match cannot begin halfway through
     * an address either.
     *
     * 🛑 `]` is in the lookbehind to keep {@see self::redact()} IDEMPOTENT,
     * which the corpus asserts. Without it, re-redacting this method's own
     * output turned `[token]::1` into `[token][ip]` - a second pass inventing
     * an address that was never there, and a transform whose result depends on
     * how many times it has run. `[` is deliberately NOT in it, so a bracketed
     * literal of the kind a URL carries, `[fe80::1]`, is still removed.
     */
    private static function redactAddresses(string $value): string
    {
        $replaced = preg_replace_callback(
            '~(?<![0-9A-Za-z_:.\]-])[0-9A-Fa-f:]*:[0-9A-Fa-f:.]*(?![0-9A-Za-z_-])~',
            static fn (array $match): string => filter_var($match[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false
                ? $match[0]
                : '[ip]',
            $value,
        );

        /* Fail closed, as {@see self::redact()} does on a subject it cannot read. */
        return is_string($replaced) ? $replaced : '';
    }
}
