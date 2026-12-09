<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Docs;

use App\Docs\DogfoodPlan;
use App\Http\Middleware\EnforceSessionLifetime;
use App\Http\Middleware\RequireRecentAuthentication;
use App\Readers\ReaderCookies;
use App\Readers\ReaderHandoff;
use App\Readers\ReaderSessions;
use Tests\TestCase;

/**
 * 🛑 The session documentation ASVS 5.0.0 V7.1.1, V7.1.2 and V7.1.3 ask for,
 * bound to the constants that enforce it.
 *
 * Three of V7's requirements are documentation requirements: the timeouts and
 * any deviation from NIST SP 800-63B, the concurrent-session answer and what
 * happens at the limit, and how session lifetime is coordinated across a
 * federated identity ecosystem. DocUp had all three facts in the code and none
 * of them written down, so the honest disposition before Phase 37 was "not
 * documented" - three requirements failed on the absence of a page rather than
 * the absence of a control.
 *
 * A page alone would be worth little. What makes this evidence is that every
 * figure on it is read back from the constant that enforces it, so a page that
 * drifts from the product fails here rather than misleading an auditor. That
 * is the same binding `UploadLimitsPageTest` and `LogInventoryPageTest` use,
 * and it is the only reason a documentation row in the matrix can cite a test
 * at all.
 */
final class SessionsPageTest extends TestCase
{
    private const string PAGE = 'docs/operator/docs/sessions.md';

    /** Every dashboard figure matches the constant that enforces it. */
    public function test_every_dashboard_figure_matches_the_code(): void
    {
        $page = $this->page();

        $this->assertStringContainsString(
            '**'.EnforceSessionLifetime::IDLE_MINUTES.' minutes**',
            $page,
            'the documented idle timeout is not the enforced one',
        );
        $this->assertStringContainsString(
            '**'.EnforceSessionLifetime::ABSOLUTE_HOURS.' hours**',
            $page,
            'the documented absolute lifetime is not the enforced one',
        );
        $this->assertStringContainsString(
            '**'.RequireRecentAuthentication::SENSITIVE_MINUTES.' minutes**',
            $page,
            'the documented step-up window is not the enforced one',
        );
        $this->assertStringContainsString(
            '**'.RequireRecentAuthentication::ROUTINE_MINUTES.' minutes**',
            $page,
            'the documented routine re-authentication window is not the enforced one',
        );
    }

    /** Every reader figure matches the constant that enforces it. */
    public function test_every_reader_figure_matches_the_code(): void
    {
        $page = $this->page();

        $this->assertStringContainsString(
            '**'.(ReaderSessions::IDLE_SECONDS / 3600).' hours**',
            $page,
            'the documented reader idle timeout is not the enforced one',
        );
        $this->assertStringContainsString(
            '**'.(ReaderSessions::ABSOLUTE_SECONDS / 3600).' hours**',
            $page,
            'the documented reader absolute lifetime is not the enforced one',
        );
        $this->assertStringContainsString(
            '**'.ReaderHandoff::CODE_TTL_SECONDS.' seconds**',
            $page,
            'the documented handoff code TTL is not the enforced one',
        );
        $this->assertStringContainsString(
            '**'.(ReaderCookies::STATE_TTL_SECONDS / 60).' minutes**',
            $page,
            'the documented state cookie TTL is not the enforced one',
        );
    }

    /**
     * 🛑 V7.1.2's second half: not only how many, but what happens at the
     * limit.
     *
     * The answer is "unlimited", which is a legitimate answer only when the
     * reasoning is stated and the termination paths are named - otherwise it
     * reads as an oversight. So the page has to carry both.
     */
    public function test_the_page_answers_the_concurrency_question_and_says_why(): void
    {
        $page = $this->page();

        $this->assertStringContainsString('**Unlimited, deliberately.**', $page);
        $this->assertStringContainsString('locked out of', $page);

        // And the termination paths, which are what stands in for a cap.
        foreach ([
            'revoke the reader identity',
            'revoke by project',
            'bump the authorisation epoch',
        ] as $path) {
            $this->assertStringContainsString(
                $path,
                $page,
                'the page claims sessions can be ended but does not name: '.$path,
            );
        }
    }

    /**
     * 🛑 V7.1.3 and V7.6.1: the federated half, with the latency stated
     * rather than rounded down to "immediately".
     *
     * This is the paragraph a buyer's security review actually reads, and the
     * temptation is to write "revocation is immediate". It is not: it is an
     * epoch bump plus a grant TTL plus a re-check interval, and §8.12.26
     * requires DocUp to say so.
     */
    public function test_the_page_states_the_deprovisioning_latency_honestly(): void
    {
        $page = $this->page();

        $this->assertStringContainsString('**The epoch bump.**', $page);
        $this->assertStringContainsString('**The grant TTL.**', $page);
        $this->assertStringContainsString('**The refresh-session ceiling.**', $page);
        $this->assertStringContainsString('not zero', $page);
    }

    /**
     * The gaps are named as gaps, which is what makes the rest credible.
     *
     * 🛑 V7.5.2 - a user viewing and terminating their own sessions - is not
     * built. A page that listed only what works would be marketing; the
     * matrix row for V7.5.2 says the same thing, and the two have to agree.
     */
    public function test_the_page_names_what_is_not_built(): void
    {
        $page = $this->page();

        $this->assertStringContainsString('## What we have not built', $page);
        $this->assertStringContainsString('No session list in the dashboard', $page);
        $this->assertStringContainsString('V7.5.2', $page);
    }

    /** Registered in all four places a page has to be declared. */
    public function test_the_page_is_registered_everywhere(): void
    {
        $this->assertFileExists(base_path(self::PAGE));

        $this->assertStringContainsString(
            'sessions.html',
            (string) file_get_contents(base_path('docs/operator/.docup.yaml')),
        );
        $this->assertStringContainsString(
            'sessions.md',
            (string) file_get_contents(base_path('docs/operator/mkdocs.yml')),
        );
        $this->assertStringContainsString(
            'operator/docs/sessions.md',
            (string) file_get_contents(base_path('mkdocs.yml')),
        );
        $this->assertContains(self::PAGE, DogfoodPlan::sourcePages());
    }

    private function page(): string
    {
        return (string) file_get_contents(base_path(self::PAGE));
    }
}
