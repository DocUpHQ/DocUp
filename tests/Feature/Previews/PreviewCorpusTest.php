<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Previews;

use Tests\Feature\Access\PolicyCorpusTest;
use Tests\Feature\Builds\PipelineThroughAFakeRunnerTest;
use Tests\Feature\Builds\UntrustedSourceTest;
use Tests\Feature\Composition\SelectableBuildsTest;
use Tests\Feature\Webhooks\PullRequestNormalisationTest;
use Tests\TestCase;
use Tests\Unit\Previews\PreviewDialectTest;

/**
 * 🛑 §9.4's corpus gate for Phase 32.
 *
 * §9.4 names *composition*, *domains* and *resolver/edge* among the
 * security-critical phases and Phase 32 touches all three, so §18.23's
 * applied consequence binds: a phase §9.4 calls security-critical "does not
 * merge without a corpus case **and** a mapped proof".
 *
 * That row was marked **FAILED** three commits before this phase began, and
 * its lesson did not transfer on its own — the SHA-in-`selector_value` defect
 * recorded in the build log is the same write-side-assertion shape, committed
 * after the row was written. So the gate is the device rather than the
 * intention, exactly as §18.23 concluded: appending a case is cheap and
 * skipping it is cheaper.
 *
 * Nine of the twenty-four cases describe defects that existed in committed
 * code: `preview-008` through `-012` from round one, `-016` and `-022` from
 * round two, `-023` — the content key that could not tell a preview build
 * from a trusted one — from round nine, and `-024` — the status check that
 * never left `pending` — from round ten. Those are the valuable ones. A corpus
 * of attacks nobody fell for is a list of worries; a corpus that records what
 * actually got through is evidence. That the count keeps rising inside one
 * phase is the argument for the corpus, not against it.
 *
 * 🛑 The map is read through reflection and the corpus from disk, for the
 * reason {@see PolicyCorpusTest} documents: Larastan
 * folds constant-array lookups by literal keys to literal types, so
 * `method_exists()` over a constant map is an expression the analyser
 * evaluates — and an assertion the analyser can evaluate is one that cannot
 * fail.
 */
final class PreviewCorpusTest extends TestCase
{
    /**
     * Each Phase 32 corpus case and the test that proves it.
     *
     * @var array<string, array{0: class-string, 1: string}>
     */
    private const array PROVEN_BY = [
        'preview-001' => [PreviewContainmentTest::class, 'test_a_preview_version_is_absent_from_a_documentation_hosts_snapshot'],
        'preview-002' => [PreviewContainmentTest::class, 'test_a_served_preview_page_and_download_are_no_store_and_noindex'],
        'preview-003' => [PreviewContainmentTest::class, 'test_a_project_cannot_be_mounted_on_a_preview_host'],
        'preview-004' => [PreviewVersionTest::class, 'test_the_version_slug_is_derived_from_the_number_not_the_branch'],
        'preview-005' => [PreviewVersionTest::class, 'test_a_clone_carries_the_mounts_access_ceiling_verbatim'],
        'preview-006' => [PullRequestNormalisationTest::class, 'test_github_treats_a_missing_head_repository_as_a_fork'],
        'preview-007' => [PullRequestNormalisationTest::class, 'test_the_generic_contract_defaults_to_fork'],
        'preview-008' => [UntrustedSourceTest::class, 'test_a_preview_build_is_untrusted_even_without_a_fork'],
        'preview-009' => [UntrustedSourceTest::class, 'test_an_untrusted_build_has_open_egress_downgraded'],
        'preview-010' => [PreviewVersionTest::class, 'test_repointing_withdraws_a_publication_the_base_has_widened_past'],
        'preview-011' => [PreviewVersionTest::class, 'test_a_forks_branch_name_cannot_resolve_the_bases_branch'],
        'preview-012' => [PullRequestNormalisationTest::class, 'test_gitea_deletes_a_pull_request_and_that_closes_the_preview'],
        'preview-013' => [PreviewDeliveryTest::class, 'test_the_fanout_is_capped_per_pull_request'],
        'preview-014' => [PreviewDeliveryTest::class, 'test_a_pull_request_naming_another_repository_is_refused'],
        'preview-015' => [PreviewVersionTest::class, 'test_a_redelivered_closure_does_not_extend_the_purge_deadline'],
        'preview-016' => [PreviewAnnouncementTest::class, 'test_a_github_403_with_an_exhausted_quota_is_a_rate_limit'],
        'preview-017' => [PreviewAnnouncementTest::class, 'test_a_403_with_quota_remaining_is_a_refusal'],
        'preview-018' => [PreviewAnnouncementTest::class, 'test_an_egress_refusal_is_swallowed'],
        'preview-019' => [PreviewDialectTest::class, 'test_gitlab_status_vocabulary'],
        'preview-020' => [PreviewAnnouncementTest::class, 'test_a_repoint_edits_the_existing_comment'],
        'preview-021' => [PreviewHostTest::class, 'test_a_second_organisation_gets_a_distinct_preview_host'],
        'preview-022' => [PreviewHostTest::class, 'test_the_preview_host_serves_only_the_preview_version'],
        'preview-023' => [UntrustedSourceTest::class, 'test_a_reuse_lookup_never_crosses_the_trust_boundary'],
        'preview-024' => [PreviewAnnouncementTest::class, 'test_a_finished_preview_build_moves_the_status_to_success'],
        'preview-025' => [SelectableBuildsTest::class, 'test_a_pull_requests_build_is_composed_into_its_own_preview_only'],
        'preview-026' => [PipelineThroughAFakeRunnerTest::class, 'test_a_pull_request_from_a_fork_is_refused_by_default'],
    ];

