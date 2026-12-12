<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Builds;

use App\Audit\CanonicalJson;
use App\Builds\BuildPlan;
use PHPUnit\Framework\TestCase;

/**
 * §8.5.2's plan digest: the number that decides whether a build runs at all,
 * because a trigger whose digest equals the published build's is short-
 * circuited with no container started.
 *
 * 🛑 Every input moves the digest, and nothing else does. An input left out
 * would let two different builds pass for one, and the second would never
 * run; anything outside the inputs, such as the order the sources arrived
 * in, would rebuild what is already built.
 *
 * @phpstan-type Source array{source_id: string, repository_id: string, ref: string, commit_sha: string, source_path: string}
 */
final class BuildPlanTest extends TestCase
{
    private const string VERSION = "\x01\x02\x03\x04\x05\x06\x07\x08\x09\x0a\x0b\x0c\x0d\x0e\x0f\x10";

    private const string SOURCE_A = "\xaa\xaa\xaa\xaa\xaa\xaa\xaa\xaa\xaa\xaa\xaa\xaa\xaa\xaa\xaa\xaa";

    private const string SOURCE_B = "\xbb\xbb\xbb\xbb\xbb\xbb\xbb\xbb\xbb\xbb\xbb\xbb\xbb\xbb\xbb\xbb";

    /** The digest is the canonical JSON of exactly §8.5.2's five inputs. */
    public function test_the_digest_is_the_canonical_json_of_its_five_inputs(): void
    {
        $plan = $this->plan();
        $expected = hash('sha256', CanonicalJson::encode([
            'version' => bin2hex(self::VERSION),
            'sources' => [
                bin2hex(self::SOURCE_A).':'.str_repeat('a', 40),
                bin2hex(self::SOURCE_B).':'.str_repeat('b', 40),
            ],
            'config_digest' => 'config-digest',
            'env_digest' => 'env-digest',
            'pipeline_version' => BuildPlan::PIPELINE_VERSION,
        ]));

        $this->assertSame($expected, $plan->digest());
        $this->assertSame(hex2bin($expected), $plan->digestBytes());
        $this->assertSame([
            'version' => bin2hex(self::VERSION),
            'sources' => [
                bin2hex(self::SOURCE_A).':'.str_repeat('a', 40),
                bin2hex(self::SOURCE_B).':'.str_repeat('b', 40),
            ],
            'config_digest' => 'config-digest',
            'env_digest' => 'env-digest',
            'pipeline_version' => BuildPlan::PIPELINE_VERSION,
            'plan_digest' => $expected,
        ], $plan->toArray());
    }

    /**
     * 🛑 `ordered(...)`: two triggers that resolved the same sources in a
     * different order are one plan, or a composed project rebuilds on every
     * webhook.
     */
    public function test_the_order_the_sources_arrive_in_changes_nothing(): void
    {
        $forwards = $this->plan();
        $backwards = $this->plan(sources: array_reverse($this->sources()));

        $this->assertSame($forwards->digest(), $backwards->digest());
        $this->assertSame($forwards->orderedSources(), $backwards->orderedSources());
    }

    /** 🛑 Each input, changed alone, makes a different plan. */
    public function test_every_input_moves_the_digest(): void
    {
        $digest = $this->plan()->digest();
        [$first, $second] = $this->sources();
        $second['commit_sha'] = str_repeat('c', 40);

        foreach ([
            'version' => $this->plan(version: str_repeat("\x11", 16)),
            'a commit' => $this->plan(sources: [$first, $second]),
            'a source dropped' => $this->plan(sources: [$first]),
            'configuration' => $this->plan(config: 'other-config'),
            'environment' => $this->plan(env: 'other-env'),
            'pipeline' => new BuildPlan(self::VERSION, $this->sources(), 'config-digest', 'env-digest', BuildPlan::PIPELINE_VERSION + 1),
        ] as $input => $plan) {
            $this->assertNotSame($digest, $plan->digest(), "{$input} did not move the digest");
        }
    }

    /**
     * A published digest matches in either encoding the database hands back,
     * the raw 32 bytes or hex in either case, and nothing matches no digest.
     */
    public function test_a_published_digest_matches_in_either_encoding(): void
    {
        $plan = $this->plan();

        $this->assertTrue($plan->matches($plan->digest()));
        $this->assertTrue($plan->matches(strtoupper($plan->digest())));
        $this->assertTrue($plan->matches($plan->digestBytes()));
        $this->assertFalse($plan->matches(null));
        $this->assertFalse($plan->matches(''));
        $this->assertFalse($plan->matches($this->plan(config: 'other-config')->digest()));
    }

    /** §8.4.7 in a single-pass build: each source keeps the ref this plan pinned. */
    public function test_each_source_keeps_the_ref_it_was_pinned_at(): void
    {
        $this->assertSame(
            [bin2hex(self::SOURCE_B) => 'release', bin2hex(self::SOURCE_A) => 'main'],
            $this->plan(sources: array_reverse($this->sources()))->refsBySource(),
        );
    }

    /** @param  list<Source>|null  $sources */
    private function plan(
        string $version = self::VERSION,
        ?array $sources = null,
        string $config = 'config-digest',
        string $env = 'env-digest',
    ): BuildPlan {
        return new BuildPlan($version, $sources ?? $this->sources(), $config, $env);
    }

    /** @return array{Source, Source} */
    private function sources(): array
    {
        return [
            [
                'source_id' => self::SOURCE_A,
                'repository_id' => str_repeat("\x01", 16),
                'ref' => 'main',
                'commit_sha' => str_repeat('a', 40),
                'source_path' => 'docs',
            ],
            [
                'source_id' => self::SOURCE_B,
                'repository_id' => str_repeat("\x02", 16),
                'ref' => 'release',
                'commit_sha' => str_repeat('b', 40),
                'source_path' => '',
            ],
        ];
    }
}
