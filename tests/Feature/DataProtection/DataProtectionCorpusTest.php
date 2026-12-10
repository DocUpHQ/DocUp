<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\DataProtection;

use Tests\Feature\AuditAnchorDigestTest;
use Tests\Feature\AuditPrincipalTest;
use Tests\Feature\AuditRetentionTest;
use Tests\Feature\Features\FeatureRegistryTest;
use Tests\Feature\Retention\HardPurgeTest;
use Tests\Feature\Retention\RetentionRegistryTest;
use Tests\Feature\Telemetry\TelemetryTest;
use Tests\Feature\Unsafe\BuildImagePinningTest;
use Tests\Feature\Unsafe\UnsafeModesTest;
use Tests\TestCase;

/**
 * 🛑 §9.4\s corpus gate for Phase 35.
 *
 * §9.4 does not list data protection among the security-critical areas, which
 * is an omission rather than a judgement: this phase writes the code that
 * decides what personal data leaves the installation (`dsar:export`), what is
 * destroyed (`erase` and the hard purge), what cannot be destroyed without
 * being noticed (the audit anchor) and what is sent to a third party at all
 * (telemetry). Four of those five are irreversible and the fifth is
 * irreversible from the subject\s side. So the phase appends cases.
 *
 * Three of the twelve record defects that were in committed code —
 * `data_protection-001`, `-002` and `-004`. They are the valuable ones, and
 * the first is the only Phase 35 finding that was actively unsafe rather than
 * merely unfinished: `DOCUP_ALLOW_RAW_HTML_BRANDING=no` opened the hatch,
 * because Laravel\s `env()` does not cast `no` and `(bool) 'no'` is true.
 *
 * 🛑 The map is read through reflection and the corpus from disk, for the
 * reason `PolicyCorpusTest` documents: Larastan folds constant-array lookups
 * by literal keys to literal types, so `method_exists()` over a constant map
 * is an expression the analyser evaluates — and an assertion the analyser can
 * evaluate is one that cannot fail.
 */
final class DataProtectionCorpusTest extends TestCase
{
    /**
     * Each corpus case in this family and the test that proves it: Phase 35's
     * twelve, and the three Phase 38 appended.
     *
     * @var array<string, array{0: class-string, 1: string}>
     */
    private const array PROVEN_BY = [
        'data_protection-001' => [UnsafeModesTest::class, 'test_a_negative_string_closes_the_hatch'],
        'data_protection-002' => [UnsafeModesTest::class, 'test_an_affirmative_string_opens_the_hatch'],
        'data_protection-003' => [UnsafeModesTest::class, 'test_an_unreadable_value_is_closed_and_fails_doctor'],
        'data_protection-004' => [BuildImagePinningTest::class, 'test_the_acknowledgement_does_not_turn_the_finding_into_a_pass'],
        'data_protection-005' => [AuditAnchorDigestTest::class, 'test_verify_fails_when_a_digest_line_is_removed'],
        'data_protection-006' => [AuditAnchorDigestTest::class, 'test_verify_fails_when_the_two_stores_name_different_heads'],
        'data_protection-007' => [ColumnCoverageTest::class, 'test_every_personal_column_is_covered'],
        'data_protection-008' => [ErasureTest::class, 'test_a_second_erasure_does_not_collide_on_the_unique_email'],
        'data_protection-009' => [FeatureRegistryTest::class, 'test_a_security_flag_that_defaults_open_is_refused'],
        'data_protection-010' => [TelemetryTest::class, 'test_the_payload_contains_nothing_that_identifies_the_installation'],
        'data_protection-011' => [RetentionRegistryTest::class, 'test_only_the_recovery_window_is_not_operator_disableable'],
        'data_protection-012' => [HardPurgeTest::class, 'test_the_sweep_leaves_a_permanent_suppression_alone'],

        // Appended by Phase 38 (D2-03): the audit log's grant model and its
        // 400-day retention. §8.22.1, which this family already defends.
        'data_protection-013' => [AuditPrincipalTest::class, 'test_the_application_principal_cannot_change_the_audit_log'],
        'data_protection-014' => [AuditRetentionTest::class, 'test_a_prefix_dropped_without_a_checkpoint_fails_verification'],
        'data_protection-015' => [AuditRetentionTest::class, 'test_a_checkpoint_forged_without_the_key_fails_verification'],
    ];

