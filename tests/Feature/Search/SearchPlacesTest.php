<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Search;

use App\Search\SearchPlaces;
use App\Search\SearchRefused;
use App\Search\SearchRejection;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * 🛑 RM-413: how many searches the default engine runs at once.
 *
 * Fifty searches for a very common word at once used 18 GB of MySQL's memory
 * and, on a smaller machine, stopped the database. {@see SearchPlaces} gives
 * each search one of a fixed number of places; these tests hold the limit,
 * the wait, the place given back however the search ends, and the place that
 * frees itself when its process dies.
 *
 * 🛑 On an array store of this test's own. The tests' cache is Valkey, shared
 * by every test process, and a place held there would make another process's
 * search busy.
 */
final class SearchPlacesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['cache.default' => 'array']);
    }

    public function test_a_search_runs_in_a_free_place_and_gives_it_back(): void
    {
        $places = new SearchPlaces(1, 0);

        $this->assertSame('answer', $places->run(function (): string {
            $this->assertFalse($this->place(0)->get(), 'the search holds the one place while it runs');

            return 'answer';
        }));

        $this->assertTrue($this->place(0)->get(), 'and gives it back when it is done');
    }

    public function test_a_search_that_throws_gives_its_place_back(): void
    {
        $places = new SearchPlaces(1, 0);

        $reached = false;

        try {
            $places->run(static function (): string {
                throw new \RuntimeException('the query failed');
            });
        } catch (\RuntimeException $failed) {
            $reached = $failed->getMessage() === 'the query failed';
        }

        $this->assertTrue($reached, 'the search\'s own exception reaches the caller');

        $this->assertTrue($this->place(0)->get(), 'a failed search does not keep its place');
    }

    #[Group('timing')]
    public function test_with_every_place_taken_the_search_is_busy_after_the_wait_and_never_runs(): void
    {
        $this->assertTrue($this->place(0)->get());
        $this->assertTrue($this->place(1)->get());
        // Place 2 stays free: it is beyond the limit, so a search may not take it.

        $places = new SearchPlaces(2, 150);
        $ran = false;
        $started = hrtime(true);

        try {
            $places->run(static function () use (&$ran): void {
                $ran = true;
            });
            $this->fail('a search with every place taken is refused');
        } catch (SearchRefused $refused) {
            $this->assertSame(SearchRejection::Busy, $refused->rejection);
            $this->assertSame('search.busy', $refused->identifier());
            $this->assertSame(['places' => 2], $refused->context);
        }

        $waited = (hrtime(true) - $started) / 1_000_000;

        $this->assertFalse($ran, 'the search never ran');
        $this->assertGreaterThanOrEqual(150, $waited, 'it waited for a place first');
        $this->assertLessThan(1_500, $waited, 'and not much longer');
    }

    public function test_a_search_waits_for_a_place_that_comes_free(): void
    {
        // Held for one second, as if by a search that is about to finish.
        $this->assertTrue(Cache::lock(SearchPlaces::LOCK_PREFIX.'0', 1)->get());

        $this->assertSame('answer', (new SearchPlaces(1, 3_000))->run(static fn (): string => 'answer'));
    }

    public function test_a_place_frees_itself_when_its_holder_never_gives_it_back(): void
    {
        (new SearchPlaces(1, 0))->run(function (): void {
            $this->travel(SearchPlaces::HOLD_SECONDS - 1)->seconds();
            $this->assertFalse($this->place(0)->get(), 'held for the whole hold');

            // The process died here: the place is not released by it.
            $this->travel(2)->seconds();
            $this->assertTrue($this->place(0)->get(), 'and free once the hold is over');
        });
    }

    public function test_no_places_turns_the_limit_off(): void
    {
        $this->assertTrue($this->place(0)->get());

        $this->assertSame('answer', (new SearchPlaces(0, 0))->run(static fn (): string => 'answer'));
        $this->assertSame(0, (new SearchPlaces(0, 0))->places());
    }

    public function test_the_places_come_from_the_configuration(): void
    {
        $this->assertSame(8, SearchPlaces::fromConfig()->places(), 'eight by default');

        config(['docup.search.concurrency.places' => 3]);
        $this->assertSame(3, SearchPlaces::fromConfig()->places());

        config(['docup.search.concurrency.places' => -4]);
        $this->assertSame(0, SearchPlaces::fromConfig()->places(), 'a negative number is no limit, not an error');

        config(['docup.search.concurrency.places' => 'eight']);
        $this->assertSame(SearchPlaces::DEFAULT_PLACES, SearchPlaces::fromConfig()->places(), 'a mistake is the default, never no limit');

        config(['docup.search.concurrency' => ['places' => 1, 'wait_ms' => 'soon']]);
        $this->assertTrue($this->place(0)->get());
        $started = hrtime(true);

        try {
            SearchPlaces::fromConfig()->run(static fn (): null => null);
        } catch (SearchRefused) {
            // Busy, after the default wait.
        }

        $this->assertGreaterThanOrEqual(SearchPlaces::DEFAULT_WAIT_MILLISECONDS, (hrtime(true) - $started) / 1_000_000);
        $this->place(0)->forceRelease();

        config(['docup.search.concurrency' => ['places' => 1, 'wait_ms' => 0]]);
        $this->assertTrue($this->place(0)->get());
        $this->expectExceptionObject(new SearchRefused(SearchRejection::Busy, ['places' => 1]));
        app(SearchPlaces::class)->run(static fn (): null => null);
    }

    private function place(int $number): Lock
    {
        return Cache::lock(SearchPlaces::LOCK_PREFIX.$number, SearchPlaces::HOLD_SECONDS);
    }
}
