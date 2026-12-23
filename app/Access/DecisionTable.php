<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Access;

use App\Auth\AccessLevel;

/**
 * 🛑 §12.3's "**generated exhaustive decision table**".
 *
 * Every combination of the inputs §12.3's conjunction reads, each one driven
 * through the real {@see EffectiveAccess} by `tests/Unit/Access/DecisionTableTest`
 * and checked against an expectation stated here:
 *
 * | Axis | Values | What it is |
 * |---|---|---|
 * | project visibility | the four levels | conjunct 1, §8.2.10 |
 * | reader policy | {@see self::POLICIES}, eleven | conjunct 2, §8.12.6 |
 * | mount exposure | `inherit` and the four levels | conjunct 4, §8.10.1 |
 * | component ceiling | none and the four levels | conjunct 5, §8.7.7 |
 * | version visibility | the four levels | conjunct 3, §8.6.2 |
 * | listed | active, hidden | §8.6.2: must change nothing |
 * | reader | {@see self::READERS}, thirteen, each with its share or bearer scope | conjunct 6 |
 * | surface | §8.12.21's four | must change nothing while the index is current |
 *
 * 4 × 11 × 5 × 5 × 4 × 2 × 13 × 4 = **457,600** cases. That is the full product,
 * not a pairwise or covering sample, so "exhaustive" means every combination
 * of every value and not merely every pair. A fifth level or surface changes
 * the count and the test pins the count, so whoever adds one has to state the
 * new expectations; a sixth leaf kind fails the test until a reader holds it
 * and a policy accepts it.
 *
 * 🛑 **Why the product and not one axis.** §17's Phase 21 exit criterion asks
 * for 48 cases that vary only the version, with the project public, the policy
 * absent, the mount at `inherit` and the component at none. Those cases are
 * inside this table (C-07), but the failures §12.3 exists to prevent live in the
 * interactions: S1-01 was a share link, no policy row and an `authenticated`
 * column together, and no single axis shows it.
 *
 * ## Held constant, each for a stated reason
 *
 * Five inputs of {@see AccessRequest} are fixed rather than varied, because
 * none of them is a conjunct. Each is decided before §12.3's conjunction
 * begins, or applied to its answer after it ends, the same way whichever
 * conjunct refused, and each has its own tests:
 *
 * - `publicOnly` is false. §8.1.5's single-origin mode re-decides a request
 *   as the public's, which is this table again with one reader; it is
 *   `tests/Feature/Unsafe/SingleOriginModeTest`'s.
 * - `bindingDegraded` is false. §8.12.19's 503 answers before the lattice is
 *   read: `EffectiveAccessTest::test_a_degraded_binding_denies_with_503_and_never_falls_back()`.
 * - The two generations are equal. §8.12.21's stale index refuses search
 *   before the lattice too:
 *   `EffectiveAccessTest::test_search_is_disabled_while_its_generation_lags()`.
 *   This is why the surface axis must change nothing here.
 * - `denyStatus` is 404 and `existencePublic` false. §8.12.23's status rules
 *   apply to a refusal after it is made. The rejected-credential reader
 *   exercises the 401 against every refusal in the table, and
 *   `EffectiveAccessTest::test_deny_status_403_is_for_authenticated_principals_only()`
 *   and `::test_a_401_is_permitted_in_exactly_two_cases()` own the rest.
 *
 * The clock, the language and the path are fixed as well. They decide which
 * rule *matches*, which is {@see PolicyRule::matches()}'s concern and
 * `EffectiveAccessTest`'s (`::test_a_rule_outside_its_window_does_not_match()`,
 * `::test_a_path_rule_matches_on_a_segment_boundary()`). The policy axis
 * already holds one policy per outcome of matching.
 *
 * ## The expectation is not a second copy of the kernel
 *
 * 🛑 {@see self::requestFor()} drives the **production** function with
 * production value objects. {@see self::expected()} states what §12.3,
 * §8.12.23 and §9.3.2 require, from facts declared beside each axis value
 * ({@see self::POLICIES}, {@see self::READERS}) rather than read back from the
 * objects the kernel receives: it never asks a {@see Requirement}, a
 * {@see ReaderContext} or a {@see CredentialScope} anything. It is shaped
 * differently too: every conjunct is evaluated and the first refusal in
 * §12.3's order is the reason, where the kernel returns at the first. Two
 * copies of one algorithm would agree about their shared mistake; this is a
 * statement of the rules, checked against an implementation of them.
 *
 * 🛑 **Pure**, like the function it tests: no database, no cache store, no
 * clock, no configuration. `now` and `publicOnly` are passed, never read, and
 * the test reads this file's code to keep it so.
 *
 * The same class renders the operator guide's table ({@see self::toMarkdown()}),
 * so the page and the suite cannot disagree: a matrix restated in prose drifts
 * from the code, as §8.7.13's mode matrix did.
 *
 * @phpstan-type DecisionCase array{
 *     case: int,
 *     project: string,
 *     policy: string,
 *     mount: string,
 *     component: string,
 *     version: string,
 *     listed: string,
 *     reader: string,
 *     surface: AccessSurface,
 *     allowed: bool,
 *     status: int,
 *     reason: AccessReason,
 *     required: AccessLevel,
 *     established: AccessLevel,
 *     satisfied_by: AccessLeaf|null,
 *     rule: int|null,
 *     shadow_rule: int|null,
 *     challenge: bool,
 *     publicly_cacheable: bool,
 * }
 * @phpstan-type DecisionAxes array{
 *     project: list<string>,
 *     policy: list<string>,
 *     mount: list<string>,
 *     component: list<string>,
 *     version: list<string>,
 *     listed: list<string>,
 *     reader: list<string>,
 *     surface: list<AccessSurface>,
 * }
 * @phpstan-type Expectation array{
 *     allowed: bool,
 *     status: int,
 *     reason: AccessReason,
 *     required: AccessLevel,
 *     established: AccessLevel,
 *     satisfied_by: AccessLeaf|null,
 *     rule: int|null,
 *     shadow_rule: int|null,
 *     challenge: bool,
 *     publicly_cacheable: bool,
 * }
 */