    /**
     * The cases that record defects in committed code rather than anticipated
     * attacks.
     *
     * @var list<string>
     */
    private const array SHIPPED_DEFECTS = [
        'data_protection-001',
        'data_protection-002',
        'data_protection-004',
    ];

    /**
     * The deliverables of §17's Phase 35, by the requirement each one answers.
     *
     * @var list<string>
     */
    private const array DELIVERABLES = [
        '8.22.1',   // audit anchoring against an independently stored digest
        '8.22.6',   // the mandatory 30-day hard purge
        '8.22.7',   // column coverage for `dsar:export` and `erase`
        '8.22.8',   // one retention table, one purge job, `retention:report`
        '8.22.9',   // the erasure boundary, stated honestly, with tombstones
        '8.22.10',  // the feature-flag registry
        '8.22.11',  // the unsafe-modes registry
        '8.22.12',  // telemetry off by default
    ];

    /**
     * 🛑 Every Phase 35 case has a live proof, and every proof covers a case.
     *
     * Both directions, because they fail differently: a case with no test is a
     * promise, and a proof mapped to no case is a case somebody will write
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
     * 🛑 Every deliverable of the phase has at least one case.
     *
     * This is the test that would have caught the phase shipping a registry
     * with no hostile input against it. Four of the eight deliverables are new
     * registries, and a registry is exactly the kind of artefact that gets a
     * happy-path test and nothing else — it reads like configuration, so the
     * instinct is to assert it loads.
     */
    public function test_every_deliverable_of_the_phase_has_a_case(): void
    {
        $defended = array_map(
            static fn (array $case): string => $case['defends'],
            $this->cases(),
        );

        foreach (self::DELIVERABLES as $section) {
            $this->assertContains(
                $section,
                $defended,
                'Phase 35 delivers SPEC '.$section.' and the corpus has no case against it (SPEC 9.4)',
            );
        }
    }

    /**
     * 🛑 A Phase 35 case may not say `reject`.
     *
     * Rule 3 of the corpus README asks for a status code or a stable error
     * identifier, and exempts only Phase 00's cases, which predate every
     * identifier in the product. A case written now has the identifiers to
     * hand, so vagueness would be a choice — and a corpus of vague
     * expectations passes against almost any behaviour.
     */
    public function test_no_case_is_coarse(): void
    {
        $coarse = [];

        foreach ($this->cases() as $case) {
            if (in_array($case['expect'], ['reject', 'refuse', 'deny', 'error', 'fail', 'reject-at-save'], true)) {
                $coarse[] = $case['id'];
            }
        }

        $this->assertSame(
            [],
            $coarse,
            'a Phase 35 case must name its outcome: '.implode(', ', $coarse),
        );
    }

    /**
     * 🛑 Every case names a section Phase 35 actually touched.
     *
     * A `data_protection` case that defends §8.9 is a case in the wrong
     * category, which matters because the category is how a later phase finds
     * what it must not regress. §8.5.14 is permitted because the unsafe-modes
     * registry is what uncovered the unpinned-image promise nothing kept, and
     * §8.22.5 because the erasure path is what the chain-hashes-opaque-ids rule
     * exists to protect.
     */
    public function test_every_case_defends_a_phase_35_section(): void
    {
        $permitted = [...self::DELIVERABLES, '8.22.5', '8.5.14'];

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
     * tidy-up is most tempted by: they document a mistake rather than an
     * anticipated attack, so they read like notes. They are the opposite — the
     * only cases here with evidence behind them.
     */
    public function test_the_cases_recording_shipped_defects_are_present(): void
    {
        $ids = array_map(static fn (array $case): string => $case['id'], $this->corpus());

        foreach (self::SHIPPED_DEFECTS as $id) {
            $this->assertContains(
                $id,
                $ids,
                $id.' records a defect that reached a commit; the corpus is append-only (SPEC 9.4)',
            );
        }
    }

    /**
     * The `data_protection` cases, read from disk.
     *
     * @return list<array{id: string, category: string, defends: string, expect: string, note: string}>
     */
    private function cases(): array
    {
        $cases = [];

        foreach ($this->corpus() as $case) {
            if ($case['category'] !== 'data_protection') {
                continue;
            }

            $cases[] = $case;
        }

        $this->assertGreaterThanOrEqual(
            12,
            count($cases),
            'Phase 35 appended twelve `data_protection` cases; the corpus is append-only (SPEC 9.4)',
        );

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
