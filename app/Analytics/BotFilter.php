<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Analytics;

use DeviceDetector\Parser\Bot;
use DeviceDetector\Parser\Client\Library;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Http\Request;

/**
 * 🛑 §8.17.6's user-agent bot filtering.
 *
 * > §8.17.6: "Bot filtering MUST be user-agent based. 🛑 A GeoIP database MUST
 * > NOT be bundled … `matomo/device-detector` is LGPL-3.0-or-later and its
 * > licence boundary MUST be recorded in §13.5."
 *
 * ## 🛑 Why a library and not a regular expression in config
 *
 * A hand-maintained list was the cheaper option and it is the wrong one. A bot
 * list does not fail loudly: it goes stale, the crawlers it no longer matches
 * are counted as readers, and every traffic figure in the admin UI drifts
 * upward with nothing anywhere saying so. The operator's only symptom is a
 * number that looks like growth.
 *
 * `matomo/device-detector` carries roughly five hundred bot patterns maintained
 * by people whose product depends on them, which is the one property a list in
 * this repository could never have.
 *
 * ## 🛑 The licence boundary
 *
 * LGPL-3.0-or-later in an Apache-2.0 product. The boundary is that it is a
 * **separable composer dependency**: it is required by name in `composer.json`,
 * resolved into `vendor/`, not vendored into DocUp's own source, and
 * replaceable by anyone who receives the image. Only this class and its test
 * reference it, so the replacement is one file. §13.5 records the licence; this
 * comment records where the boundary runs, which is the half a licence list
 * cannot express.
 *
 * ## 🛑 Not a setting
 *
 * There is no `bot_filtering.enabled`. An operator who turned it off would be
 * reading a figure whose meaning had changed silently — "page views" would mean
 * something different from what the admin UI's label says, and from what it
 * meant last month. `config/analytics.php` makes the **cache TTL** a setting,
 * because that is a performance decision, and not the filtering, because that
 * is a correctness one.
 */
final readonly class BotFilter
{
    /**
     * Longest user-agent considered.
     *
     * A header longer than this is not a user-agent; truncating before the
     * parser bounds the regular-expression work an unauthenticated caller can
     * ask for, which is the same reasoning §8.11.4 applies to redirect regexes
     * and §9.3.5 to 404 bursts.
     */
    public const int MAX_LENGTH = 512;

    /** @param  Repository  $cache  remembers each user agent's verdict, so a returning crawler is classified once */
    public function __construct(private Repository $cache) {}

    /**
     * Whether a request came from something that should not be counted.
     *
     * 🛑 **An absent or empty user-agent counts as a bot.** Every real browser
     * sends one, `navigator.sendBeacon` sends the page's own, and a request
     * without one is a script. Treating it as a reader would make the cheapest
     * possible forged request the one that inflates the figure, and the
     * fail-safe direction for an audience measurement is to discard.
     */
    public function isBot(Request $request): bool
    {
        $agent = (string) $request->userAgent();

        if (trim($agent) === '') {
            return true;
        }

        return $this->matches(substr($agent, 0, self::MAX_LENGTH));
    }

    /**
     * Whether a user-agent string matches a known bot, memoised by its hash.
     *
     * The cache key is a hash of the string and not the string itself: a
     * user-agent is attacker-supplied and arbitrary-length, and a cache key
     * built from one is a way to write arbitrary bytes into key space an
     * operator reads with `KEYS`.
     */
    private function matches(string $agent): bool
    {
        /*
         * Narrowed rather than cast, per the level-9 idiom in
         * {@see \App\Branding\Assets\AssetIntake::maxPixels()}. 0 on an
         * unreadable value, which disables the memo rather than the filter -
         * slower, never wrong.
         */
        $configured = config('analytics.bot_cache_seconds');
        $ttl = max(0, is_numeric($configured) ? (int) $configured : 0);

        $resolve = static function () use ($agent): bool {
            $bot = new Bot;

            /*
             * `discardDetails()` makes a match return a bare marker rather than
             * the bot's name and producer, which is the point: DocUp needs the
             * boolean and has nowhere to put the name, since §8.17.3 forbids a
             * user-agent column. `parse()` returns null when nothing matched.
             */
            $bot->discardDetails();
            $bot->setUserAgent($agent);

            if ($bot->parse() !== null) {
                return true;
            }

            /*
             * 🛑 **And HTTP libraries, which device-detector does not classify
             * as bots.** Measured against 6.5.2: `curl/8.5.0`,
             * `python-requests/2.32.3`, `Wget/1.21.4` and `Go-http-client/2.0`
             * all return null from the bot parser and are named by the library
             * parser; every real browser user-agent returns null from both.
             *
             * They are excluded because of what the figure claims to be. The
             * admin UI's label says readers, and a scripted fetch is not one —
             * a CI job polling a documentation page every minute would
             * otherwise be the installation's most engaged visitor.
             *
             * §8.17.6 says "bot filtering MUST be user-agent based", and this
             * is still exactly that: one more user-agent test, no network, no
             * database, no fingerprint. 🛑 What it is not is an anti-forgery
             * control — a forged request can send any user-agent it likes, and
             * nothing user-agent based can tell. The beacon's protection
             * against forgery is the §8.11.8 penalty box and the rollup shape,
             * which caps what one address can contribute to a day.
             */
            $library = new Library;
            $library->setUserAgent($agent);

            return $library->parse() !== null;
        };

        if ($ttl === 0) {
            return $resolve();
        }

        /** @var bool $cached */
        $cached = $this->cache->remember(
            'analytics:bot:'.hash('xxh128', $agent),
            $ttl,
            $resolve,
        );

        return $cached;
    }
}