final class DecisionTable
{
    /** The mount exposure that takes the project's value (§12.3). */
    public const string INHERIT = 'inherit';

    /** The component ceiling of a path no component answers (§8.7.7, B-02). */
    public const string NO_COMPONENT = 'none';

    /** The version every request names, and the one the `named` policy names. */
    public const string VERSION = 'v2';

    /** The language every request names. */
    public const string LANGUAGE = 'en';

    /** The page every request asks for: inside a scope of `/guide`, outside one of `/api`. */
    public const string PATH = '/guide/intro.html';

    /** The clock, passed rather than read (§12.3: the function is pure). */
    public const int NOW = 1_760_000_000;

    /**
     * The reader policies: one per outcome of §12.3's second conjunct.
     *
     * Each states the facts the expectation reads: whether a policy row
     * exists and whether it is empty (§8.12.19), the position of the rule that
     * decides this table's request (null when none does), that rule's effect,
     * the leaves any one of which satisfies it, whether it names the resource
     * by version or path (which lets an allow an identity satisfied establish
     * §12.3's `restricted`),
     * whether it permits public caching (§9.3.2), and the shadow rule that
     * would have matched.
     *
     * `deny` and `public` each put a path rule in front of the deciding one,
     * so first-match-wins is exercised in both directions: a later allow does
     * not rescue a deny, and a rule whose path does not match does not decide.
     * `identity` puts a shadow deny in front, which must be recorded and never
     * enforced.
     *
     * `public-named` and `network-named` name the version and are met by
     * somebody who proved nothing, so they must open no more than the wildcard
     * form does (RM-427). `nested` is met by either of two branches, given in
     * `branches`, so a leaf held in the branch that failed must not be credited
     * (RM-431). Where `branches` is absent, each leaf is a branch of its own.
     *
     * @var array<string, array{means: string, row: bool, empty: bool, decides: int|null, allow: bool, leaves: list<AccessLeaf>, names: bool, cacheable: bool, shadow: int|null, branches?: list<list<AccessLeaf>>}>
     */
    public const array POLICIES = [
        'none' => [
            'means' => 'no policy row',
            'row' => false, 'empty' => false, 'decides' => null, 'allow' => false,
            'leaves' => [], 'names' => false, 'cacheable' => false, 'shadow' => null,
        ],
        'empty' => [
            'means' => 'a policy row with no rules',
            'row' => true, 'empty' => true, 'decides' => null, 'allow' => false,
            'leaves' => [], 'names' => false, 'cacheable' => false, 'shadow' => null,
        ],
        'unmatched' => [
            'means' => 'no rule matches',
            'row' => true, 'empty' => false, 'decides' => null, 'allow' => false,
            'leaves' => [], 'names' => false, 'cacheable' => false, 'shadow' => null,
        ],
        'deny' => [
            'means' => 'the first match denies',
            'row' => true, 'empty' => false, 'decides' => 1, 'allow' => false,
            'leaves' => [], 'names' => true, 'cacheable' => false, 'shadow' => null,
        ],
        'public' => [
            'means' => 'the first match allows `{public}`',
            'row' => true, 'empty' => false, 'decides' => 2, 'allow' => true,
            'leaves' => [AccessLeaf::Public], 'names' => false, 'cacheable' => true, 'shadow' => null,
        ],
        'identity' => [
            'means' => 'the first match allows any identity',
            'row' => true, 'empty' => false, 'decides' => 2, 'allow' => true,
            'leaves' => [AccessLeaf::Binding, AccessLeaf::Share, AccessLeaf::Bearer], 'names' => false,
            'cacheable' => false, 'shadow' => 1,
        ],
        'named' => [
            'means' => 'an identity rule naming the version',
            'row' => true, 'empty' => false, 'decides' => 1, 'allow' => true,
            'leaves' => [AccessLeaf::Binding, AccessLeaf::Share, AccessLeaf::Bearer], 'names' => true,
            'cacheable' => false, 'shadow' => null,
        ],
        'network' => [
            'means' => 'a network-only rule allowing `{gate}`',
            'row' => true, 'empty' => false, 'decides' => 1, 'allow' => true,
            'leaves' => [AccessLeaf::Gate], 'names' => false, 'cacheable' => false, 'shadow' => null,
        ],
        'public-named' => [
            'means' => 'a `{public}` rule naming the version',
            'row' => true, 'empty' => false, 'decides' => 1, 'allow' => true,
            'leaves' => [AccessLeaf::Public], 'names' => true, 'cacheable' => true, 'shadow' => null,
        ],
        'network-named' => [
            'means' => 'a network-only `{gate}` rule naming the version',
            'row' => true, 'empty' => false, 'decides' => 1, 'allow' => true,
            'leaves' => [AccessLeaf::Gate], 'names' => true, 'cacheable' => false, 'shadow' => null,
        ],
        'nested' => [
            'means' => 'signed in on the network, or a share link',
            'row' => true, 'empty' => false, 'decides' => 1, 'allow' => true,
            'leaves' => [AccessLeaf::Binding, AccessLeaf::Gate, AccessLeaf::Share], 'names' => false,
            'cacheable' => false, 'shadow' => null,
            'branches' => [[AccessLeaf::Binding, AccessLeaf::Gate], [AccessLeaf::Share]],
        ],
    ];

