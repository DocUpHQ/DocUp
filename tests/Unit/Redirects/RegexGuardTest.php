<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Redirects;

use App\Redirects\RedirectEngine;
use App\Redirects\RedirectRefused;
use App\Redirects\RedirectRejection;
use App\Redirects\RedirectSet;
use App\Redirects\RegexGuard;
use PHPUnit\Framework\TestCase;
use Tests\Support\AbuseCorpus;

/**
 * 🛑 §8.11.4's six controls, and §17's exit criterion: "A catastrophic-
 * backtracking regex is rejected by the linter."
 *
 * > "Regular-expression rules MUST be contained by a length cap (255), a
 * > nested-quantifier linter, a compile check, a lowered PCRE backtrack
 * > limit, a **fixed deterministic per-request evaluation cap** (20) and an
 * > installation-wide kill switch. A time-budget cap that silently skips
 * > rules under load makes redirect behaviour nondeterministic, which is
 * > worse than a fixed cap."
 *
 * 🛑 The last sentence is the one with a test of its own below, because it
 * is the design decision rather than a number: a fixed cap is the
 * requirement and a clock is the thing it refuses.
 */
final class RegexGuardTest extends TestCase
{
    /**
     * 🛑 The exit criterion, with the classic shapes.
     *
     * Each of these takes a 30-character pattern and a 40-character
     * non-matching input into billions of steps. They are refused at save
     * time, by shape, before they are ever compiled against input.
     */
    public function test_catastrophic_backtracking_is_refused_by_the_linter(): void
    {
        $catastrophic = [
            '/x/(a+)+$',
            '/x/(a*)*b',
            '/x/([a-z]+)+/',
            '/x/(\w{2,})+/',
            '/x/(a|aa)+$',
            '/x/(\d+|\d+\d)+/',
        ];

        foreach ($catastrophic as $pattern) {
            $this->assertNotNull(
                RegexGuard::nestedQuantifier($pattern),
                $pattern.' is catastrophic and the linter did not see it',
            );

            $this->assertRefused($pattern, RedirectRejection::RegexNestedQuantifier);
        }
    }

    /**
     * 🛑 The corpus's own two patterns, which were not among the six above.
     *
     * `redirect-004` is the textbook nested quantifier and `redirect-005` is
     * four levels of it. Both were once committed to and driven by
     * nothing: this file had six catastrophic patterns of its own and the
     * corpus had two more, and no one had noticed the sets were different.
     *
     * Asserted at the linter rather than through a save, because a corpus
     * pattern is a bare regular expression while a stored rule's `from` is a
     * path — wrapping one in a plausible path would be this test inventing
     * the fixture rather than reading it.
     */
    public function test_the_corpus_patterns_are_seen_by_the_linter(): void
    {
        $patterns = [];

        foreach (AbuseCorpus::ofCategory('redirect') as $case) {
            $input = $case['input'] ?? null;

            if (is_array($input) && ($input['type'] ?? null) === 'regex') {
                $patterns[$case['id']] = (string) $input['pattern'];
            }
        }

        // RM-738: the cases this driver proves, named in code, so a new regex
        // case fails here until it is added, rather than passing unseen.
        $this->assertSame(['redirect-004', 'redirect-005'], array_keys($patterns), 'the regex cases changed; §9.4 is append-only');

        foreach ($patterns as $id => $pattern) {
            $this->assertNotNull(
                RegexGuard::nestedQuantifier($pattern),
                "Corpus case {$id} is catastrophic and the linter did not see it: {$pattern}",
            );
        }
    }

    /**
     * And an ordinary pattern is not refused.
     *
     * Without this the linter could satisfy the criterion by refusing
     * everything, which would meet the letter of §8.11.4 and remove the
     * feature.
     */
    public function test_ordinary_patterns_are_accepted(): void
    {
        $ordinary = [
            '/en/v2/rfc-(\d+)\.html',
            '/(en|ja)/v2/guide/(.*)',
            '/en/[^/]+/api/.*',
            '/docs/\d{4}/\d{2}/(.+)\.html',
        ];

        foreach ($ordinary as $pattern) {
            $this->assertNull(RegexGuard::nestedQuantifier($pattern), $pattern.' was flagged and is fine');
            RegexGuard::assertUsable($pattern);
        }

        $this->addToAssertionCount(count($ordinary));
    }

