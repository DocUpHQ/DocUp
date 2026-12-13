<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Docs;

use App\Access\AccessReason;
use App\Access\AccessSurface;
use App\Access\DecisionTable;
use App\Access\EffectiveAccess;
use App\Auth\AccessLevel;
use App\Docs\DogfoodPlan;
use Tests\TestCase;

/**
 * 🛑 §12's authorisation model, as an operator can actually read it (ASVS
 * 5.0.0 V8.1.1).
 *
 * The page was written in Phase 12 and is good: the lattice, the six conjuncts
 * in order, first-match-wins, the two pre-checks, the enforcement topologies.
 * What Phase 37's ASVS matrix found while mapping V8.1.1 is narrower and
 * sharper — the page told operators that `X-DocUp-Decision` carries "a fixed
 * vocabulary" of reason codes and then listed **four of the fifteen**.
 *
 * That is the documentation failure mode worth testing for. A page that omits
 * a topic is visibly incomplete; a page that describes a closed vocabulary and
 * shows a sample of it reads as complete and leaves an operator holding a code
 * with nowhere to look it up, mid-incident, which is the only time anybody
 * reads a decision header.
 *
 * So the test below is an enumeration, not a spot check: every case of
 * {@see AccessReason} must appear. A new conjunct added to the decision
 * function fails this test until the page explains it, which is the only
 * mechanism that keeps a fixed vocabulary fixed.
 */
final class AccessPageTest extends TestCase
{
    private const string PAGE = 'docs/operator/docs/access.md';

    /**
     * Every reason code the application can emit is documented.
     *
     * 🛑 Asserted against the enum rather than a list in this file, because a
     * list here would be a second vocabulary to keep in step and would pass
     * forever once somebody forgot it.
     */
    public function test_the_page_documents_every_reason_code(): void
    {
        $page = $this->page();

        foreach (AccessReason::cases() as $reason) {
            $this->assertStringContainsString(
                '| `'.$reason->value.'` |',
                $page,
                $reason->value.' is a code a reader can see in X-DocUp-Decision and the page '
                .'does not explain it',
            );
        }

        // The count, stated in prose, so a reader can tell the table is whole.
        $this->assertStringContainsString(
            count(AccessReason::cases()).' codes',
            $page,
            'the page states a different number of codes than the application has',
        );
    }

    /**
     * Every input the decision actually reads is documented, including the two
     * that are not reason codes.
     *
     * 🛑 The IP allowlist and the clock are the inputs that make a refusal
     * look non-deterministic from the outside: the same identity on the same
     * URL is allowed this morning and refused this afternoon, and nothing in
     * the reason code says why. ASVS V8.1.3 and V8.1.4 are about exactly that
     * — contextual attributes, re-evaluated per request — and an operator who
     * does not know they are inputs cannot debug them.
     */
    public function test_the_page_documents_every_decision_input(): void
    {
        $page = $this->page();

        // The six conjuncts, by the name the decision function uses.
        foreach ([
            'visibility',
            'reader-policy rule',
            'exposure',
            'min_access',
            'scope',
        ] as $conjunct) {
            $this->assertStringContainsString($conjunct, $page, 'the page omits '.$conjunct);
        }

        // The two pre-checks, which deny before any conjunct is read.
        $this->assertStringContainsString('degraded', $page);
        $this->assertStringContainsString('generation', $page);

        // 🛑 The contextual inputs, and the rule that stops one standing alone.
        $this->assertStringContainsString('IP allowlist', $page);
        $this->assertStringContainsString('per request', $page);
        $this->assertStringContainsString('an address is not an identity', $page);
        $this->assertStringContainsString('reads the clock at request time', $page);
    }

    /**
     * 🛑 The page says plainly that a refusal discloses nothing.
     *
     * V8.1.1's model is not documented until the *shape* of a refusal is: an
     * operator who believes a 404 means "absent" will spend an incident
     * looking for a missing file.
     */
    public function test_the_page_explains_what_a_refusal_discloses(): void
    {
        $page = $this->page();

        $this->assertStringContainsString('never what exists', $page);
        $this->assertStringContainsString('including the thousands that do not', $page);
    }

