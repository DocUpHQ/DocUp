<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Access;

use App\Access\AccessDecision;
use App\Access\AccessLeaf;
use App\Access\AccessReason;
use App\Access\AccessRequest;
use App\Access\AccessSurface;
use App\Access\DecisionTable;
use App\Access\EffectiveAccess;
use App\Auth\AccessLevel;
use PHPUnit\Framework\TestCase;

/**
 * 🛑 §12.3's "generated exhaustive decision table", with §17's Phase 21 exit
 * criterion inside it.
 *
 * The table is {@see DecisionTable}: every combination of the inputs §12.3's
 * conjunction reads, 307,200 cases, each with an expectation stated from the
 * specification rather than read back from the kernel. The operator guide
 * renders the same class, so this test and the documentation cannot disagree.
 * Phase 17 found the cost of the alternative: §8.7.13's mode matrix was prose
 * that had drifted from the code, and the fix was to generate it.
 *
 * 🛑 Unit, not feature, and that is a property of the subject rather than a
 * shortcut. §12.3 requires `EffectiveAccess` to be **pure**, and purity is
 * what lets every case run in about a second. HTTP round trips could only
 * sample the table, and could not assert the two axes whose whole content is
 * that they change *nothing*.
 *
 * Every case is decided once, in {@see self::sweep()}, and the three tests
 * that read decisions share that sweep. Each collects its disagreements and
 * asserts once, naming the first twenty by case number and axes, so a failure
 * says where and a pass does not cost a million assertions.
 *
 * @phpstan-import-type DecisionCase from DecisionTable
 *
 * @phpstan-type Sweep array{
 *     driven: int,
 *     wrong: list<string>,
 *     unwired: list<string>,
 *     reached: int,
 *     listed_changed: list<string>,
 *     listed_unpaired: list<string>,
 *     surface_changed: list<string>,
 *     surface_unpaired: list<string>,
 * }
 */
final class DecisionTableTest extends TestCase
{
    /** How many disagreements a failure message names. */
    private const int SHOWN = 20;

    /**
     * The one sweep of the table through the kernel, once per process.
     *
     * The function is pure, so deciding each case once and letting three
     * tests read the answers is the same evidence as deciding it three times,
     * at a third of the cost: about a second rather than three.
     *
     * @var Sweep|null
     */
    private static ?array $sweep = null;

    /**
     * 🛑 Every case, through the real function, on every field a decision
     * carries: the outcome, the status, the reason, the demand, the level
     * established, the leaf credited, the deciding rule, the shadow rule, the
     * challenge and public cacheability.
     */
    public function test_the_full_matrix_is_asserted(): void
    {
        $sweep = self::sweep();

        $this->assertSame(DecisionTable::count(), $sweep['driven'], 'every case is driven, not a sample');
        $this->assertSame(
            [],
            array_slice($sweep['wrong'], 0, self::SHOWN),
            count($sweep['wrong']).' of '.$sweep['driven'].' cases disagree with §12.3',
        );
    }

