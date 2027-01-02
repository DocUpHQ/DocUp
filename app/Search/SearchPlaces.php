<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Search;

use App\Metrics\MetricStore;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * 🛑 How many searches the default engine runs at once, across the whole
 * installation (RM-413).
 *
 * InnoDB holds every row a `MATCH` finds in memory while it answers, and
 * §8.16.6 says why a `LIMIT` does not help: the cost is the match set. For a
 * word in nearly every section of 500,000, that is about 360 MB a query.
 * Nothing else limits how many run together: the rate limiters count requests
 * a minute, not requests running. Fifty at once used 18 GB on a 31 GB
 * machine, and on a smaller one MySQL was killed and every caller got a 500.
 *
 * So each search takes one of a fixed number of places first, and a caller
 * that finds none free is told at once that the search is busy (a 503 with
 * `Retry-After` on the web and in the API) instead of joining the pile.
 *
 * 🛑 At once, with no wait. A search waiting here would hold a web worker
 * doing nothing, and the workers are a limited pool too: a pile of waiting
 * searches would stop pages being served. The caller waits instead, for
 * `Retry-After`. And it keeps the request path free of sleeps, which the
 * strict architecture preset forbids outside its named list.
 *
 * A place is a lock in the shared cache, so every web and queue process on
 * every machine counts against the same places. It holds for at most
 * {@see self::HOLD_SECONDS}, so a process that dies holding one frees it by
 * itself.
 */
final class SearchPlaces
{
    /** The cache key of place N is this prefix and N. */
    public const string LOCK_PREFIX = 'docup:search:place:';

    /**
     * The longest a place is held, in seconds, if it is never given back.
     *
     * Longer than any search should run: the slowest measured, fifty common
     * words at once, took 30 s. A search still running when its place expires
     * lets one more start, which is the price of a place that frees itself.
     */
    public const int HOLD_SECONDS = 60;

    /**
     * What a busy answer asks the caller to wait, in seconds.
     *
     * About one common-word search's length on the measured installation
     * (two seconds of processor), which is when a place is likely free.
     */
    public const int RETRY_AFTER_SECONDS = 2;

    /**
     * The line logged while searches are being answered busy, so one query in
     * a log collector finds every one.
     */
    public const string BUSY_MESSAGE = 'Searches are being answered busy: every place for one was taken (RM-413).';

    /** Seconds between two busy lines, across the installation. */
    public const int LOG_INTERVAL_SECONDS = 60;

    /** The shared cache key that spaces the busy lines. */
    private const string LOGGED_KEY = 'docup:search:busy-logged';

    /** How many places there are when the setting is absent or unreadable. */
    public const int DEFAULT_PLACES = 8;

    /** @param  int  $places  how many searches may run at once; 0 turns the limit off */
    public function __construct(private readonly int $places) {}

    /**
     * The installation's places, from `docup.search.concurrency`.
     *
     * A value that is not a number, such as a typing mistake in `.env`, is
     * the default and not 0: 0 turns the limit off, and a mistake must not.
     */
    public static function fromConfig(): self
    {
        $places = config('docup.search.concurrency');

        return new self(is_numeric($places) ? max(0, (int) $places) : self::DEFAULT_PLACES);
    }

    /** How many searches may run at once; 0 when there is no limit. */
    public function places(): int
    {
        return $this->places;
    }

    /**
     * Run a search in a free place, and give the place back however it ends.
     *
     * @template T
     *
     * @param  callable(): T  $search
     * @return T
     *
     * @throws SearchRefused {@see SearchRejection::Busy} when every place is taken
     */
    public function run(callable $search): mixed
    {
        if ($this->places === 0) {
            return $search();
        }

        $place = $this->take();

        try {
            return $search();
        } finally {
            // 🛑 In `finally`: a search that throws gives its place back too,
            // or every failed query would cost a place for HOLD_SECONDS.
            $place->release();
        }
    }

    /**
     * A free place, or a refusal.
     *
     * Starts at a random place, so that searches arriving together spread over
     * the places instead of all trying place 0 first.
     *
     * @throws SearchRefused
     */
    private function take(): Lock
    {
        $first = random_int(0, $this->places - 1);

        for ($i = 0; $i < $this->places; $i++) {
            $place = Cache::lock(self::LOCK_PREFIX.(($first + $i) % $this->places), self::HOLD_SECONDS);

            if ($place->get()) {
                return $place;
            }
        }

        $this->report();

        throw new SearchRefused(SearchRejection::Busy, ['places' => $this->places]);
    }

    /**
     * Say in the log that searches are being refused, at most once a minute.
     *
     * The operator's signal that `DOCUP_SEARCH_CONCURRENCY` is biting: the
     * reader is told, and nobody else would be. Once a minute, because a busy
     * installation refuses many searches a second, and a line for each would
     * fill the disk exactly when the database is short of memory. The key is
     * in the shared cache, so it is once a minute for the installation, not
     * for each process.
     */
    private function report(): void
    {
        // Every refusal counted; only the log line is limited to one a minute.
        app(MetricStore::class)->countSearchBusy();

        if (Cache::add(self::LOGGED_KEY, true, self::LOG_INTERVAL_SECONDS)) {
            Log::warning(self::BUSY_MESSAGE, ['identifier' => SearchRejection::Busy->value, 'places' => $this->places]);
        }
    }
}