    /**
     * 🛑 Every case has a live proof, and every proof covers a case.
     *
     * Both directions, because they fail differently: a case with no test is
     * a promise, and a proof mapped to no case is a case somebody will write
     * again from scratch.
     */
    public function test_every_case_has_a_live_proof(): void
    {
        $missing = [];

        foreach ($this->cases() as $case) {
            $proof = self::PROVEN_BY[$case['id']] ?? null;

            if ($proof === null) {
                $missing[] = $case['id'].' has no mapped proof';

                continue;
            }

            if (! $this->methodExists($proof[0], $proof[1])) {
                $missing[] = $case['id'].' names '.$proof[0].'::'.$proof[1].', which does not exist';
            }
        }

        $this->assertSame([], $missing, implode('; ', $missing));

        $ids = array_map(static fn (array $case): string => $case['id'], $this->cases());
        $orphans = array_values(array_diff(array_keys(self::PROVEN_BY), $ids));

        $this->assertSame(
            [],
            $orphans,
            'a proof mapped to no corpus case: '.implode(', ', $orphans),
        );
    }

    /**
     * 🛑 A Phase 32 case may not say `reject`.
     *
     * Phase 00's cases predate every identifier in the product and the corpus
     * README exempts them. A `preview` case is new, so vagueness would be a
     * choice — and a corpus of vague expectations passes against almost any
     * behaviour, which is the failure mode §18.23 describes.
     */
    public function test_no_case_is_coarse(): void
    {
        $coarse = [];

        foreach ($this->cases() as $case) {
            if (in_array($case['expect'], ['reject', 'refuse', 'deny', 'error', 'fail'], true)) {
                $coarse[] = $case['id'];
            }
        }

        $this->assertSame(
            [],
            $coarse,
            'a Phase 32 case must name its outcome: '.implode(', ', $coarse),
        );
    }

    /**
     * 🛑 Every case names the section it defends, and names one §8.20 or
     * §8.5.10 or §8.7.7 — not a section from somewhere else.
     *
     * A case filed under `preview` that defends §8.11 is a case in the wrong
     * category, which matters because the category is how a later phase finds
     * what it must not regress.
     */
    public function test_every_case_defends_a_phase_32_section(): void
    {
        $permitted = ['8.20.1', '8.20.2', '8.20.3', '8.20.4', '8.20.5', '8.5.10', '8.7.7'];

        $stray = [];

        foreach ($this->cases() as $case) {
            if (! in_array($case['defends'], $permitted, true)) {
                $stray[] = $case['id'].' defends '.$case['defends'];
            }
        }

        $this->assertSame([], $stray, implode('; ', $stray));
    }

    /**
     * 🛑 The cases that record shipped defects stay in the corpus.
     *
     * Rule 1 of the corpus README is append-only, and these are the cases a
     * tidy-up is most tempted by: they document mistakes rather than
     * anticipated attacks, so they read like notes. They are the opposite —
     * the only cases here with evidence behind them.
     */
    public function test_the_cases_recording_shipped_defects_are_present(): void
    {
        $ids = array_map(static fn (array $case): string => $case['id'], $this->cases());

        $defects = [
            'preview-008', 'preview-009', 'preview-010', 'preview-011', 'preview-012',
            /* Round two: the 429-only rate-limit test, and the missing mount. */
            'preview-016', 'preview-022',
            /* Round nine: the content key that could not tell trust apart. */
            'preview-023',
            /* Round ten: the status check that never left `pending`. */
            'preview-024',
            // RM-443: a live mount took the pull request's build.
            'preview-025',
            // RM-452: the gate asked a column nothing wrote.
            'preview-026',
        ];

        foreach ($defects as $id) {
            $this->assertContains(
                $id,
                $ids,
                $id.' records a defect that reached a commit; the corpus is append-only (§9.4)',
            );
        }
    }

    /**
     * The `preview` cases, read from disk.
     *
     * @return list<array{id: string, category: string, defends: string, expect: string, note: string}>
     */
    private function cases(): array
    {
        /** @var array{cases: list<array<string, string>>} $corpus */
        $corpus = json_decode(
            (string) file_get_contents(dirname(__DIR__, 2).'/Fixtures/AbuseCorpus/corpus.json'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        $cases = [];

        foreach ($corpus['cases'] as $case) {
            if (($case['category'] ?? null) !== 'preview') {
                continue;
            }

            /** @var array{id: string, category: string, defends: string, expect: string, note: string} $case */
            $cases[] = $case;
        }

        $this->assertGreaterThanOrEqual(
            24,
            count($cases),
            'Phase 32 appended twenty-four `preview` cases; the corpus is append-only (§9.4)',
        );

        return $cases;
    }

    /** @param  class-string  $class */
    private function methodExists(string $class, string $method): bool
    {
        $names = array_map(
            static fn (\ReflectionMethod $reflected): string => $reflected->getName(),
            (new \ReflectionClass($class))->getMethods(),
        );

        return in_array($method, $names, true);
    }
}