    /**
     * 🛑 The full product of the axes: every value of every type the kernel
     * reads, and every combination of them exactly once.
     *
     * Pinned at 307,200, so a fifth level or surface cannot leave the table
     * partial: the number moves, this fails, and whoever added the value has
     * to state the new expectations. The numbering is checked as a mixed-radix
     * count over the axes, which proves that each combination appears once and
     * that none is missing, without holding 307,200 keys in memory.
     */
    public function test_the_table_is_the_full_product_of_its_axes(): void
    {
        $axes = DecisionTable::axes();
        $levels = array_map(static fn (AccessLevel $level): string => $level->value, AccessLevel::cases());

        $this->assertSame($levels, $axes['project']);
        $this->assertSame($levels, $axes['version']);
        $this->assertSame([DecisionTable::INHERIT, ...$levels], $axes['mount'], '§12.3: `inherit` is a value of its own');
        $this->assertSame([DecisionTable::NO_COMPONENT, ...$levels], $axes['component'], '§8.7.7: so is no component');
        $this->assertSame(['active', 'hidden'], $axes['listed']);
        $this->assertSame(AccessSurface::cases(), $axes['surface']);
        $this->assertCount(4, $axes['surface'], '§8.12.21 names four surfaces');

        // Every leaf kind is held by some reader and accepted by some policy.
        $held = [];
        $accepted = [];

        foreach (DecisionTable::READERS as $reader) {
            foreach ($reader['leaves'] as $leaf) {
                $held[$leaf->value] = true;
            }
        }

        foreach (DecisionTable::POLICIES as $policy) {
            foreach ($policy['leaves'] as $leaf) {
                $accepted[$leaf->value] = true;
            }
        }

        foreach (AccessLeaf::cases() as $leaf) {
            $this->assertArrayHasKey($leaf->value, $held, 'no reader in the table holds '.$leaf->value);
            $this->assertArrayHasKey($leaf->value, $accepted, 'no policy in the table accepts '.$leaf->value);
        }

        $this->assertSame(4 * 8 * 5 * 5 * 4 * 2 * 12 * 4, DecisionTable::count());
        $this->assertSame(307_200, DecisionTable::count());

        $positions = [];
        $radix = [];

        foreach ($axes as $axis => $values) {
            $radix[$axis] = count($values);

            foreach ($values as $position => $value) {
                $positions[$axis][$value instanceof AccessSurface ? $value->value : $value] = $position;
            }
        }

        $driven = 0;
        $misnumbered = [];

        foreach (DecisionTable::cases() as $case) {
            $driven++;
            $index = 0;

            foreach ([
                'project' => $case['project'],
                'policy' => $case['policy'],
                'mount' => $case['mount'],
                'component' => $case['component'],
                'version' => $case['version'],
                'listed' => $case['listed'],
                'reader' => $case['reader'],
                'surface' => $case['surface']->value,
            ] as $axis => $value) {
                $index = $index * $radix[$axis] + ($positions[$axis][$value] ?? -1);
            }

            if ($case['case'] !== $driven || $index + 1 !== $driven) {
                $misnumbered[] = self::describe($case).' is case '.$driven.' of the sweep';
            }
        }

        $this->assertSame(DecisionTable::count(), $driven);
        $this->assertSame([], array_slice($misnumbered, 0, self::SHOWN), count($misnumbered).' cases out of place');
    }

    /**
     * 🛑 Every conjunct refuses somewhere in the table, so no axis has quietly
     * collapsed to a constant.
     *
     * And the four codes the table never produces are exactly those of the
     * inputs it holds constant: single-origin mode, a degraded binding, a stale
     * search index, and a public existence that would turn a refusal into a
     * challenge. The class note on {@see DecisionTable} names each and the
     * tests that own it.
     */
    public function test_every_conjunct_refuses_somewhere_in_the_table(): void
    {
        $seen = [];

        foreach (DecisionTable::cases() as $case) {
            $seen[$case['reason']->value] = true;
        }

        $absent = [];

        foreach (AccessReason::cases() as $reason) {
            if (! isset($seen[$reason->value])) {
                $absent[] = $reason->value;
            }
        }

        $heldConstant = [
            AccessReason::SingleOrigin->value,
            AccessReason::BindingDegraded->value,
            AccessReason::SearchGenerationStale->value,
            AccessReason::AuthenticationRequired->value,
        ];

        sort($absent);
        sort($heldConstant);

        $this->assertSame($heldConstant, $absent, 'the reasons the table never reaches');
    }