    /**
     * 🛑 §8.12.9: "Path-scoped rules MUST be documented as **best-effort** […]
     * For a hard boundary, split into another version or project."
     *
     * C-02 (Phase 40) found the caveat documented nowhere. The page now says
     * which lists a path rule filters, what it cannot reach, and where the hard
     * boundary is; each of the three is asserted, so the caveat cannot be
     * edited down to a reassurance.
     */
    public function test_the_page_documents_that_path_rules_are_best_effort(): void
    {
        $page = $this->page();

        $this->assertStringContainsString('**Path rules are best-effort', $page);

        // What is filtered: the four derived surfaces §8.12.9 names.
        foreach (['Search', '`sitemap.xml`', '`llms.txt`', 'flyout', 'navigation tree'] as $surface) {
            $this->assertStringContainsString($surface, $page, 'the page does not say '.$surface.' is filtered');
        }

        // What is not: the built HTML itself.
        $this->assertStringContainsString('into the pages themselves', $page);
        $this->assertStringContainsString('cross-reference', $page);

        // And the remedy §8.12.9 prescribes.
        $this->assertStringContainsString('another version or another project', $page);
    }

    /** Registered in all four places a page has to be declared. */
    public function test_the_page_is_registered_everywhere(): void
    {
        $this->assertFileExists(base_path(self::PAGE));

        $this->assertStringContainsString(
            'access.html',
            (string) file_get_contents(base_path('docs/operator/.docup.yaml')),
        );
        $this->assertStringContainsString(
            'access.md',
            (string) file_get_contents(base_path('docs/operator/mkdocs.yml')),
        );
        $this->assertStringContainsString(
            'operator/docs/access.md',
            (string) file_get_contents(base_path('mkdocs.yml')),
        );
        $this->assertContains('docs/operator/docs/access.md', DogfoodPlan::sourcePages());
    }

    /**
     * 🛑 The page says what a project with no reader policy gets, and the
     * decision function does what it says (C-18, §8.12.6).
     *
     * §8.12.6's default deny belongs to a policy row, so a project without one
     * is decided by the other five checks. That is deliberate: it is how a
     * public project created before Phase 21 still serves. It was stated
     * nowhere an operator reads, and an operator who believed the default deny
     * applied from the start would think a project was protected that only
     * its visibility decides. The sentence is asserted beside the behaviour,
     * through the decision table's own requests, so neither can change alone.
     */
    public function test_the_page_says_a_project_without_a_policy_has_no_default_deny(): void
    {
        $page = $this->page();

        $this->assertStringContainsString('A project with no policy is decided by the other five checks alone.', $page);
        $this->assertStringContainsString('`policy_empty`', $page);

        $public = null;

        foreach (DecisionTable::phase21() as $case) {
            if ($case['version'] === AccessLevel::Public->value
                && $case['reader'] === 'anonymous'
                && $case['listed'] === 'active'
                && $case['surface'] === AccessSurface::Proxy) {
                $public = $case;

                break;
            }
        }

        $this->assertNotNull($public, 'the decision table has no anonymous read of a public version');
        $this->assertSame('none', $public['policy']);

        $withoutPolicy = EffectiveAccess::decide(DecisionTable::requestFor($public));

        $this->assertTrue($withoutPolicy->allowed, 'no policy row: the other five checks decide');
        $this->assertNull($withoutPolicy->rule, 'and no rule was consulted');

        $empty = EffectiveAccess::decide(DecisionTable::requestFor([...$public, 'policy' => 'empty']));

        $this->assertFalse($empty->allowed);
        $this->assertSame(AccessReason::PolicyEmpty, $empty->reason, 'a policy with no rules refuses until one is written');

        $unmatched = EffectiveAccess::decide(DecisionTable::requestFor([...$public, 'policy' => 'unmatched']));

        $this->assertFalse($unmatched->allowed);
        $this->assertSame(AccessReason::PolicyDefaultDeny, $unmatched->reason, 'with a policy, the default deny is in force');
    }

    private function page(): string
    {
        return (string) file_get_contents(base_path(self::PAGE));
    }
}