    /** §8.11.4's 255-byte cap. */
    public function test_an_overlong_pattern_is_refused(): void
    {
        $this->assertRefused('/'.str_repeat('a', 300), RedirectRejection::RegexTooLong);
    }

    /** §8.11.4's compile check. */
    public function test_an_uncompilable_pattern_is_refused(): void
    {
        $this->assertRefused('/en/(unclosed', RedirectRejection::RegexUncompilable);
    }

    /**
     * 🛑 §8.11.4's backtrack limit, measured rather than asserted from the
     * constant.
     *
     * The linter cannot catch every catastrophic pattern — recognising them
     * in general is undecidable — so the limit is what catches the rest.
     * This drives a pattern the linter deliberately misses and checks that
     * the match **returns quickly and reports no match** rather than
     * running for minutes.
     */
    public function test_the_backtrack_limit_bounds_a_pattern_the_linter_missed(): void
    {
        /*
         * No group at all, so the syntactic linter correctly ignores it —
         * and eight adjacent quantifiers over the same character make PCRE
         * explore O(n^8) partitions of a non-matching input. Polynomial
         * rather than exponential, which is exactly the class a linter
         * looking for nested quantifiers is not built to see.
         */
        $pattern = '/x*x*x*x*x*x*x*x*y';

        $this->assertNull(RegexGuard::nestedQuantifier($pattern), 'this test needs a pattern the linter misses');

        /*
         * A subject that ends in the required `y`, so PCRE cannot reject it
         * on a missing character and must backtrack; and PHP's own
         * backtrack limit raised far out of the way, so only the pattern's
         * (*LIMIT_MATCH) can stop it. With no `y`, the old subject failed
         * in under a millisecond whatever the limit (RM-771, B68-1).
         */
        $previous = ini_get('pcre.backtrack_limit');
        ini_set('pcre.backtrack_limit', '1000000000');

        try {
            $started = hrtime(true);
            $result = RegexGuard::match($pattern, '/'.str_repeat('x', 40).'zy');
            $error = preg_last_error();
            $elapsed = (hrtime(true) - $started) / 1_000_000;
        } finally {
            ini_set('pcre.backtrack_limit', (string) $previous);
        }

        $this->assertNull($result, 'a pattern that exceeded its budget has not matched');
        $this->assertSame(PREG_BACKTRACK_LIMIT_ERROR, $error, '🛑 the pattern\'s own match limit did not bite');
        $this->assertLessThan(
            500.0,
            $elapsed,
            '🛑 the backtrack limit did not bite: '.round($elapsed).' ms on a 42-character input',
        );
    }

    /**
     * 🛑 Anchored at both ends.
     *
     * An unanchored redirect pattern matches a substring, so `/guide`
     * would fire on `/not-the-guide/page` — which is not what any operator
     * writing a redirect means, and is how a rule intended for one section
     * silently captures another.
     */
    /**
     * 🛑 RM-527 (§8.11.4): a top-level alternation is anchored as a whole.
     * `\A/old|/legacy\z` matched anything starting `/old` or ending
     * `/legacy`, and a forced rule wins over a page that exists.
     */
    public function test_a_top_level_alternation_matches_only_its_branches(): void
    {
        $this->assertNotNull(RegexGuard::match('/old|/legacy', '/old'));
        $this->assertNotNull(RegexGuard::match('/old|/legacy', '/legacy'));
        $this->assertNull(RegexGuard::match('/old|/legacy', '/old-but-current/page'));
        $this->assertNull(RegexGuard::match('/old|/legacy', '/en/v2/not/legacy'));
        $this->assertSame(['/en/v2/x', 'x'], RegexGuard::match('/en/v2/(x)|/en/v3/(y)', '/en/v2/x'), 'the wrapper captures nothing of its own');
    }