    /**
     * 🛑 §8.6.2: "`hidden` is not `private`." The `listed` axis changes no
     * authorisation answer.
     *
     * > "Version visibility MUST be modelled as **four independent axes** —
     * > `active`, `listed`, `published` and `visibility` — which MUST NOT be
     * > collapsed or derived from one another, with a test proving their
     * > independence."
     *
     * This is that proof on the authorisation side. A hidden version "serves by
     * direct URL and is absent from the flyout, sitemap, `llms.txt` and
     * search", so a decision that consulted `listed` would have collapsed two
     * of the four axes, and the symptom would be a 404 on a URL somebody was
     * deliberately given.
     *
     * 🛑 **And it can fail.** Until Phase 40 `requestFor()` dropped `listed`, so
     * both halves built the same request and this test compared each decision
     * with itself (C-07). The axis now reaches the request through the one
     * listing fact the kernel can see, a rule's `listed_override`, and the
     * first two assertions prove it does: a kernel that consulted it would
     * decide the hidden half differently, and the last assertion names where.
     * The comparison is between the kernel's own two answers, so it holds
     * whatever the table expected.
     */
    public function test_the_listed_axis_changes_no_decision(): void
    {
        $sweep = self::sweep();

        $this->assertSame([], array_slice($sweep['unwired'], 0, self::SHOWN), 'rules that do not carry the case\'s `listed`');
        $this->assertGreaterThan(0, $sweep['reached'], '🛑 `listed` must reach the request, or this test cannot fail (C-07)');
        $this->assertSame([], $sweep['listed_unpaired'], 'every case has its twin in the other half');
        $this->assertSame(
            [],
            array_slice($sweep['listed_changed'], 0, self::SHOWN),
            '🛑 §8.6.2: '.count($sweep['listed_changed']).' decisions changed with `listed` alone',
        );
    }

    /**
     * 🛑 The other half of the `listed` proof: a request has nowhere else to
     * carry it.
     *
     * {@see DecisionTable::requestFor()} wires `listed` through a rule's
     * `listed_override`, the one listing fact a policy holds. If
     * {@see AccessRequest} grew a parameter for `project_versions.listed`, the
     * kernel could consult it and the table would never set it, so the
     * constructor is read here.
     */
    public function test_a_request_cannot_carry_whether_a_version_is_listed(): void
    {
        $constructor = (new \ReflectionClass(AccessRequest::class))->getConstructor();

        $this->assertNotNull($constructor);

        foreach ($constructor->getParameters() as $parameter) {
            $this->assertDoesNotMatchRegularExpression(
                '/listed|hidden/i',
                $parameter->getName(),
                '🛑 §8.6.2: a listing fact reached the decision function; vary it in DecisionTable::requestFor()',
            );
        }
    }

    /**
     * 🛑 §8.12.21: every derived surface "MUST be generated from the
     * **authorised** view", and §12.3 makes the authorised view one function's
     * answer. So a download, a search result and an addons payload are the same
     * decision as the page while the search index is current.
     *
     * A second decision for a derived surface is how one of them ends up not
     * consulting a conjunct. The stale-index refusal is the one place the
     * surface matters, and the table holds the generations equal for that
     * reason. Like the `listed` test, this compares the kernel's own answers.
     */
    public function test_the_surface_changes_no_decision_while_the_index_is_current(): void
    {
        $sweep = self::sweep();

        $this->assertSame([], $sweep['surface_unpaired'], 'every case has a twin on each surface');
        $this->assertSame(
            [],
            array_slice($sweep['surface_changed'], 0, self::SHOWN),
            '🛑 §8.12.21: '.count($sweep['surface_changed']).' decisions changed with the surface alone',
        );
    }

