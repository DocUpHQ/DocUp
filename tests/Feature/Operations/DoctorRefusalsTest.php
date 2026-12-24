<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Operations;

use App\Readers\EpochFeed;
use App\Search\SearchEngine;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Analytics\DoctorTest;
use Tests\TestCase;

/**
 * 🛑 `docup:doctor`'s refusals, each made to refuse (RM-102 L-12).
 *
 * The review matched every failure the doctor can record against the suite
 * and found most of them named in no test: the check existed and was correct,
 * and deleting it would have left CI green. `FirstRunTest` asserted that a
 * check with a given name ran, not that it could fail. These configure the
 * condition and read the verdict, so removing or inverting a refusal is a
 * failing test.
 */
final class DoctorRefusalsTest extends TestCase
{
    use DatabaseTransactions;

    /**
     * 🛑 §8.12.13: "`docup:doctor` MUST refuse Tier C without" an epoch feed
     * polled at five seconds or less. The interval is the exposure window
     * after a visibility change, which §8.12.13 calls the largest in the
     * access design.
     *
     * @return iterable<string, array{mixed, string}>
     */
    public static function tierCFeeds(): iterable
    {
        yield 'no feed declared' => [null, 'fail'];
        yield 'a feed one second too slow' => [EpochFeed::INTERVAL_SECONDS + 1, 'fail'];
        yield 'a feed of zero seconds' => [0, 'fail'];
        yield 'a feed at the limit' => [EpochFeed::INTERVAL_SECONDS, 'pass'];
        yield 'a faster feed' => [1, 'pass'];
    }

    #[DataProvider('tierCFeeds')]
    public function test_tier_c_is_refused_without_a_feed_at_or_under_the_limit(mixed $seconds, string $verdict): void
    {
        config(['docup.edge.enforcement_tier' => 'c', 'docup.edge.epoch_feed_seconds' => $seconds]);

        $row = $this->row('Tier C epoch feed');

        $this->assertSame($verdict, $row['status'], $row['detail']);
    }

    /** An enforcement tier the product does not have is refused, not defaulted. */
    public function test_an_unknown_enforcement_tier_is_refused(): void
    {
        config(['docup.edge.enforcement_tier' => 'd']);

        $this->assertSame('fail', $this->row('Enforcement tier')['status']);
    }

    /**
     * 🛑 §8.12.16 and §8.1.9: Argon2id below the OWASP floor is refused.
     * Laravel's own default memory is 1024 KiB, so the floor is configuration
     * that must be set rather than inherited, and an operator who copies a
     * stock `config/hashing.php` gets it wrong silently.
     */
    public function test_argon2_below_the_owasp_floor_is_refused(): void
    {
        config(['hashing.argon.memory' => 19455]);
        $this->assertSame('fail', $this->row('Password hashing')['status']);

        config(['hashing.argon.memory' => 1024]);
        $this->assertSame('fail', $this->row('Password hashing')['status'], "Laravel's default");

        config(['hashing.argon.memory' => 19456, 'hashing.argon.time' => 2, 'hashing.argon.threads' => 1]);
        $this->assertSame('pass', $this->row('Password hashing')['status'], 'the floor itself passes');

        // 🛑 RM-802 (B60-0): the time cost and the threads have a floor too.
        config(['hashing.argon.time' => 1]);
        $this->assertSame('fail', $this->row('Password hashing')['status'], 't=1 passed');

        config(['hashing.argon.time' => 2, 'hashing.argon.threads' => 0]);
        $this->assertSame('fail', $this->row('Password hashing')['status'], 'p=0 passed');
    }

    /**
     * 🛑 The withdrawn tier is refused by name, and says why (RM-279): an
     * installation still set to `b` must hear that it is not on that tier.
     */
    public function test_the_withdrawn_tier_b_is_refused_and_tier_a_states_its_bound(): void
    {
        config(['docup.edge.enforcement_tier' => 'b']);
        $row = $this->row('Enforcement tier');
        $this->assertSame('fail', $row['status']);
        $this->assertStringContainsString('withdrawn', $row['detail']);

        config(['docup.edge.enforcement_tier' => 'a']);
        $row = $this->row('Enforcement tier');
        $this->assertSame('pass', $row['status']);
        $this->assertStringContainsString('next request', $row['detail']);
    }

    /**
     * 🛑 §8.16.1's "doctor warning at the threshold" (RM-115).
     *
     * The row compares the engine's own section count with the configured
     * threshold, so this test reads that count and sets the threshold on
     * either side of it. On the full-text driver the count is InnoDB's
     * estimate, and nothing inside a test transaction moves it.
     */
    public function test_the_search_index_size_warns_only_above_the_threshold(): void
    {
        $sections = app(SearchEngine::class)->sectionCount();

        config(['docup.search.meilisearch_recommended_above_sections' => $sections - 1]);
        $row = $this->row('Search index size');
        $this->assertSame('warn', $row['status'], '🛑 §8.16.1: no warning above the threshold');
        $this->assertStringContainsString('10,000 sections finished within 118 ms for a word in about 5% of them', $row['detail']);

        config(['docup.search.meilisearch_recommended_above_sections' => $sections]);
        $this->assertSame('pass', $this->row('Search index size')['status'], 'a count at the threshold is not above it');
    }

    /**
     * One named row of `docup:doctor --json`, as {@see DoctorTest}
     * reads it: the JSON rather than the table, so the assertion is about the
     * verdict and not the terminal width.
     *
     * @return array{status: string, detail: string}
     */
    private function row(string $check): array
    {
        Artisan::call('docup:doctor', ['--json' => true]);

        /** @var list<array{check?: string, status?: string, detail?: string}> $results */
        $results = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);

        foreach ($results as $result) {
            if (($result['check'] ?? null) === $check) {
                return [
                    'status' => (string) ($result['status'] ?? ''),
                    'detail' => (string) ($result['detail'] ?? ''),
                ];
            }
        }

        $this->fail('docup:doctor no longer reports on `'.$check.'`');
    }
}
