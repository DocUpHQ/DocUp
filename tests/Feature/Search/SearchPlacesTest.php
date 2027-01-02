<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Search;

use App\Metrics\Exposition;
use App\Search\SearchPlaces;
use App\Search\SearchRefused;
use App\Search\SearchRejection;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * 🛑 RM-413: how many searches the default engine runs at once.
 *
 * Fifty searches for a very common word at once used 18 GB of MySQL's memory
 * and, on a smaller machine, stopped the database. {@see SearchPlaces} gives
 * each search one of a fixed number of places; these tests hold the limit,
 * the place given back however the search ends, and the place that frees
 * itself when its process dies.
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
        $places = new SearchPlaces(1);

        $this->assertSame('answer', $places->run(function (): string {
            $this->assertFalse($this->place(0)->get(), 'the search holds the one place while it runs');

            return 'answer';
        }));

        $this->assertTrue($this->place(0)->get(), 'and gives it back when it is done');
    }

    public function test_a_search_that_throws_gives_its_place_back(): void
    {
        $places = new SearchPlaces(1);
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

    public function test_with_every_place_taken_the_search_is_busy_and_never_runs(): void
    {
        $this->assertTrue($this->place(0)->get());
        $this->assertTrue($this->place(1)->get());
        // Place 2 stays free: it is beyond the limit, so a search may not take it.

        $ran = false;

        try {
            (new SearchPlaces(2))->run(static function () use (&$ran): void {
                $ran = true;
            });
            $this->fail('a search with every place taken is refused');
        } catch (SearchRefused $refused) {
            $this->assertSame(SearchRejection::Busy, $refused->rejection);
            $this->assertSame('search.busy', $refused->identifier());
            $this->assertSame(['places' => 2], $refused->context);
        }

        $this->assertFalse($ran, 'the search never ran');
    }

    /**
     * The operator hears that the limit is biting: one warning, however many
     * searches are refused, until a minute has passed.
     */
    public function test_refusals_are_logged_at_most_once_a_minute(): void
    {
        $logged = [];
        Log::listen(static function (MessageLogged $entry) use (&$logged): void {
            if ($entry->message === SearchPlaces::BUSY_MESSAGE) {
                $logged[] = [$entry->level, $entry->context];
            }
        });

        $this->assertTrue($this->place(0)->get());
        $places = new SearchPlaces(1);
        $refuse = static function () use ($places): void {
            try {
                $places->run(static fn (): null => null);
            } catch (SearchRefused) {
                // Busy, as expected.
            }
        };

        $refuse();
        $refuse();
        $refuse();

        $this->assertSame([['warning', ['identifier' => 'search.busy', 'places' => 1]]], $logged, 'one line for three refusals');

        $this->travel(SearchPlaces::LOG_INTERVAL_SECONDS + 1)->seconds();
        $this->place(0)->forceRelease();
        $this->assertTrue($this->place(0)->get());
        $refuse();

        $this->assertCount(2, $logged, 'and another once the minute has passed');
    }

    /**
     * RM-419: every refusal is counted on `/metrics`, which the log line,
     * once a minute, cannot say; and the counter is there at zero before the
     * first, so `increase()` sees the first one.
     */
    public function test_every_refusal_is_counted_on_the_metrics_endpoint(): void
    {
        $this->assertStringContainsString("\ndocup_search_busy_total 0\n", app(Exposition::class)->render());

        $this->assertTrue($this->place(0)->get());
        $places = new SearchPlaces(1);

        for ($i = 0; $i < 3; $i++) {
            try {
                $places->run(static fn (): null => null);
            } catch (SearchRefused) {
                // Busy, as expected.
            }
        }

        $this->place(0)->forceRelease();
        $places->run(static fn (): null => null);

        $body = app(Exposition::class)->render();
        $this->assertStringContainsString("# TYPE docup_search_busy_total counter\ndocup_search_busy_total 3\n", $body, 'three refusals, and the search that ran is not one');
    }

    public function test_any_free_place_is_taken(): void
    {
        // Whichever place the search tries first, it finds the one free.
        foreach ([0, 1, 2] as $free) {
            // Not Cache::flush(): the array store keeps its locks apart from its values.
            foreach ([0, 1, 2] as $number) {
                $this->place($number)->forceRelease();
            }

            foreach ([0, 1, 2] as $number) {
                if ($number !== $free) {
                    $this->assertTrue($this->place($number)->get());
                }
            }

            for ($attempt = 0; $attempt < 6; $attempt++) {
                $this->assertSame('answer', (new SearchPlaces(3))->run(static fn (): string => 'answer'), "place {$free} is free");
            }
        }
    }

    public function test_a_place_frees_itself_when_its_holder_never_gives_it_back(): void
    {
        (new SearchPlaces(1))->run(function (): void {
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

        $this->assertSame('answer', (new SearchPlaces(0))->run(static fn (): string => 'answer'));
        $this->assertSame(0, (new SearchPlaces(0))->places());
    }

    public function test_the_places_come_from_the_configuration(): void
    {
        $this->assertSame(SearchPlaces::DEFAULT_PLACES, SearchPlaces::fromConfig()->places(), 'eight by default');
        $this->assertSame(8, SearchPlaces::DEFAULT_PLACES);

        config(['docup.search.concurrency' => '3']);
        $this->assertSame(3, SearchPlaces::fromConfig()->places(), 'as `.env` gives it, a string');

        config(['docup.search.concurrency' => -4]);
        $this->assertSame(0, SearchPlaces::fromConfig()->places(), 'a negative number is no limit, not an error');

        config(['docup.search.concurrency' => 'eight']);
        $this->assertSame(SearchPlaces::DEFAULT_PLACES, SearchPlaces::fromConfig()->places(), 'a mistake is the default, never no limit');

        config(['docup.search.concurrency' => 1]);
        $this->assertTrue($this->place(0)->get());
        $this->expectExceptionObject(new SearchRefused(SearchRejection::Busy, ['places' => 1]));
        app(SearchPlaces::class)->run(static fn (): null => null);
    }

    private function place(int $number): Lock
    {
        return Cache::lock(SearchPlaces::LOCK_PREFIX.$number, SearchPlaces::HOLD_SECONDS);
    }
}