    /**
     * The facts each axis value declares are true of the object built for it.
     *
     * The expectation is computed from the declarations while the kernel is
     * handed the objects, so a declaration that drifted from its object would
     * show in the matrix as a disagreement with no obvious cause. This says
     * which declaration it was.
     */
    public function test_each_axis_value_is_what_the_table_says_it_is(): void
    {
        foreach (DecisionTable::POLICIES as $name => $facts) {
            foreach (['active', 'hidden'] as $listed) {
                $policy = DecisionTable::policyFor($name, $listed);
                $where = $name.' policy ('.$listed.')';

                $this->assertSame($facts['row'], $policy->exists, $where.': whether a row exists');
                $this->assertSame($facts['empty'], $policy->isEmpty(), $where.': whether the row is empty');

                $rule = $policy->firstMatch(DecisionTable::VERSION, DecisionTable::LANGUAGE, DecisionTable::PATH, DecisionTable::NOW);
                $shadow = $policy->shadowMatch(DecisionTable::VERSION, DecisionTable::LANGUAGE, DecisionTable::PATH, DecisionTable::NOW);

                $this->assertSame($facts['decides'], $rule?->position, $where.': the deciding rule');
                $this->assertSame($facts['shadow'], $shadow?->position, $where.': the shadow rule');

                if ($rule === null) {
                    continue;
                }

                $this->assertSame($facts['allow'], $rule->allow, $where.': the effect');
                $this->assertSame($facts['names'], $rule->namesResourceExplicitly(), $where.': whether it names the resource');
                $this->assertSame($facts['cacheable'], $rule->publicCacheMode, $where.': public caching');

                if ($rule->allow) {
                    $declared = array_map(static fn (AccessLeaf $leaf): string => $leaf->value, $facts['leaves']);
                    $parsed = array_map(static fn (AccessLeaf $leaf): string => $leaf->value, $rule->requirement->leafKinds());

                    sort($declared);
                    sort($parsed);

                    $this->assertSame($declared, $parsed, $where.': the leaves that satisfy it');
                }
            }
        }

        foreach (DecisionTable::READERS as $name => $facts) {
            $reader = DecisionTable::readerFor($name);
            $where = $name.' reader';

            $this->assertSame($facts['level'], $reader->level, $where.': level');
            $this->assertSame($facts['leaves'], $reader->satisfiedLeaves, $where.': leaves');
            $this->assertSame($facts['presented'], $reader->credentialPresented, $where.': presented');
            $this->assertSame($facts['rejected'], $reader->credentialRejected, $where.': rejected');
            $this->assertSame($facts['break_glass'], $reader->breakGlassId !== null, $where.': break-glass');

            foreach (AccessLeaf::cases() as $leaf) {
                if (! $leaf->carriesScope()) {
                    continue;
                }

                $scope = $reader->scopeFor($leaf);
                $covers = $facts['covers'][$leaf->value] ?? null;

                if ($covers === null) {
                    $this->assertNull($scope, $where.': holds no '.$leaf->value.' scope');

                    continue;
                }

                $this->assertNotNull($scope, $where.': holds a '.$leaf->value.' scope');
                $this->assertSame(
                    $covers,
                    $scope->covers(DecisionTable::projectId(), DecisionTable::VERSION, DecisionTable::PATH),
                    $where.': whether its '.$leaf->value.' scope covers the page',
                );
            }
        }
    }

    /**
     * 🛑 §17's Phase 21 exit criterion: its 48 cases are cases of the table,
     * not a second table beside it.
     */
    public function test_the_phase_21_matrix_is_forty_eight_cases_of_the_table(): void
    {
        $phase21 = [];

        foreach (DecisionTable::phase21() as $case) {
            $phase21[$case['case']] = $case;

            $this->assertSame(
                [AccessLevel::Public->value, 'none', DecisionTable::INHERIT, DecisionTable::NO_COMPONENT],
                [$case['project'], $case['policy'], $case['mount'], $case['component']],
                'Phase 21: a public project, no policy, no mount override, no component',
            );
        }

        $this->assertCount(48, $phase21, '2 × 2 × 3 × 4, each numbered once');

        foreach (DecisionTable::cases() as $case) {
            if (isset($phase21[$case['case']])) {
                $this->assertSame($case, $phase21[$case['case']], 'case '.$case['case'].' differs from its row in the table');

                unset($phase21[$case['case']]);
            }
        }

        $this->assertSame([], array_keys($phase21), 'every Phase 21 case is a case of the table');
    }

