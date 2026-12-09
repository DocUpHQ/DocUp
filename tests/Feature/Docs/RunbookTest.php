<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Docs;

use Tests\TestCase;

/**
 * 🛑 §9.3.5's two documentation MUSTs, as tests rather than as good intentions.
 *
 * > "🛑 The client-IP derivation rule behind a proxy or CDN MUST be documented
 * > and explicit (trusted CIDRs, trusted hop count, which header wins). A
 * > documented DDoS runbook MUST reference the uncached-404/302/search
 * > pattern."
 *
 * A requirement on prose is still a requirement, and prose is the thing in
 * this repository with no other gate on it: Larastan does not read it, the
 * architecture tests do not read it, and a page can be gutted by a well-meant
 * tidy-up with everything still green. §8.10's risk table owes a "certificates
 * have stopped issuing" runbook on the same terms, so it is checked here too.
 *
 * These assertions are deliberately about **substance and not wording** — the
 * three uncached shapes, the four proxy settings, the three issuance states —
 * because a test that pinned sentences would be rewritten by whoever improved
 * the page, and would then be guarding nothing.
 */
final class RunbookTest extends TestCase
{
    private const string RUNBOOKS = 'docs/operator/docs/incidents.md';

    /** 🛑 §9.3.5: the DDoS runbook must name the uncached-404/302/search pattern. */
    public function test_the_flood_runbook_names_all_three_uncached_shapes(): void
    {
        $page = $this->runbooks();

        /*
         * All three, because the pattern is the point: a flood of PUBLISHED
         * pages is absorbed by the edge and needs no runbook, and an operator
         * who learns to watch bandwidth instead of these three shapes will
         * watch the wrong graph during the one incident that matters.
         */
        $this->assertStringContainsString('404', $page);
        $this->assertStringContainsString('302', $page);
        $this->assertStringContainsStringIgnoringCase('search', $page);

        // And it must say what makes them different, not merely list them.
        $this->assertStringContainsStringIgnoringCase('uncached', $page);
        $this->assertStringContainsString('docup_not_found_total', $page);
        $this->assertStringContainsString('docup_penalty_box_trips_total', $page);
    }

    /**
     * 🛑 §9.3.5: the client-IP derivation rule, explicitly — "trusted CIDRs,
     * trusted hop count, which header wins".
     *
     * In the runbook rather than only in `.env.example`, because this is the
     * thing an operator gets wrong *during* an incident: with
     * `DOCUP_TRUSTED_PROXIES` empty behind a proxy, every request appears to
     * come from the proxy, so per-source limiting groups the whole internet
     * into one bucket and the penalty box holds off everybody the moment it
     * trips.
     */
    public function test_the_runbook_states_the_client_ip_derivation_rule(): void
    {
        $page = $this->runbooks();

        $this->assertStringContainsString('DOCUP_TRUSTED_PROXIES', $page);

        // The four settings, which are four different behaviours.
        foreach (['empty', '`*`', 'private', 'CIDR'] as $setting) {
            $this->assertStringContainsString($setting, $page, "the runbook does not cover the {$setting} setting");
        }

        // Which header wins, and which are refused however configured.
        $this->assertStringContainsString('X-Forwarded-For', $page);

        foreach (['CF-Connecting-IP', 'True-Client-IP', 'X-Real-IP'] as $untrusted) {
            $this->assertStringContainsString(
                $untrusted,
                $page,
                "the runbook does not say that {$untrusted} is never trusted, and an operator whose CDN sends it will configure a gate that compares the wrong address",
            );
        }
    }

    /** §8.10's risk table owes a "certificates have stopped issuing" runbook. */
    public function test_the_certificate_runbook_separates_the_three_states(): void
    {
        $page = $this->runbooks();

        $this->assertStringContainsStringIgnoringCase('certificates have stopped issuing', $page);

        /*
         * The three states need DIFFERENT actions, and telling them apart is
         * the whole value of the page: an open breaker means wait, a spent
         * budget means stop retrying, and a refusal from the authority means
         * act on its reason. Guessing wrong spends an installation-wide budget
         * that renewals also draw on, which is how one hostname's problem
         * becomes every hostname's problem.
         */
        $this->assertStringContainsStringIgnoringCase('breaker', $page);
        $this->assertStringContainsStringIgnoringCase('budget', $page);
        $this->assertStringContainsString('CAA', $page);

        // And the two ways to serve TLS now, neither of which needs issuance.
        $this->assertStringContainsStringIgnoringCase('bring your own certificate', $page);
        $this->assertStringContainsStringIgnoringCase('passthrough', $page);
    }

    /**
     * The page is reachable, which is a separate claim from existing.
     *
     * A runbook that is not in the navigation is a file in a repository, and
     * §9.3.5 asks for a *documented* runbook. Checked in all four places a
     * page has to be registered, because three of them are easy to forget and
     * the symptom of forgetting one differs in each.
     */
    public function test_the_runbook_is_registered_everywhere_a_page_must_be(): void
    {
        $this->assertStringContainsString(
            'incidents.html',
            (string) file_get_contents(base_path('docs/operator/.docup.yaml')),
            'the served nav (§8.7.6 makes .docup.yaml authoritative for what DocUp serves)',
        );

        $this->assertStringContainsString(
            'incidents.md',
            (string) file_get_contents(base_path('docs/operator/mkdocs.yml')),
            'the guide\'s own plain-mkdocs nav',
        );

        $this->assertStringContainsString(
            'operator/docs/incidents.md',
            (string) file_get_contents(base_path('mkdocs.yml')),
            '§8.1 requires the manual to build with plain mkdocs, so a broken DocUp cannot take its own manual offline',
        );

        $this->assertStringContainsString(
            "'incidents'",
            (string) file_get_contents(base_path('app/Docs/DogfoodPlan.php')),
            'the dogfood plan, which DogfoodManualTest compares against mkdocs.yml in both directions',
        );
    }

    private function runbooks(): string
    {
        $path = base_path(self::RUNBOOKS);

        $this->assertFileExists($path, '§9.3.5 requires a documented DDoS runbook and §8.10 a certificate one; both live here');

        return (string) file_get_contents($path);
    }
}
