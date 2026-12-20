<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Config;

use App\Builds\FailureCatalogue;
use App\Config\ConfigParser;
use App\Config\ConfigRefused;
use App\Config\ConfigRejection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\HostileConfigs;
use Tests\TestCase;

/**
 * The abuse corpus's `config` family (§9.4), driven against the real parser.
 *
 * §8.4.9 parses configuration **outside any sandbox**, which makes the parser
 * an attack surface reachable from any connected repository: the file arrives
 * from a git host, and nothing has vetted it. The six cases here are the four
 * caps and the two keys a repository may never set.
 *
 * 🛑 This file exists because Phase 37 found the family had no driver at all.
 * `ConfigContractTest` has always asserted the same behaviour — and it is the
 * better test of the *contract*, because it tries every forbidden key rather
 * than the corpus's two. What it did not do is read the corpus, so nothing
 * noticed that four of the six committed identifiers named refusals the
 * application cannot produce. An expectation nothing checks is not evidence;
 * it is a note. The corpus is the commitment (§9.4), so the commitment is what
 * gets driven here, case by case, with the case's own text in the failure
 * message.
 */
final class ConfigCorpusTest extends TestCase
{
    /**
     * 🛑 Every case, by its own expected identifier.
     *
     * The assertion is `identifier()`, not the enum case: the identifier is
     * what reaches an operator in a build failure and what the corpus
     * committed to, and the two can drift apart — which is precisely what had
     * happened here.
     *
     * @param  array<string, mixed>  $case
     */
    #[DataProvider('configCases')]
    #[Group('timing')]
    public function test_a_hostile_configuration_is_refused_with_the_committed_identifier(array $case): void
    {
        $yaml = $this->fixtureFor($case);

        $started = hrtime(true);

        try {
            ConfigParser::parse($yaml, '.docup.yaml');
        } catch (ConfigRefused $refused) {
            $elapsed = (hrtime(true) - $started) / 1_000_000_000;

            $this->assertSame(
                $case['expect'],
                $refused->identifier(),
                "Corpus case {$case['id']} (defends §{$case['defends']}) expected {$case['expect']}.",
            );

            /*
             * §8.4.9's own exit criterion: "fail with a documented identifier
             * in under a second". A parser that eventually refuses a 300 KiB
             * file has still read 300 KiB, and that is the half of the
             * criterion that fails silently. Generous by two orders of
             * magnitude against what the gate costs, because a tight bound on
             * a shared runner is a flaky test rather than a stronger promise.
             */
            $this->assertLessThan(
                1.0,
                $elapsed,
                "Corpus case {$case['id']} was refused after {$elapsed}s; §8.4.9 says under a second.",
            );

            // A refusal with no sentence is a build that stops and says nothing.
            $this->assertTrue(
                FailureCatalogue::has($case['expect']),
                "{$case['expect']} has no entry in FailureCatalogue.",
            );

            return;
        }

        $this->fail("Corpus case {$case['id']} was ACCEPTED. It defends §{$case['defends']}.");
    }

    /**
     * 🛑 Every `config` expectation names a refusal the parser can produce.
     *
     * This is the check that was missing, stated as narrowly as it can be: the
     * corpus may commit to any identifier it likes, and
     * {@see ConfigRejection::identifiers()} is the complete list of the ones
     * that exist. A case expecting anything else is a case that can never pass
     * — and, before Phase 37, four of six did.
     */
    public function test_every_config_expectation_names_a_real_rejection(): void
    {
        $known = ConfigRejection::identifiers();

        foreach (self::cases() as $case) {
            $this->assertContains(
                $case['expect'],
                $known,
                "Corpus case {$case['id']} expects [{$case['expect']}], which no ConfigRejection carries. "
                .'Either the parser lost a refusal or the corpus names one it never had.',
            );
        }
    }

    /** Every case carries the fixture it needs, by builder or by input. */
    public function test_every_config_case_has_a_fixture(): void
    {
        foreach (self::cases() as $case) {
            $this->assertTrue(
                isset($case['builder']) || isset($case['input']),
                "Corpus case {$case['id']} names neither a builder nor an input, so nothing can drive it.",
            );

            if (isset($case['builder'])) {
                $this->assertNotSame(
                    '',
                    HostileConfigs::build((string) $case['builder']),
                    "Builder [{$case['builder']}] produced nothing.",
                );
            }
        }
    }

    /**
     * The cap fixtures are over their caps, which is not self-evident.
     *
     * A fixture that drifted under its cap would still be refused — by the
     * schema, for having an unknown `padding` key — and the case would pass
     * while proving nothing about the cap it was written for.
     */
    public function test_the_cap_fixtures_are_actually_over_their_caps(): void
    {
        $this->assertGreaterThan(
            ConfigRejection::MAX_BYTES,
            strlen(HostileConfigs::build('yaml_256kb_plus')),
            'the oversize fixture is no longer over MAX_BYTES',
        );

        $depth = substr_count(HostileConfigs::build('yaml_depth_40'), "\n") - 2;

        $this->assertGreaterThan(
            ConfigRejection::MAX_DEPTH,
            $depth,
            'the deep-nesting fixture is no longer over MAX_DEPTH',
        );
    }

    /** @param  array<string, mixed>  $case */
    private function fixtureFor(array $case): string
    {
        if (isset($case['builder'])) {
            return HostileConfigs::build((string) $case['builder']);
        }

        $this->assertIsArray($case['input'], "Corpus case {$case['id']} has no usable input.");

        /** @var array<string, scalar> $input */
        $input = $case['input'];

        return HostileConfigs::fromInput($input);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function configCases(): iterable
    {
        foreach (self::cases() as $case) {
            yield $case['id'].' '.($case['builder'] ?? 'input') => [$case];
        }
    }

    /** @return list<array<string, mixed>> */
    private static function cases(): array
    {
        /** @var array{cases: list<array<string, mixed>>} $corpus */
        $corpus = json_decode(
            (string) file_get_contents(__DIR__.'/../../Fixtures/AbuseCorpus/corpus.json'),
            true,
            64,
            JSON_THROW_ON_ERROR,
        );

        return array_values(array_filter(
            $corpus['cases'],
            static fn (array $case): bool => ($case['category'] ?? null) === 'config',
        ));
    }
}