    /**
     * A combination's number is its position in the table's order: the first
     * case is 1 and the last is the table's count. A value no axis has is
     * refused by name, never numbered as though it were the first.
     */
    public function test_a_case_is_numbered_by_its_position_and_an_unknown_value_is_refused(): void
    {
        $axes = DecisionTable::axes();

        $this->assertSame(1, DecisionTable::numberOf(
            $axes['project'][0], $axes['policy'][0], $axes['mount'][0], $axes['component'][0],
            $axes['version'][0], $axes['listed'][0], $axes['reader'][0], $axes['surface'][0],
        ));
        $this->assertSame(DecisionTable::count(), DecisionTable::numberOf(
            $axes['project'][count($axes['project']) - 1],
            $axes['policy'][count($axes['policy']) - 1],
            $axes['mount'][count($axes['mount']) - 1],
            $axes['component'][count($axes['component']) - 1],
            $axes['version'][count($axes['version']) - 1],
            $axes['listed'][count($axes['listed']) - 1],
            $axes['reader'][count($axes['reader']) - 1],
            $axes['surface'][count($axes['surface']) - 1],
        ));

        try {
            DecisionTable::numberOf(
                $axes['project'][0], $axes['policy'][0], $axes['mount'][0], $axes['component'][0],
                $axes['version'][0], $axes['listed'][0], 'no-such-reader', $axes['surface'][0],
            );
            $this->fail('a reader the table does not have was numbered');
        } catch (\InvalidArgumentException $refused) {
            $this->assertSame('no reader value in the table', $refused->getMessage());
        }
    }

    /**
     * 🛑 The exit criterion's own sentence: "A private version 404s
     * anonymously, 200s for a member."
     *
     * Named separately from the matrix because it is the sentence an operator
     * reads, and a test whose name is the requirement is the one that survives
     * a refactor.
     */
    public function test_a_private_version_404s_anonymously_and_200s_for_a_member(): void
    {
        $anonymous = EffectiveAccess::decide(DecisionTable::requestFor($this->phase21Case(AccessLevel::Members, 'anonymous')));
        $member = EffectiveAccess::decide(DecisionTable::requestFor($this->phase21Case(AccessLevel::Members, 'member')));

        $this->assertSame(404, $anonymous->status);
        $this->assertTrue($member->allowed);
        $this->assertSame(200, $member->status);
    }

    /**
     * 🛑 And the middle rung is real: an authenticated **non-member** is
     * refused a `members` version.
     *
     * Without this the matrix would pass against an implementation that had
     * only "signed in" and "not signed in", and §12.3's four-value lattice
     * would be three values and a label.
     */
    public function test_an_authenticated_non_member_is_refused_a_members_version(): void
    {
        $decision = EffectiveAccess::decide(DecisionTable::requestFor($this->phase21Case(AccessLevel::Members, 'non-member')));

        $this->assertFalse($decision->allowed);
        $this->assertSame(AccessReason::VersionVisibility, $decision->reason);
        $this->assertSame(404, $decision->status, '§8.12.23: 404 unless the project configured 403');
    }

    /** The rendered table names every axis value and has a row per Phase 21 case, so the guide cannot lag. */
    public function test_the_markdown_table_names_every_axis_and_every_phase_21_case(): void
    {
        $markdown = DecisionTable::toMarkdown();

        $this->assertStringContainsString('**'.number_format(DecisionTable::count()).'**', $markdown);

        /* The sentence that tells the reader what the case table holds, whole. */
        $this->assertStringContainsString(
            'The '.count(DecisionTable::phase21()).' cases below are a public project with no reader '
            .'policy, no mount override and no component. "private" means the version is at `members`.',
            $markdown,
        );

        foreach ([...DecisionTable::axes()['mount'], ...DecisionTable::axes()['component']] as $value) {
            $this->assertStringContainsString('`'.$value.'`', $markdown);
        }

        foreach (AccessSurface::cases() as $surface) {
            $this->assertStringContainsString('`'.$surface->value.'`', $markdown);
        }

        foreach ([...DecisionTable::POLICIES, ...DecisionTable::READERS] as $facts) {
            $this->assertStringContainsString($facts['means'], $markdown);
        }

        $rows = array_filter(
            explode("\n", $markdown),
            static fn (string $line): bool => preg_match('/^\| \d+ \| /', $line) === 1,
        );

        $this->assertCount(48, $rows);

        foreach (DecisionTable::phase21() as $case) {
            $this->assertStringContainsString('| '.$case['case'].' | ', $markdown, 'case '.$case['case']);
        }
    }