    /**
     * The readers, with what each holds.
     *
     * `unscoped` is the level the reader keeps with every share link and
     * bearer token taken away, which is what S1-01's check asks of a reader
     * the lattice admitted with no rule. `covers` says, for each scoped leaf
     * the reader holds, whether that leaf's own scope covers this table's
     * request. The scope axis is enumerated with the reader axis rather than
     * crossed with it, because a scope exists only on a reader who holds a
     * share link or a bearer token.
     *
     * Two readers test §12.3's conditional. `member-with-share` is a member
     * whose link does not cover the page, who must not be narrowed to it.
     * `share-and-bearer` holds two scoped credentials, only one of which
     * covers the page, so each leaf must be judged on its own
     * scope.
     *
     * @var array<string, array{means: string, level: AccessLevel, leaves: list<AccessLeaf>, unscoped: AccessLevel, covers: array<string, bool>, presented: bool, rejected: bool, break_glass: bool}>
     */
    public const array READERS = [
        'anonymous' => [
            'means' => 'no credential',
            'level' => AccessLevel::Public, 'leaves' => [AccessLeaf::Public], 'unscoped' => AccessLevel::Public,
            'covers' => [], 'presented' => false, 'rejected' => false, 'break_glass' => false,
        ],
        'allowlisted' => [
            'means' => 'an IP allowlist match and nothing else',
            'level' => AccessLevel::Public, 'leaves' => [AccessLeaf::Public, AccessLeaf::Gate], 'unscoped' => AccessLevel::Public,
            // §8.12.23: an address is not a credential.
            'covers' => [], 'presented' => false, 'rejected' => false, 'break_glass' => false,
        ],
        'non-member' => [
            'means' => 'signed in, with no role here',
            'level' => AccessLevel::Authenticated, 'leaves' => [AccessLeaf::Public, AccessLeaf::Binding], 'unscoped' => AccessLevel::Authenticated,
            'covers' => [], 'presented' => true, 'rejected' => false, 'break_glass' => false,
        ],
        'member' => [
            'means' => 'signed in, with a role here',
            'level' => AccessLevel::Members, 'leaves' => [AccessLeaf::Public, AccessLeaf::Binding], 'unscoped' => AccessLevel::Members,
            'covers' => [], 'presented' => true, 'rejected' => false, 'break_glass' => false,
        ],
        'on-site' => [
            'means' => 'signed in, with no role here, from an allowlisted address',
            'level' => AccessLevel::Authenticated, 'leaves' => [AccessLeaf::Public, AccessLeaf::Binding, AccessLeaf::Gate], 'unscoped' => AccessLevel::Authenticated,
            'covers' => [], 'presented' => true, 'rejected' => false, 'break_glass' => false,
        ],
        'share-in-scope' => [
            'means' => 'a share link whose scope covers the page',
            'level' => AccessLevel::Authenticated, 'leaves' => [AccessLeaf::Public, AccessLeaf::Share], 'unscoped' => AccessLevel::Public,
            'covers' => ['share' => true], 'presented' => true, 'rejected' => false, 'break_glass' => false,
        ],
        'share-out-of-scope' => [
            'means' => 'a share link whose scope does not cover the page',
            'level' => AccessLevel::Authenticated, 'leaves' => [AccessLeaf::Public, AccessLeaf::Share], 'unscoped' => AccessLevel::Public,
            'covers' => ['share' => false], 'presented' => true, 'rejected' => false, 'break_glass' => false,
        ],
        'bearer-in-scope' => [
            'means' => 'a reader token whose scope covers the page',
            'level' => AccessLevel::Authenticated, 'leaves' => [AccessLeaf::Public, AccessLeaf::Bearer], 'unscoped' => AccessLevel::Public,
            'covers' => ['bearer' => true], 'presented' => true, 'rejected' => false, 'break_glass' => false,
        ],
        'bearer-out-of-scope' => [
            'means' => 'a reader token whose scope does not cover the page',
            'level' => AccessLevel::Authenticated, 'leaves' => [AccessLeaf::Public, AccessLeaf::Bearer], 'unscoped' => AccessLevel::Public,
            'covers' => ['bearer' => false], 'presented' => true, 'rejected' => false, 'break_glass' => false,
        ],
        'member-with-share' => [
            'means' => 'a member holding a share link that does not cover the page',
            'level' => AccessLevel::Members, 'leaves' => [AccessLeaf::Public, AccessLeaf::Binding, AccessLeaf::Share], 'unscoped' => AccessLevel::Members,
            'covers' => ['share' => false], 'presented' => true, 'rejected' => false, 'break_glass' => false,
        ],
        'share-and-bearer' => [
            'means' => 'a share link that does not cover the page and a reader token that does',
            'level' => AccessLevel::Authenticated, 'leaves' => [AccessLeaf::Public, AccessLeaf::Share, AccessLeaf::Bearer], 'unscoped' => AccessLevel::Public,
            'covers' => ['share' => false, 'bearer' => true], 'presented' => true, 'rejected' => false, 'break_glass' => false,
        ],
        'rejected' => [
            'means' => 'an expired or revoked credential',
            'level' => AccessLevel::Public, 'leaves' => [AccessLeaf::Public], 'unscoped' => AccessLevel::Public,
            'covers' => [], 'presented' => true, 'rejected' => true, 'break_glass' => false,
        ],
        'break-glass' => [
            'means' => 'a signed-in operator with an open break-glass window',
            'level' => AccessLevel::Authenticated, 'leaves' => [AccessLeaf::Public, AccessLeaf::Binding], 'unscoped' => AccessLevel::Authenticated,
            'covers' => [], 'presented' => true, 'rejected' => false, 'break_glass' => true,
        ],
    ];

