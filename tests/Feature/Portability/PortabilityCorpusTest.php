<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Portability;

use Tests\Arch\ArchitectureTest;
use Tests\Feature\Access\PolicyCorpusTest;
use Tests\Feature\Redirects\RedirectRuleTest;
use Tests\TestCase;

/**
 * 🛑 §9.4's corpus gate for Phase 34.
 *
 * §9.4 names *domains* and *authentication* among the security-critical areas
 * and Phase 34 writes to both — an importer that claims hostnames and issues
 * invitations, and an exporter that writes a tree with no access control in
 * it at all. So §18.23's applied consequence binds: a phase §9.4 calls
 * security-critical "does not merge without a corpus case **and** a mapped
 * proof".
 *
 * Two of the ten cases this phase appended record a defect that was in
 * committed code: `redirect-007` and `-008`, the two of §8.11.2's six kinds
 * that had never been creatable since Phase 20. They are the valuable ones.
 * Nothing noticed for fourteen phases because the importer was the first
 * caller to ask for a derived-target rule — a kind nothing constructs is a
 * kind nothing tests, and the corpus is where that sentence gets written down
 * so the next phase can read it.
 *
 * 🛑 The map is read through reflection and the corpus from disk, for the
 * reason `PolicyCorpusTest` documents: Larastan folds constant-array lookups
 * by literal keys to literal types, so `method_exists()` over a constant map
 * is an expression the analyser evaluates — and an assertion the analyser can
 * evaluate is one that cannot fail.
 */
final class PortabilityCorpusTest extends TestCase
{
    /**
     * Each Phase 34 corpus case and the test that proves it.
     *
     * @var array<string, array{0: class-string, 1: string}>
     */
    private const array PROVEN_BY = [
        'portability-001' => [ExportBundleTest::class, 'test_a_non_public_version_is_skipped_and_named'],
        'portability-002' => [ArchitectureTest::class, 'test_only_the_access_namespace_decides_reader_access'],
        'portability-003' => [ExportBundleTest::class, 'test_a_domain_travels_as_a_claim_with_no_proof_in_it'],
        'portability-004' => [RtdImportTest::class, 'test_a_maintainer_without_an_address_is_reported_never_invited'],
        'portability-005' => [ExportBundleTest::class, 'test_preserving_ids_refuses_rather_than_overwriting'],
        'portability-006' => [ExportBundleTest::class, 'test_a_digest_line_that_climbs_out_of_the_bundle_is_refused'],
        'portability-007' => [ExportBundleTest::class, 'test_a_tampered_bundle_is_not_imported_until_the_check_is_waived'],
        'portability-008' => [RtdImportTest::class, 'test_the_generated_redirect_matches_the_old_subproject_path'],
        'portability-009' => [ExportBundleTest::class, 'test_a_bundle_row_cannot_choose_a_kind_that_skips_proof'],
        'portability-010' => [ExportBundleTest::class, 'test_a_page_a_path_rule_protects_is_left_out_and_named'],
        'redirect-007' => [RedirectRuleTest::class, 'test_a_clean_url_rule_is_creatable_at_the_root_scope'],
        'redirect-008' => [RedirectRuleTest::class, 'test_the_opposite_derivation_on_an_overlapping_scope_is_refused'],
        'redirect-009' => [RedirectRuleTest::class, 'test_a_target_filled_in_from_the_request_cannot_leave_the_host'],
    ];

    /**
     * The two cases §8.11.2 gained because the behaviour was wrong in a
     * commit, not because somebody imagined an attack.
     *
     * @var list<string>
     */
    private const array SHIPPED_DEFECTS = ['redirect-007', 'redirect-008', 'redirect-009'];