    /**
     * 🛑 The table in the operator guide is the one this file tests, line for
     * line.
     *
     * The guide says its tables "are generated from the same source the test
     * reads, so they cannot drift". That is only true if something compares
     * them: {@see DecisionTable::toMarkdown()} rendering correctly proves
     * nothing about a page that was pasted once and never re-rendered. So
     * every line it renders must appear on the page, as `ModeBehaviourTest`
     * holds §8.7.13's mode table to its README.
     */
    public function test_the_operator_guide_carries_the_generated_table(): void
    {
        $page = dirname(__DIR__, 3).'/docs/operator/docs/access.md';

        $this->assertFileExists($page);

        $contents = (string) file_get_contents($page);

        foreach (explode("\n", trim(DecisionTable::toMarkdown())) as $line) {
            $this->assertStringContainsString(
                $line,
                $contents,
                'docs/operator/docs/access.md carries DecisionTable::toMarkdown(); re-render it',
            );
        }
    }

    /**
     * 🛑 The table is as pure as the function it tests: no clock, no
     * configuration, no storage.
     *
     * A table that read the clock could not be exact, and one that read
     * configuration would assert whatever the machine running it was set to.
     * §8.1.5's flag is the one an {@see AccessRequest} would otherwise read for
     * itself, so the table has to pass it.
     */
    public function test_the_table_reads_no_clock_configuration_or_storage(): void
    {
        $file = (new \ReflectionClass(DecisionTable::class))->getFileName();

        $this->assertIsString($file);

        $code = '';

        foreach (token_get_all((string) file_get_contents($file)) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            $code .= is_array($token) ? $token[1] : $token;
        }

        foreach ([
            'time(', 'date(', 'hrtime(', 'Carbon', 'DateTime',
            'config(', 'Config::', 'env(', 'UnsafeMode',
            'DB::', 'Cache::', 'Redis::', 'Storage::', 'Http::', 'file_get_contents(', 'fopen(',
            'random_', 'rand(', 'app(', 'resolve(',
        ] as $needle) {
            $this->assertStringNotContainsString($needle, $code, '🛑 the decision table must stay pure: '.$needle);
        }

        $this->assertStringContainsString('publicOnly: false', $code, '§8.1.5\'s flag is passed, never read');
    }

    /**
     * Decide every case once, and record what each of the three tests reads.
     *
     * The two twin comparisons do not hold the table in memory. Within each
     * combination of the deciding axes the table runs `listed` outside reader
     * and surface, so a case meets its other-`listed` twin within 48 cases and
     * its other-surface twins within four; each pending answer is dropped the
     * moment its twins have all been seen. Whatever is still pending at the
     * end had no twin, which the tests report.
     *
     * @return Sweep
     */
    private static function sweep(): array
    {
        if (self::$sweep !== null) {
            return self::$sweep;
        }

        $surfaces = count(AccessSurface::cases());
        $driven = 0;
        $reached = 0;
        $wrong = [];
        $unwired = [];
        $listedPending = [];
        $listedChanged = [];
        $surfacePending = [];
        $surfaceChanged = [];

        foreach (DecisionTable::cases() as $case) {
            $driven++;
            $request = DecisionTable::requestFor($case);
            $decided = self::fingerprint(EffectiveAccess::decide($request));
            $expected = self::expectedFingerprint($case);

            if ($decided !== $expected) {
                $wrong[] = self::describe($case).': expected '.$expected.', decided '.$decided;
            }

            // `listed` has to reach the request for its comparison to mean anything.
            $hidden = $case['listed'] === 'hidden';

            foreach ($request->policy->rules as $rule) {
                if ($rule->listedOverride !== ($hidden ? false : null)) {
                    $unwired[] = self::describe($case).': rule '.$rule->position;
                }
            }

            if ($hidden && $request->policy->rules !== []) {
                $reached++;
            }

            $twin = implode('|', [
                $case['project'], $case['policy'], $case['mount'], $case['component'],
                $case['version'], $case['reader'], $case['surface']->value,
            ]);

            if (! isset($listedPending[$twin])) {
                $listedPending[$twin] = $decided;
            } else {
                if ($listedPending[$twin] !== $decided) {
                    $listedChanged[] = self::describe($case).': decided '.$decided
                        .' where the other half decided '.$listedPending[$twin];
                }

                unset($listedPending[$twin]);
            }

            $twin = implode('|', [
                $case['project'], $case['policy'], $case['mount'], $case['component'],
                $case['version'], $case['listed'], $case['reader'],
            ]);

            if (! isset($surfacePending[$twin])) {
                $surfacePending[$twin] = ['decided' => $decided, 'seen' => 1];
            } else {
                if ($surfacePending[$twin]['decided'] !== $decided) {
                    $surfaceChanged[] = self::describe($case).': decided '.$decided
                        .' where another surface decided '.$surfacePending[$twin]['decided'];
                }

                if (++$surfacePending[$twin]['seen'] === $surfaces) {
                    unset($surfacePending[$twin]);
                }
            }
        }

        return self::$sweep = [
            'driven' => $driven,
            'wrong' => $wrong,
            'unwired' => $unwired,
            'reached' => $reached,
            'listed_changed' => $listedChanged,
            'listed_unpaired' => array_map('strval', array_keys($listedPending)),
            'surface_changed' => $surfaceChanged,
            'surface_unpaired' => array_map('strval', array_keys($surfacePending)),
        ];
    }