    /**
     * Built once per axis value, and memoised rather than rebuilt: each is
     * immutable and a function of its key alone, so the memo changes how often
     * a policy's requirement trees are parsed and never what a case decides.
     * Parsing them for each of 457,600 requests would be most of the table's
     * running time.
     *
     * @var array<string, ReaderPolicy>
     */
    private static array $policies = [];

    /** @var array<string, ReaderContext> */
    private static array $readers = [];

    /**
     * Every axis's values, in the order {@see self::cases()} enumerates them.
     *
     * @return DecisionAxes
     */
    public static function axes(): array
    {
        $levels = array_map(static fn (AccessLevel $level): string => $level->value, AccessLevel::cases());

        return [
            'project' => $levels,
            'policy' => array_keys(self::POLICIES),
            'mount' => [self::INHERIT, ...$levels],
            'component' => [self::NO_COMPONENT, ...$levels],
            'version' => $levels,
            'listed' => ['active', 'hidden'],
            'reader' => array_keys(self::READERS),
            'surface' => AccessSurface::cases(),
        ];
    }

    /** How many cases there are: the product of the axes, computed rather than counted. */
    public static function count(): int
    {
        $count = 1;

        foreach (self::axes() as $values) {
            $count *= count($values);
        }

        return $count;
    }

    /**
     * Every case, numbered from 1 in a stable order.
     *
     * A generator rather than a list, because 457,600 rows held at once would
     * cost far more memory than any test needs.
     *
     * The expectation is computed once per combination of the six axes that
     * decide, and shared by its eight `listed` × surface rows. That is the
     * claim those two axes make, that they change nothing, stated by
     * construction; the test checks each of the eight against it.
     *
     * @return \Generator<int, DecisionCase, mixed, void>
     */
    public static function cases(): \Generator
    {
        $axes = self::axes();
        $number = 0;

        foreach ($axes['project'] as $project) {
            foreach ($axes['policy'] as $policy) {
                foreach ($axes['mount'] as $mount) {
                    foreach ($axes['component'] as $component) {
                        foreach ($axes['version'] as $version) {
                            $expected = [];

                            foreach ($axes['reader'] as $reader) {
                                $expected[$reader] = self::expected($project, $policy, $mount, $component, $version, $reader);
                            }

                            foreach ($axes['listed'] as $listed) {
                                foreach ($axes['reader'] as $reader) {
                                    foreach ($axes['surface'] as $surface) {
                                        yield self::build(++$number, $project, $policy, $mount, $component, $version, $listed, $reader, $surface, $expected[$reader]);
                                    }
                                }
                            }
                        }
                    }
                }
            }
        }
    }

    /**
     * 🛑 §17's Phase 21 exit criterion, inside the full table.
     *
     * > "The full matrix — `{public, private} × {active, hidden} × {member,
     * > non-member, anonymous} × {proxy, download, search, addons}` — asserted at
     * > 100%."
     *
     * The 48 cases of a public project with no policy row, no mount override
     * and no component, read by the three readers that criterion names.
     * "Private" is `members`: §8.6.2 is explicit that "`hidden` is not
     * `private`", the lattice has no level called private, and `members` is
     * the level that tells "signed in" from "signed in *here*". With
     * `authenticated` the non-member would be allowed and the lattice's middle
     * rung never tested. Numbered as in {@see self::cases()}.
     *
     * @return list<DecisionCase>
     */
    public static function phase21(): array
    {
        $axes = self::axes();
        $cases = [];

        foreach ([AccessLevel::Public->value, AccessLevel::Members->value] as $version) {
            foreach ($axes['listed'] as $listed) {
                foreach (['anonymous', 'non-member', 'member'] as $reader) {
                    foreach ($axes['surface'] as $surface) {
                        $cases[] = self::build(
                            self::numberOf(AccessLevel::Public->value, 'none', self::INHERIT, self::NO_COMPONENT, $version, $listed, $reader, $surface),
                            AccessLevel::Public->value,
                            'none',
                            self::INHERIT,
                            self::NO_COMPONENT,
                            $version,
                            $listed,
                            $reader,
                            $surface,
                            self::expected(AccessLevel::Public->value, 'none', self::INHERIT, self::NO_COMPONENT, $version, $reader),
                        );
                    }
                }
            }
        }

        return $cases;
    }

