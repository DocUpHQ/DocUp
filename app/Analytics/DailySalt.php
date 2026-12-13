<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Analytics;

use App\Support\Uuid;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * 🛑 §8.17.3's daily-rotating salt, and its destruction.
 *
 * > §8.17.3: "Storage MUST be daily rollups only, keyed by a **daily-rotating
 * > salted visitor hash** … **Yesterday's salt MUST NOT be able to re-link
 * > today's visitors**, and the rotated salt MUST be **destroyed, not
 * > archived** — otherwise the personal data you claimed to have discarded is
 * > still there."
 *
 * Three obligations in one sentence, and they are separable:
 *
 * 1. **Rotating daily.** One row per UTC day, minted on first use.
 * 2. **Cannot re-link.** Each day's salt is independent CSPRNG bytes, so the
 *    same reader hashes to an unrelated value tomorrow. Nothing derives one
 *    day's salt from another's — there is no chain, no counter and no seed.
 * 3. **Destroyed, not archived.** {@see self::rotate()} issues a `DELETE`.
 *    There is no `deleted_at` on the table, no superseded state and no history.
 *
 * ## 🛑 Why the third is the one that needs guarding
 *
 * The first two are properties of how the value is generated, and a reviewer
 * can see them in ten lines. The third is a property of what *does not* exist,
 * which is invisible in a diff: somebody adding a `superseded_at` column to
 * "keep the audit trail" would break §8.17.3 while every test that checks
 * today's hashing still passed.
 * `RetentionTest::test_the_salt_table_has_nowhere_to_archive_a_rotated_salt()`
 * therefore asserts over `information_schema` that the table holds no column
 * which could retain a rotated salt, and
 * `ExitCriteriaTest::test_no_analytics_column_can_hold_an_address_a_user_agent_or_a_cookie()`
 * asserts the whole analytics schema holds no IP, user-agent or cookie column.
 *
 * ## 🛑 Why the salt is not cached in Valkey
 *
 * It would be one fewer query per beacon and it was rejected anyway: a cached
 * secret is a second place the secret lives, and the one thing this class
 * promises is that after rotation the bytes are gone. A Valkey copy would
 * survive the `DELETE` until its TTL expired, so "destroyed" would be true of
 * the database and false of the installation — and the operator reading
 * §8.17.3 has no way to see the difference.
 *
 * The cost is one indexed lookup per request that records something, on a path
 * that already resolves a route, authorises a reader and performs an upsert.
 * Within a request it is memoised ({@see self::$memo}), which is where the
 * repetition actually is.
 */
final class DailySalt
{
    /** CSPRNG bytes per salt. SHA-256's block is 64; 32 is its output width. */
    public const int BYTES = 32;

    /**
     * Within-request memo, keyed by `Y-m-d`.
     *
     * 🛑 Static, and that is safe here precisely because the key is the day: a
     * worker process (§11.3) that outlives midnight UTC looks up a key it has
     * never seen and reads the new day's row. A memo keyed on nothing — the
     * obvious `private ?string $salt` — would serve yesterday's salt for the
     * whole of today in a long-lived worker, which is the one failure §8.17.3
     * names by name.
     *
     * @var array<string, string>
     */
    private static array $memo = [];

    /**
     * The salt for a UTC day, minting it if this is the day's first use.
     *
     * @param  CarbonImmutable|null  $day  defaults to today, UTC
     * @return string|null {@see self::BYTES} raw bytes, or null when the day
     *                     asked for is past and its salt has been destroyed
     */
    public function for(?CarbonImmutable $day = null): ?string
    {
        $date = ($day ?? CarbonImmutable::now('UTC'))->toDateString();

        /*
         * 🛑 Every other day is dropped before this day is answered, so the
         * memo holds at most one salt - today's.
         *
         * `rotate()` issues the DELETE and clears the memo in ITS OWN process.
         * Under FrankenPHP's worker mode (§11.3) the serving workers are other
         * processes with their own copy of this static, and a worker that had
         * recorded something yesterday held yesterday's bytes in memory after
         * the row was destroyed - keyed by day and never evicted, so for the
         * remaining life of that worker. §8.17.3 says "destroyed, not
         * archived", and N copies in RAM is an archive with no table.
         *
         * This bounds it to the worker's next recording request, which is the
         * strongest guarantee available without a coordinated signal - and a
         * signal would mean a second place the salt's lifetime is decided. It
         * is a real bound rather than a hope: a worker that never serves again
         * holds nothing new, and one that does serve drops the bytes before it
         * can use them.
         */
        foreach (array_keys(self::$memo) as $memoised) {
            if ($memoised !== $date) {
                unset(self::$memo[$memoised]);
            }
        }

        if (isset(self::$memo[$date])) {
            return self::$memo[$date];
        }

        $existing = $this->read($date);

        if ($existing !== null) {
            return self::$memo[$date] = $existing;
        }

        /*
         * 🛑 A salt is minted for the CURRENT UTC day and never for a past
         * one. Without this guard the mint below would resurrect a key for a
         * day whose salt had already been destroyed, which §8.17.3 forbids
         * outright — and "destroyed" that another code path can undo is not
         * destroyed.
         *
         * The race, found by review and narrow but real: a request captures
         * its UTC day just before midnight, an operator runs
         * `docup:analytics-retention` by hand just after it, and the request
         * reaches this lookup afterwards. The row for its day is gone, so it
         * would insert a replacement. Two harms, not one: a key for a past day
         * is live in the database again, and that day's rows now key on two
         * different salts, so one reader counts as two and every unique figure
         * for the day inflates.
         *
         * The scheduled 03:50 UTC run narrows the window; it cannot close it,
         * because narrowing a window is not enforcing an invariant.
         *
         * Returning null rather than throwing: the callers already handle an
         * absent visitor identifier — {@see VisitorHash::for()} returns null
         * and the recorder answers {@see AnalyticsRefusal::NoVisitor} — so a
         * request caught by this costs one unrecorded event rather than a 500
         * on a reader's page. Losing one event is the correct price for not
         * re-creating a destroyed key.
         */
        if ($date !== CarbonImmutable::now('UTC')->toDateString()) {
            return null;
        }

        /*
         * 🛑 `insertOrIgnore`, then read back — never "read, and insert if
         * absent". Two beacons arriving in the same millisecond on the first
         * request of a UTC day both find no row; one insert wins on the unique
         * index and the other must take the winner's value rather than its own,
         * or that day's visitors are split across two hash spaces and every
         * unique-visitor figure for the day is inflated.
         *
         * The thrown-away `random_bytes` call on the losing request is the
         * cheapest possible way to get that right: no lock, no transaction, no
         * retry loop.
         */
        DB::table('analytics_salts')->insertOrIgnore([
            'id' => Uuid::v7(),
            'day' => $date,
            'salt' => random_bytes(self::BYTES),
            'created_at' => now(),
        ]);

        $minted = $this->read($date);

        if ($minted === null) {
            /*
             * Unreachable short of the row being deleted between the insert and
             * this read — which is the rotation job running against *today*, a
             * state {@see self::rotate()} refuses to create. Reported rather
             * than papered over with a fresh unsaved salt, because an
             * unpersisted salt would hash one request into a space nothing else
             * can ever join.
             */
            throw new \RuntimeException('analytics salt for '.$date.' vanished between insert and read');
        }

        return self::$memo[$date] = $minted;
    }