    /** RM-527: a tilde the operator escaped is accepted, and an unbalanced `)` cannot close the wrapper. */
    public function test_an_escaped_tilde_compiles_and_a_stray_bracket_does_not(): void
    {
        $this->assertTrue(RegexGuard::compiles('/a\~b'));
        $this->assertNotNull(RegexGuard::match('/a\~b', '/a~b'));
        $this->assertNotNull(RegexGuard::match('/a~b', '/a~b'));
        $this->assertFalse(RegexGuard::compiles('/a)|(/b'), 'the bare pattern does not compile, whatever the wrapper makes of it');
    }

    public function test_patterns_are_anchored(): void
    {
        $this->assertNotNull(RegexGuard::match('/guide/.*', '/guide/page.html'));
        $this->assertNull(
            RegexGuard::match('/guide/.*', '/not-the-guide/page.html'),
            'an unanchored pattern would capture a section it was not written for',
        );
    }

    /**
     * 🛑 §8.11.4's cap is a **count**, not a clock, and this is the
     * assertion about that sentence.
     *
     * A time budget would make the same request behave differently under
     * load — a rule that fires on a quiet morning and not at noon, with a
     * reader getting a 404 an operator cannot reproduce. 20 is the same on
     * every replica on every request.
     */
    /**
     * 🛑 The cap, driven: the constant alone was asserted, so a refactor
     * dropping `$budget--` or the `$budget <= 0` check would have let a
     * project with 500 regex rules evaluate every one on every miss
     * (RM-771, B68-2).
     */
    public function test_the_twenty_first_regex_rule_is_never_evaluated(): void
    {
        $engine = new RedirectEngine;
        $rule = static fn (int $position, string $from, string $kind = 'regex'): array => [
            'id' => 'r'.$position,
            'position' => $position,
            'kind' => $kind,
            'forced' => false,
            'from' => $from,
            'to' => '/found.html',
            'status' => 301,
        ];

        $misses = static fn (int $count, int $from = 1): array => array_map(
            static fn (int $n): array => $rule($n, '/miss-'.$n.'/.*'),
            range($from, $from + $count - 1),
        );

        $hit = '/page\\.html';

        // Nineteen misses spend nineteen: the twentieth rule still runs.
        $this->assertSame(
            '/found.html',
            $engine->follow(new RedirectSet([...$misses(19), $rule(20, $hit)], regexEnabled: true), '/page.html')?->to,
        );

        // Twenty misses spend the budget: the twenty-first is never tried.
        $this->assertNull(
            $engine->follow(new RedirectSet([...$misses(20), $rule(21, $hit)], regexEnabled: true), '/page.html'),
            '🛑 the cap did not stop the twenty-first regex evaluation',
        );

        // Rules of other kinds cost nothing: thirty exact misses first change nothing.
        $exact = array_map(static fn (int $n): array => $rule($n, '/miss-'.$n.'.html', 'exact'), range(1, 30));

        $this->assertSame(
            '/found.html',
            $engine->follow(new RedirectSet([...$exact, ...$misses(19, 31), $rule(50, $hit)], regexEnabled: true), '/page.html')?->to,
        );
    }

    public function test_the_evaluation_cap_is_a_fixed_count(): void
    {
        $this->assertSame(20, RegexGuard::MAX_EVALUATIONS_PER_REQUEST);
        $this->assertIsInt(RegexGuard::MAX_EVALUATIONS_PER_REQUEST);

        $source = (string) file_get_contents(dirname(__DIR__, 3).'/app/Redirects/RedirectEngine.php');

        foreach (['microtime', 'hrtime', 'time()', 'Carbon'] as $clock) {
            $this->assertStringNotContainsString(
                $clock,
                $source,
                '🛑 the engine must not consult a clock: §8.11.4 refuses a time budget by name',
            );
        }
    }

    private function assertRefused(string $pattern, RedirectRejection $expected): void
    {
        try {
            RegexGuard::assertUsable($pattern);
        } catch (RedirectRefused $refused) {
            $this->assertSame($expected, $refused->rejection, 'wrong refusal for "'.$pattern.'"');

            return;
        }

        $this->fail('"'.$pattern.'" was accepted and should have been refused');
    }
}