    /**
     * The {@see AccessRequest} for one case, built from the real types.
     *
     * 🛑 `listed` is wired through the one input that carries a listing fact
     * to the kernel: a rule's `listed_override`. `project_versions.listed` is
     * not a parameter of the request at all, so in the `hidden` half every
     * rule of the policy hides the version, and a kernel that consulted it
     * would answer differently there. Wired any other way, the axis would reach
     * nothing, and the test that it changes nothing could not fail (C-07).
     *
     * @param  DecisionCase  $case
     *
     * @throws \InvalidArgumentException for an axis value the table does not have
     */
    public static function requestFor(array $case): AccessRequest
    {
        return new AccessRequest(
            projectId: self::projectId(),
            projectVisibility: AccessLevel::from($case['project']),
            versionVisibility: AccessLevel::from($case['version']),
            mountExposure: $case['mount'],
            policy: self::policyFor($case['policy'], $case['listed']),
            reader: self::readerFor($case['reader']),
            versionSlug: self::VERSION,
            componentCeiling: $case['component'] === self::NO_COMPONENT
                ? ComponentCeiling::none()
                : ComponentCeiling::of(AccessLevel::from($case['component'])),
            language: self::LANGUAGE,
            path: self::PATH,
            surface: $case['surface'],
            now: self::NOW,
            // §8.1.5's flag is configuration. Passed, so the table never reads it.
            publicOnly: false,
        );
    }

    /**
     * The policy for one axis value, with every rule hiding the version in the
     * `hidden` half.
     *
     * @throws \InvalidArgumentException for a policy the table does not have
     */
    public static function policyFor(string $policy, string $listed): ReaderPolicy
    {
        return self::$policies[$policy.'|'.$listed] ??= self::buildPolicy($policy, $listed === 'hidden' ? false : null);
    }

    /**
     * The reader context for one axis value.
     *
     * The three readers §17's Phases 21 and 22 name come from the production
     * factories, so a change to what a factory builds is a change this table
     * sees. The rest are built as `ProviderOutcome::toReaderContext()` builds
     * them: an identity-bearing leaf raises a reader to `authenticated`, a
     * `{gate}` does not, a session is a presented credential, and every scope
     * belongs to one leaf.
     *
     * @throws \InvalidArgumentException for a reader the table does not have
     */
    public static function readerFor(string $reader): ReaderContext
    {
        return self::$readers[$reader] ??= self::buildReader($reader);
    }

    /** The project every request names: raw 16 bytes, as the kernel takes it. */
    public static function projectId(): string
    {
        return str_repeat("\x11", 16);
    }