    /**
     * 🛑 Every Phase 34 case has a live proof, and every proof covers a case.
     *
     * Both directions, because they fail differently: a case with no test is
     * a promise, and a proof mapped to no case is a case somebody will write
     * again from scratch.
     */
    public function test_every_case_has_a_live_proof(): void
    {
        $byId = [];

        foreach ($this->corpus() as $case) {
            $byId[$case['id']] = $case;
        }

        $missing = [];

        foreach (array_keys(self::PROVEN_BY) as $id) {
            if (! array_key_exists($id, $byId)) {
                $missing[] = $id.' is mapped to a proof but is not in the corpus';

                continue;
            }

            $proof = self::PROVEN_BY[$id];

            if (! $this->methodExists($proof[0], $proof[1])) {
                $missing[] = $id.' names '.$proof[0].'::'.$proof[1].', which does not exist';
            }
        }

        foreach ($this->cases() as $case) {
            if (! array_key_exists($case['id'], self::PROVEN_BY)) {
                $missing[] = $case['id'].' has no mapped proof';
            }
        }

        $this->assertSame([], $missing, implode('; ', $missing));
    }

    /**
     * 🛑 A Phase 34 case may not say `reject`.
     *
     * Phase 00's cases predate every identifier in the product and the corpus
     * README exempts them — six of the eight `redirect` cases say
     * `reject-at-save` for that reason. A case written now has the
     * identifiers to hand, so vagueness would be a choice, and a corpus of
     * vague expectations passes against almost any behaviour.
     */
    public function test_no_case_is_coarse(): void
    {
        $coarse = [];

        foreach ($this->phase34() as $case) {
            if (in_array($case['expect'], ['reject', 'refuse', 'deny', 'error', 'fail', 'reject-at-save'], true)) {
                $coarse[] = $case['id'];
            }
        }

        $this->assertSame(
            [],
            $coarse,
            'a Phase 34 case must name its outcome: '.implode(', ', $coarse),
        );
    }

    /**
     * 🛑 Every case names a section Phase 34 actually touched.
     *
     * A `portability` case that defends §8.9 is a case in the wrong category,
     * which matters because the category is how a later phase finds what it
     * must not regress. §12.3 and §8.10.4 are here because the exit path and
     * the domain claim are where this phase could have broken them, and
     * §8.11.2 because the importer is what exposed the defect.
     */
    public function test_every_case_defends_a_phase_34_section(): void
    {
        $permitted = ['8.21.1', '8.21.2', '8.21.3', '8.21.4', '8.10.4', '8.11.2', '12.3'];

        $stray = [];

        foreach ($this->phase34() as $case) {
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
     * tidy-up is most tempted by: they document a mistake rather than an
     * anticipated attack, so they read like notes. They are the opposite —
     * the only cases here with evidence behind them.
     */
    public function test_the_cases_recording_shipped_defects_are_present(): void
    {
        $ids = array_map(static fn (array $case): string => $case['id'], $this->corpus());

        foreach (self::SHIPPED_DEFECTS as $id) {
            $this->assertContains(
                $id,
                $ids,
                $id.' records a defect that reached a commit; the corpus is append-only (§9.4)',
            );
        }
    }

    /**
     * The `portability` cases, read from disk.
     *
     * @return list<array{id: string, category: string, defends: string, expect: string, note: string}>
     */
    private function cases(): array
    {
        $cases = [];

        foreach ($this->corpus() as $case) {
            if ($case['category'] !== 'portability') {
                continue;
            }

            $cases[] = $case;
        }

        $this->assertGreaterThanOrEqual(
            8,
            count($cases),
            'Phase 34 appended eight `portability` cases; the corpus is append-only (§9.4)',
        );

        return $cases;
    }

    /**
     * Every case this phase appended: the `portability` eight and the two
     * `redirect` cases the importer's first derived-target rule uncovered.
     *
     * @return list<array{id: string, category: string, defends: string, expect: string, note: string}>
     */
    private function phase34(): array
    {
        $cases = $this->cases();

        foreach ($this->corpus() as $case) {
            if (in_array($case['id'], self::SHIPPED_DEFECTS, true)) {
                $cases[] = $case;
            }
        }

        return $cases;
    }

    /**
     * @return list<array{id: string, category: string, defends: string, expect: string, note: string}>
     */
    private function corpus(): array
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
            /** @var array{id: string, category: string, defends: string, expect: string, note: string} $case */
            $cases[] = $case;
        }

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
