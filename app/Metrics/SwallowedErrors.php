<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Metrics;

use Illuminate\Support\Facades\Log;

/**
 * 🛑 What a fail-open catch does instead of nothing (Q-18).
 *
 * Several paths are fail-open by requirement: recording a decision must not
 * refuse the reader it records (§8.22.2), a metrics write must not fail the
 * page it measures (§15.1), an announcement must not fail the build it
 * announces (§8.20.5). Each catches `\Throwable`, and until Phase 40 each
 * caught it in silence — so a `TypeError` in a writer, which is a defect,
 * looked exactly like a transient outage, and both looked exactly like
 * nothing. The denial trail that §8.12.22 and every incident review read could
 * stop being written and nobody would be told.
 *
 * The paths stay fail-open. What changes is that a failure leaves three
 * marks, each able to survive the failure of the others:
 *
 * 1. **An in-process tally**, which cannot fail. A scrape uses it to count its
 *    own unreadable keys, and a long-lived worker accumulates it.
 * 2. **A counter in {@see MetricStore}**, published on `/metrics` as
 *    `docup_swallowed_errors_total{site="…"}` for every
 *    {@see SwallowSite::counted()} site, so an increase is an alert an
 *    operator can write.
 * 3. **A log line**: `error` for an `\Error` — a type, value or argument
 *    error is a defect the catch was never meant to hide — and `warning` for an
 *    exception, which is the outage the path was designed to survive.
 *
 * ## 🛑 One log line per site per minute, per host
 *
 * {@see MetricStore} used to swallow without logging, and its reason was
 * right: during a cache outage every observation fails, and a line per
 * observation, on the serving path, at request volume, is a second outage
 * wearing the costume of diagnostics. So lines are throttled — and not through
 * the cache, which may be the thing that is down, nor through a static alone,
 * which php-fpm forgets at the end of every request. A stamp file's
 * modification time is the one piece of state every worker on a host shares
 * that depends on neither Valkey nor MySQL. The tally and the counter are not
 * throttled: they count every failure.
 *
 * ## 🛑 No message from a database exception
 *
 * A failed insert's message carries its statement with the bindings
 * interpolated, and the bindings of `security_events` include a raw address.
 * §8.22.2 makes that table "the only place a raw IP exists"; a log line that
 * quoted the failed write would be a second place, kept for as long as the
 * logs are. So a `\PDOException` is logged by its class, its SQLSTATE and the
 * driver's error number — `2002` is a refused connection and `1146` a missing
 * table, which is the diagnosis — and never by its message.
 */
final class SwallowedErrors
{
    /** Seconds between two log lines for one site on one host. */
    public const int LOG_INTERVAL_SECONDS = 60;

    /** The message every line carries, so one query finds them all. */
    public const string MESSAGE = 'a fail-open path swallowed an error';

    /** @var array<string, int> site => failures reported by this process */
    private static array $tally = [];

    /** @var array<string, int> site => unix time this process last logged it */
    private static array $loggedAt = [];

    /** Set while a count is being written; see {@see self::report()}. */
    private static bool $persisting = false;

    /**
     * Report a failure that a fail-open path is about to swallow.
     *
     * Never throws, by construction: it is called from inside catch blocks
     * whose whole contract is that nothing escapes them.
     */
    public static function report(SwallowSite $site, \Throwable $error): void
    {
        self::$tally[$site->value] = (self::$tally[$site->value] ?? 0) + 1;

        try {
            /*
             * 🛑 Guarded against re-entry. The count is written through
             * {@see MetricStore}, whose own fail-open catch reports here. The
             * store's sites are never counted, so today the recursion ends one
             * level down; the guard is what keeps it ending if a site is ever
             * declared counted by mistake.
             */
            if ($site->counted() && ! self::$persisting) {
                self::$persisting = true;

                try {
                    (new MetricStore)->countSwallowed($site);
                } finally {
                    self::$persisting = false;
                }
            }

            if (self::due($site)) {
                Log::log($error instanceof \Error ? 'error' : 'warning', self::MESSAGE, self::context($site, $error));
            }
        } catch (\Throwable) {
            /*
             * 🛑 The one catch here that cannot report itself, because it is
             * the reporter. Reaching it means the log channel threw too, and
             * the tally above has already counted the failure that led here.
             */
        }
    }

    /**
     * How many failures this process has reported for one site.
     *
     * Under php-fpm that is "during this request"; under a worker it is
     * "during this worker's life". {@see Exposition} reads the difference
     * across one render, which means the same thing under both.
     */
    public static function count(SwallowSite $site): int
    {
        return self::$tally[$site->value] ?? 0;
    }

    /**
     * Forget the log throttle, so the next failure of each site logs again.
     *
     * For the tests that assert a line was written, in the spirit of
     * `DailySalt::flushMemo()`: a throttle that outlives
     * the test that tripped it would silence the next one. Nothing on a
     * request path calls it; the tally is deliberately left alone, because a
     * count that can be reset is not a count.
     */
    public static function forgetThrottle(): void
    {
        self::$loggedAt = [];

        foreach (SwallowSite::cases() as $site) {
            @unlink(self::stamp($site));
        }
    }

    /**
     * Whether this site may log now, and if so, claim the interval.
     *
     * The static is checked first so a flood inside one long-lived process
     * costs no file-system call; the stamp is what makes the interval hold
     * across the processes of one host.
     */
    private static function due(SwallowSite $site): bool
    {
        $now = time();

        if (($now - (self::$loggedAt[$site->value] ?? 0)) < self::LOG_INTERVAL_SECONDS) {
            return false;
        }

        $stamp = self::stamp($site);

        clearstatcache(true, $stamp);
        $last = @filemtime($stamp);

        if (is_int($last) && ($now - $last) < self::LOG_INTERVAL_SECONDS) {
            self::$loggedAt[$site->value] = $last;

            return false;
        }

        /*
         * A stamp that cannot be written still logs, once per interval per
         * process through the static. Silence is the failure this class
         * exists to end, so the fallback errs toward the line.
         */
        @touch($stamp, $now);
        self::$loggedAt[$site->value] = $now;

        return true;
    }

    /**
     * Under `storage/framework/cache`, whose own `.gitignore` excludes
     * everything, so a stamp can never reach a commit.
     */
    private static function stamp(SwallowSite $site): string
    {
        return storage_path('framework/cache/swallowed-'.$site->value.'.stamp');
    }

    /**
     * @return array<string, mixed>
     */
    private static function context(SwallowSite $site, \Throwable $error): array
    {
        $context = [
            'site' => $site->value,
            'exception' => $error::class,
            'code' => $error->getCode(),
            // Where it was thrown: for a defect, the line to fix.
            'at' => basename($error->getFile()).':'.$error->getLine(),
        ];

        if ($error instanceof \PDOException) {
            // See the class note: the bindings are in the message, never logged.
            $context['driver_code'] = is_array($error->errorInfo) ? ($error->errorInfo[1] ?? null) : null;

            return $context;
        }

        $context['message'] = $error->getMessage();

        return $context;
    }
}