    /**
     * The table as Markdown, for the operator guide.
     *
     * 🛑 Rendered from the same axes and the same expectations the test
     * drives, so the published table is the tested one. The axes are listed
     * in full and the rows are {@see self::phase21()}'s, because 457,600 rows
     * would be a table nobody reads.
     */
    public static function toMarkdown(): string
    {
        $axes = self::axes();
        $code = static fn (string $value): string => '`'.$value.'`';
        $levels = implode(', ', array_map($code, $axes['version']));

        $lines = [
            'The suite drives **'.number_format(self::count()).'** cases through the decision function: '
                .'every combination of these eight axes.',
            '',
            '| Axis | Values |',
            '|---|---|',
            '| project visibility | '.$levels.' |',
            '| reader policy | '.implode('; ', array_column(self::POLICIES, 'means')).' |',
            '| mount exposure | '.implode(', ', array_map($code, $axes['mount'])).' |',
            '| component ceiling | '.implode(', ', array_map($code, $axes['component'])).' |',
            '| version visibility | '.$levels.' |',
            '| listed | '.implode(', ', $axes['listed']).' |',
            '| reader | '.implode('; ', array_column(self::READERS, 'means')).' |',
            '| surface | '.implode(', ', array_map(static fn (AccessSurface $surface): string => '`'.$surface->value.'`', $axes['surface'])).' |',
            '',
            'The '.count(self::phase21()).' cases below are a public project '
                .'with no reader policy, no mount override and no component. "private" means the version is at `members`.',
            '',
            '| # | version | listed | reader | surface | result | status | publicly cacheable | rule | reason |',
            '|---|---|---|---|---|---|---|---|---|---|',
        ];

        foreach (self::phase21() as $case) {
            $lines[] = sprintf(
                '| %d | %s | %s | %s | `%s` | **%s** | `%d` | %s | %s | `%s` |',
                $case['case'],
                $case['version'] === AccessLevel::Members->value ? 'private' : $case['version'],
                $case['listed'],
                $case['reader'],
                $case['surface']->value,
                $case['allowed'] ? 'allow' : 'deny',
                $case['status'],
                $case['publicly_cacheable'] ? 'yes' : 'no',
                $case['rule'] === null ? '—' : (string) $case['rule'],
                $case['reason']->value,
            );
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * What §12.3, §8.12.23 and §9.3.2 require for one combination of the six
     * axes that decide.
     *
     * 🛑 `listed` and `surface` are not parameters, and their absence is an
     * assertion rather than an omission. `listed` must not affect an
     * authorisation decision (§8.6.2: "`hidden` is not `private`"), and with
     * the generations equal the four surfaces must agree (§8.12.21 makes the
     * surface an input to one decision, not a second decision).
     *
     * @return Expectation
     *
     * @throws \InvalidArgumentException for an axis value the table does not have
     */
    private static function expected(string $project, string $policy, string $mount, string $component, string $version, string $reader): array
    {
        $holds = self::READERS[$reader] ?? throw new \InvalidArgumentException('no reader '.$reader);
        $rules = self::POLICIES[$policy] ?? throw new \InvalidArgumentException('no policy '.$policy);

        $projectLevel = AccessLevel::from($project);
        $versionLevel = AccessLevel::from($version);
        // §12.3: `inherit` means "take the project's value", resolved before the comparison.
        $mountLevel = $mount === self::INHERIT ? $projectLevel : AccessLevel::from($mount);
        $componentLevel = $component === self::NO_COMPONENT ? null : AccessLevel::from($component);

        // §8.12.8: on an ordered scale the intersection of demands is the strongest of them.
        $required = self::strongest([$projectLevel, $versionLevel, $mountLevel, $componentLevel ?? AccessLevel::Public]);

        /*
         * §8.12.6: the first match decides. A branch is met when the reader
         * holds every leaf in it, and conjunct 6 lets a share link or a bearer
         * token count only where its own scope covers the page. The leaf
         * credited is the strongest in the branches that are met. Where the
         * scope alone stands in the way, the leaf is the one that would have
         * been credited, and the refusal is the scope's.
         */
        $met = [];
        $metButForScope = [];

        foreach ($rules['allow'] ? $rules['branches'] ?? array_map(static fn (AccessLeaf $leaf): array => [$leaf], $rules['leaves']) : [] as $branch) {
            $held = array_filter($branch, static fn (AccessLeaf $leaf): bool => $leaf === AccessLeaf::Public || in_array($leaf, $holds['leaves'], true));

            if (count($held) !== count($branch)) {
                continue;
            }

            $metButForScope = [...$metButForScope, ...$branch];

            if (array_filter($branch, static fn (AccessLeaf $leaf): bool => $leaf->carriesScope() && ! ($holds['covers'][$leaf->value] ?? false)) === []) {
                $met = [...$met, ...$branch];
            }
        }

        $scopeRefuses = $met === [] && $metButForScope !== [];
        $ruleLeaf = self::strongestHeld($scopeRefuses ? $metButForScope : $met, $holds['leaves']);

        // §12.3's `restricted`: only an allow rule naming the resource, met by a reader who proved an identity, establishes it.
        $established = $rules['names'] && in_array($ruleLeaf, [AccessLeaf::Binding, AccessLeaf::Share, AccessLeaf::Bearer], true)
            ? AccessLevel::Restricted
            : $holds['level'];

        /*
         * §8.12.20: the override admits after the rule match, so the decision
         * names the rule it overrode, and before the conjunction, which is what
         * it overrides. It confers `restricted`, credits no leaf and is never
         * publicly cacheable (§9.3.2).
         */
        if ($holds['break_glass']) {
            return [
                'allowed' => true,
                'status' => 200,
                'reason' => AccessReason::BreakGlass,
                'required' => $required,
                'established' => AccessLevel::Restricted,
                'satisfied_by' => null,
                'rule' => $rules['decides'],
                'shadow_rule' => $rules['shadow'],
                'challenge' => false,
                'publicly_cacheable' => false,
            ];
        }

        // §12.3's conjunction. Every conjunct is evaluated; the first refusal in order is the reason.
        $refusals = [];

        if (! $projectLevel->permittedBy($established)) {
            $refusals[] = AccessReason::ProjectVisibility;
        }

        /*
         * Conjunct 2 has nothing to consult without a policy row: no row, no
         * rule. §8.12.6's default deny belongs to a row, and a row with no
         * rules is §8.12.19's own refusal.
         */
        if ($rules['row']) {
            if ($rules['empty']) {
                $refusals[] = AccessReason::PolicyEmpty;
            } elseif ($rules['decides'] === null) {
                $refusals[] = AccessReason::PolicyDefaultDeny;
            } elseif (! $rules['allow']) {
                $refusals[] = AccessReason::RuleDenied;
            } elseif ($ruleLeaf === null) {
                $refusals[] = AccessReason::RequirementUnsatisfied;
            }
        }

        if (! $versionLevel->permittedBy($established)) {
            $refusals[] = AccessReason::VersionVisibility;
        }

        if (! $mountLevel->permittedBy($established)) {
            $refusals[] = AccessReason::MountExposure;
        }

        if ($componentLevel !== null && ! $componentLevel->permittedBy($established)) {
            $refusals[] = AccessReason::ComponentMinAccess;
        }

        /*
         * Conjunct 6: "share/bearer scope covers (project, version, path) if
         * that was the satisfying leaf". Only a share link or a bearer token
         * has a scope, and a scoped leaf is the satisfying one in two ways.
         *
         * Under a policy, the leaf the rule credits. With no policy row no
         * rule names a leaf, so the one credited is the strongest the reader
         * holds.
         */
        $satisfiedBy = $rules['row'] ? $ruleLeaf : self::strongestHeld(AccessLeaf::strongestFirst(), $holds['leaves']);

        if ($scopeRefuses) {
            $refusals[] = AccessReason::ScopeMismatch;
        } elseif (($ruleLeaf !== null || ! $rules['row'])
            && ! ($ruleLeaf !== null && $ruleLeaf->carriesScope())
            && ! ($rules['names'] && $established === AccessLevel::Restricted)
            && ! $required->permittedBy($holds['unscoped'])) {
            /*
             * 🛑 And wherever nothing scoped was credited — no policy row, or a
             * rule satisfied by `{public}` or `{gate}` — but the lattice
             * admitted the reader only because a share link or a bearer token
             * raised their level. Then that credential is what admitted them,
             * and one whose own scope covers the request must exist: S1-01
             * without a policy, P40-F31 with one. Not where a rule naming the
             * resource established the level: that is the rule's, not the
             * reader's.
             */
            $covering = null;

            foreach (AccessLeaf::strongestFirst() as $leaf) {
                if ($holds['covers'][$leaf->value] ?? false) {
                    $covering = $leaf;

                    break;
                }
            }

            if ($covering === null) {
                $refusals[] = AccessReason::ScopeMismatch;
            }

            $satisfiedBy = $covering;
        }

        if ($refusals === []) {
            return [
                'allowed' => true,
                'status' => 200,
                'reason' => AccessReason::Allowed,
                'required' => $required,
                'established' => $established,
                'satisfied_by' => $satisfiedBy,
                'rule' => $rules['decides'],
                'shadow_rule' => $rules['shadow'],
                'challenge' => false,
                /*
                 * §9.3.2: public only when the resource demands nothing and the
                 * admitting rule permits it. With no policy row nothing forbids
                 * it, which is how a public project with no policy keeps
                 * its edge caching.
                 */
                'publicly_cacheable' => $required === AccessLevel::Public && (! $rules['row'] || $rules['cacheable']),
            ];
        }

        /*
         * §8.12.23: a credential that was presented and rejected is answered
         * 401, naming the credential rather than the conjunct. Every other
         * refusal gets the deny status, which this table holds at 404, and no
         * challenge, because existence is held private.
         */
        return [
            'allowed' => false,
            'status' => $holds['rejected'] ? 401 : 404,
            'reason' => $holds['rejected'] ? AccessReason::CredentialRejected : $refusals[0],
            'required' => $required,
            'established' => $established,
            'satisfied_by' => null,
            'rule' => $rules['decides'],
            'shadow_rule' => $rules['shadow'],
            'challenge' => $holds['rejected'],
            'publicly_cacheable' => false,
        ];
    }

    /**
     * One row: the case's number, its axes and its expectation.
     *
     * @param  Expectation  $expected
     * @return DecisionCase
     */
    private static function build(
        int $number,
        string $project,
        string $policy,
        string $mount,
        string $component,
        string $version,
        string $listed,
        string $reader,
        AccessSurface $surface,
        array $expected,
    ): array {
        return [
            'case' => $number,
            'project' => $project,
            'policy' => $policy,
            'mount' => $mount,
            'component' => $component,
            'version' => $version,
            'listed' => $listed,
            'reader' => $reader,
            'surface' => $surface,
            ...$expected,
        ];
    }

    /**
     * A case's number: its position in {@see self::cases()}' order, read as a
     * mixed-radix number over the axes. The published table cites cases by
     * this number, so a reader of the operator guide can find the one a
     * combination is.
     *
     * A value no axis has is refused by name. Read as a position, `false`
     * would be case 1's, and a combination the table does not have would be
     * numbered as if it were the first.
     *
     * @throws \InvalidArgumentException for an axis value the table does not have
     */
    public static function numberOf(
        string $project,
        string $policy,
        string $mount,
        string $component,
        string $version,
        string $listed,
        string $reader,
        AccessSurface $surface,
    ): int {
        $axes = self::axes();
        $index = 0;

        foreach ([
            'project' => $project,
            'policy' => $policy,
            'mount' => $mount,
            'component' => $component,
            'version' => $version,
            'listed' => $listed,
            'reader' => $reader,
            'surface' => $surface,
        ] as $axis => $value) {
            $position = array_search($value, $axes[$axis], true);

            if ($position === false) {
                throw new \InvalidArgumentException('no '.$axis.' value in the table');
            }

            $index = $index * count($axes[$axis]) + $position;
        }

        return $index + 1;
    }

    /**
     * The strongest of some levels.
     *
     * @param  list<AccessLevel>  $levels
     */
    private static function strongest(array $levels): AccessLevel
    {
        $strongest = AccessLevel::Public;

        foreach ($levels as $level) {
            if ($level->order() > $strongest->order()) {
                $strongest = $level;
            }
        }

        return $strongest;
    }

    /**
     * The strongest of `$among` that a reader holding `$held` satisfies, in
     * {@see AccessLeaf::strongestFirst()}'s one ordering. `{public}` is held by
     * every reader.
     *
     * @param  list<AccessLeaf>  $among
     * @param  list<AccessLeaf>  $held
     */
    private static function strongestHeld(array $among, array $held): ?AccessLeaf
    {
        foreach (AccessLeaf::strongestFirst() as $leaf) {
            if (in_array($leaf, $among, true) && ($leaf === AccessLeaf::Public || in_array($leaf, $held, true))) {
                return $leaf;
            }
        }

        return null;
    }

    /**
     * Build one axis value's policy: the rules {@see self::POLICIES} describes,
     * as an operator would write them.
     *
     * @throws \InvalidArgumentException for a policy the table does not have
     */
    private static function buildPolicy(string $policy, ?bool $listedOverride): ReaderPolicy
    {
        $everybody = ['leaf' => AccessLeaf::Public->value];
        $identity = ['any' => [
            ['leaf' => AccessLeaf::Binding->value],
            ['leaf' => AccessLeaf::Share->value],
            ['leaf' => AccessLeaf::Bearer->value],
        ]];

        return match ($policy) {
            'none' => ReaderPolicy::absent(),
            'empty' => ReaderPolicy::of([]),
            'unmatched' => ReaderPolicy::of([
                self::rule(1, 'another version', true, $everybody, $listedOverride, versionSlugs: ['v1'], publicCacheMode: true),
            ]),
            'deny' => ReaderPolicy::of([
                self::rule(1, 'not the guide', false, $everybody, $listedOverride, pathPrefixes: ['/guide']),
                self::rule(2, 'everybody', true, $everybody, $listedOverride, publicCacheMode: true),
            ]),
            'public' => ReaderPolicy::of([
                self::rule(1, 'not the internals', false, $everybody, $listedOverride, pathPrefixes: ['/internal']),
                self::rule(2, 'everybody', true, $everybody, $listedOverride, publicCacheMode: true),
            ]),
            'identity' => ReaderPolicy::of([
                self::rule(1, 'proposed: nobody', false, $everybody, $listedOverride, shadow: true),
                self::rule(2, 'any identity', true, $identity, $listedOverride),
            ]),
            'named' => ReaderPolicy::of([
                self::rule(1, 'any identity, on this version', true, $identity, $listedOverride, versionSlugs: [self::VERSION]),
            ]),
            'network' => ReaderPolicy::of([
                self::rule(1, 'the office network', true, ['leaf' => AccessLeaf::Gate->value], $listedOverride, networkOnly: true),
            ], allowNetworkOnlyAccess: true),
            'public-named' => ReaderPolicy::of([
                self::rule(1, 'everybody, on this version', true, $everybody, $listedOverride, versionSlugs: [self::VERSION], publicCacheMode: true),
            ]),
            'network-named' => ReaderPolicy::of([
                self::rule(1, 'the office network, on this version', true, ['leaf' => AccessLeaf::Gate->value], $listedOverride, versionSlugs: [self::VERSION], networkOnly: true),
            ], allowNetworkOnlyAccess: true),
            'nested' => ReaderPolicy::of([
                self::rule(1, 'signed in at the office, or a link', true, ['any' => [
                    ['all' => [['leaf' => AccessLeaf::Binding->value], ['leaf' => AccessLeaf::Gate->value]]],
                    ['leaf' => AccessLeaf::Share->value],
                ]], $listedOverride),
            ]),
            default => throw new \InvalidArgumentException('no policy '.$policy),
        };
    }

    /**
     * One rule, its requirement parsed exactly as the write path parses it.
     *
     * @param  array<string, mixed>  $requirement
     * @param  list<string>  $versionSlugs
     * @param  list<string>  $pathPrefixes
     */
    private static function rule(
        int $position,
        string $label,
        bool $allow,
        array $requirement,
        ?bool $listedOverride,
        array $versionSlugs = [],
        array $pathPrefixes = [],
        bool $publicCacheMode = false,
        bool $shadow = false,
        bool $networkOnly = false,
    ): PolicyRule {
        return new PolicyRule(
            id: null,
            position: $position,
            label: $label,
            allow: $allow,
            requirement: Requirement::parse($requirement, $networkOnly),
            versionSlugs: $versionSlugs,
            pathPrefixes: $pathPrefixes,
            publicCacheMode: $publicCacheMode,
            listedOverride: $listedOverride,
            shadow: $shadow,
        );
    }

    /**
     * Build one axis value's reader.
     *
     * @throws \InvalidArgumentException for a reader the table does not have
     */
    private static function buildReader(string $reader): ReaderContext
    {
        $holds = self::READERS[$reader] ?? throw new \InvalidArgumentException('no reader '.$reader);

        $scopes = [];

        foreach ($holds['covers'] as $leaf => $covers) {
            $scopes[$leaf] = new CredentialScope(
                projectId: self::projectId(),
                versionSlugs: [self::VERSION],
                pathPrefixes: [$covers ? '/guide' : '/api'],
            );
        }

        return match ($reader) {
            'anonymous' => ReaderContext::anonymous(),
            'non-member' => ReaderContext::authenticated('subject-non-member'),
            'member' => ReaderContext::member('subject-member'),
            default => new ReaderContext(
                level: $holds['level'],
                satisfiedLeaves: $holds['leaves'],
                credentialPresented: $holds['presented'],
                credentialRejected: $holds['rejected'],
                subject: $holds['presented'] ? 'subject-'.$reader : null,
                scopes: $scopes,
                breakGlassId: $holds['break_glass'] ? str_repeat("\x33", 16) : null,
            ),
        };
    }
}