    /**
     * Destroy every salt for a day before `$keepFrom`.
     *
     * 🛑 `$keepFrom` defaults to **today**, so the current day's salt is never
     * destroyed by a scheduled run. Destroying it mid-day would not leak
     * anything — it would split the day's visitors in two and inflate the
     * figure, the same defect the minting race above avoids.
     *
     * 🛑 A hard `DELETE`, and the model is not involved: there is no Eloquent
     * model for this table, so there is nothing for a future `SoftDeletes`
     * trait to be added to. §8.17.3's "destroyed, not archived" is enforced by
     * the absence of a place to archive to.
     *
     * @param  CarbonImmutable|null  $keepFrom  the earliest day to keep
     * @return int how many salts were destroyed
     */
    public function rotate(?CarbonImmutable $keepFrom = null): int
    {
        $boundary = ($keepFrom ?? CarbonImmutable::now('UTC'))->toDateString();

        $destroyed = DB::table('analytics_salts')->where('day', '<', $boundary)->delete();

        /*
         * The memo is cleared in full rather than per-key. A process holding a
         * destroyed salt in memory is holding exactly the bytes this method
         * exists to remove, and the next `for()` call costs one indexed read.
         */
        self::flushMemo();

        return $destroyed;
    }

    /**
     * Drop the in-process memo without touching a row.
     *
     * 🛑 Public because the memo is cross-request by design — see
     * {@see self::$memo}: under FrankenPHP's worker mode (§11.3) the static
     * outlives the request, which is the whole reason it is keyed by day. A
     * cross-request cache with no way to drop it is a cache no test can
     * disagree with: a rotation test would read the memoised bytes, recompute
     * the same hash and pass while the stored salt had changed underneath it.
     *
     * So this exists for the tests that assert over the salt table, and for
     * {@see self::rotate()}, which must not leave destroyed bytes in memory.
     * It is not a cache invalidation hook and nothing on the serving path calls
     * it: a beacon that dropped the memo would read the row on every request
     * for no benefit.
     */
    public static function flushMemo(): void
    {
        self::$memo = [];
    }

    /**
     * How many salts exist. For `doctor` and for the rotation test's assertion
     * that destruction leaves nothing behind.
     */
    public function count(): int
    {
        return DB::table('analytics_salts')->count();
    }

    /**
     * The earliest day a salt is still stored for, or null if the table is
     * empty.
     *
     * 🛑 This exists because `doctor` asked the question with
     * {@see self::count()} and got a wrong answer. "More than two salts means
     * rotation has stopped" is true, but the converse is not: a scheduler that
     * stopped after one busy day, on an installation whose traffic resumed a
     * week later, leaves exactly two rows - one a week old, one today's. The
     * count is two, the check passed, and a week-old day's rollups were still
     * re-linkable from a known address. Age is the question; the count was a
     * proxy that only happens to answer it on a busy installation.
     *
     * @return CarbonImmutable|null midnight UTC of that day
     */
    public function oldestDay(): ?CarbonImmutable
    {
        /** @var object{day: string}|null $row */
        $row = DB::table('analytics_salts')->orderBy('day')->first(['day']);

        return $row === null
            ? null
            : CarbonImmutable::parse($row->day, 'UTC')->startOfDay();
    }

    /** The stored bytes for a day, or null. */
    private function read(string $date): ?string
    {
        /** @var object{salt: string}|null $row */
        $row = DB::table('analytics_salts')->where('day', $date)->first(['salt']);

        return $row === null ? null : $row->salt;
    }
}