    /** The decision, as one comparable line. */
    private static function fingerprint(AccessDecision $decision): string
    {
        return self::render(
            $decision->allowed,
            $decision->status,
            $decision->reason,
            $decision->required,
            $decision->established,
            $decision->satisfiedBy,
            $decision->rule?->position,
            $decision->shadowRule?->position,
            $decision->challenge,
            $decision->rulePubliclyCacheable,
        );
    }

    /**
     * The case's expectation, as the same line.
     *
     * @param  DecisionCase  $case
     */
    private static function expectedFingerprint(array $case): string
    {
        return self::render(
            $case['allowed'],
            $case['status'],
            $case['reason'],
            $case['required'],
            $case['established'],
            $case['satisfied_by'],
            $case['rule'],
            $case['shadow_rule'],
            $case['challenge'],
            $case['publicly_cacheable'],
        );
    }

    private static function render(
        bool $allowed,
        int $status,
        AccessReason $reason,
        AccessLevel $required,
        AccessLevel $established,
        ?AccessLeaf $satisfiedBy,
        ?int $rule,
        ?int $shadow,
        bool $challenge,
        bool $cacheable,
    ): string {
        return sprintf(
            '%s %d %s required=%s established=%s by=%s rule=%s shadow=%s challenge=%s cacheable=%s',
            $allowed ? 'allow' : 'deny',
            $status,
            $reason->value,
            $required->value,
            $established->value,
            $satisfiedBy->value ?? '-',
            $rule ?? '-',
            $shadow ?? '-',
            $challenge ? 'yes' : 'no',
            $cacheable ? 'yes' : 'no',
        );
    }

    /**
     * Where a case is, in words.
     *
     * @param  DecisionCase  $case
     */
    private static function describe(array $case): string
    {
        return sprintf(
            'case %d (project %s, policy %s, mount %s, component %s, version %s, %s, %s, %s)',
            $case['case'],
            $case['project'],
            $case['policy'],
            $case['mount'],
            $case['component'],
            $case['version'],
            $case['listed'],
            $case['reader'],
            $case['surface']->value,
        );
    }

    /**
     * The Phase 21 case for a version and a reader, on the proxy and listed.
     *
     * @return DecisionCase
     */
    private function phase21Case(AccessLevel $version, string $reader): array
    {
        foreach (DecisionTable::phase21() as $case) {
            if ($case['version'] === $version->value
                && $case['reader'] === $reader
                && $case['surface'] === AccessSurface::Proxy
                && $case['listed'] === 'active') {
                return $case;
            }
        }

        $this->fail('no Phase 21 case for a '.$version->value.' version and the '.$reader.' reader');
    }
}
