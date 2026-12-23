<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Composition;

use App\Access\AccessReason;
use App\Composition\CompositionRejection;
use Tests\Feature\Access\PolicyCorpusTest;
use Tests\Feature\Builds\BuildIdentityTest;
use Tests\Feature\Serving\ComponentCeilingServingTest;
use Tests\TestCase;

/**
 * 🛑 §9.4: a security-critical phase appends named cases to the permanent abuse
 * corpus, and this is the gate that stops them becoming decoration.
 *
 * Modelled on {@see PolicyCorpusTest}, which says why each
 * of these assertions exists. Three things are checked:
 *
 * 1. **Every `composition` case names an outcome the code can produce.** A case
 *    expecting an identifier nothing emits fails much later, as a confusing
 *    mismatch inside a dataset, long after the rename that caused it.
 * 2. **Every case has a live proof by name, and every proof covers a case.**
 *    Both directions: a case with no test is a promise, and a proof mapped to
 *    nothing is a case somebody will write again.
 * 3. **A case appended now may not be coarse.** Phase 00's `reject` predates
 *    every identifier in the product; §9.4's rule 3 asks a new case for a status
 *    code or a stable identifier, and a corpus of vague expectations passes
 *    against almost any behaviour.
 *
 * 🛑 The map is read through reflection and the corpus from disk, for the reason
 * `PolicyCorpusTest` records: Larastan folds a constant-array lookup by a
 * literal key to a literal type, so an assertion written over the constant
 * directly is one the analyser can evaluate — and an assertion the analyser can
 * evaluate is an assertion that cannot fail.
 */
final class ComponentCeilingCorpusTest extends TestCase
{
    /**
     * Each `composition` corpus case and the test that proves it.
     *
     * @var array<string, array{0: class-string, 1: string}>
     */
    private const array PROVEN_BY = [
        'composition-001' => [
            ComponentCeilingServingTest::class,
            'test_a_restricted_component_is_not_served_to_an_anonymous_reader',
        ],
        'composition-002' => [
            ComponentCeilingServingTest::class,
            'test_a_restricted_component_refuses_a_member_and_names_the_ceiling',
        ],
        'composition-003' => [
            ComponentCeilingServingTest::class,
            'test_a_mount_whose_ceiling_is_missing_from_the_manifest_fails_closed',
        ],
        'composition-004' => [
            ComponentCeilingServingTest::class,
            'test_an_offline_download_applies_the_primary_mounts_ceiling',
        ],
        'composition-005' => [
            ComponentCeilingServingTest::class,
            'test_the_analytics_beacon_applies_the_component_ceiling',
        ],
        'composition-006' => [
            ComponentCeilingServingTest::class,
            'test_the_addons_payload_applies_the_component_ceiling',
        ],
        'composition-007' => [
            ComponentCeilingServingTest::class,
            'test_the_withdrawn_subrequest_endpoint_answers_nobody',
        ],
        'composition-008' => [
            ComponentCeilingServingTest::class,
            'test_the_cross_reference_namespace_applies_the_component_ceiling',
        ],
        'composition-009' => [
            ComponentCeilingServingTest::class,
            'test_the_policy_simulator_applies_the_component_ceiling',
        ],
        'composition-010' => [
            ComponentCeilingServingTest::class,
            'test_the_index_takes_the_ceiling_from_the_published_manifest',
        ],
        'composition-011' => [
            OrganisationOwnedMountTest::class,
            'test_the_api_refuses_an_organisation_owned_mount_without_a_grant',
        ],
        'composition-012' => [
            CeilingLooseningTest::class,
            'test_loosening_a_ceiling_unpublishes_the_version_it_would_declassify',
        ],
        'composition-013' => [
            OrganisationOwnedMountTest::class,
            'test_an_upload_never_writes_a_component_another_project_mounts',
        ],
        'composition-014' => [
            PathRuleReconfirmationTest::class,
            'test_the_api_refuses_an_unconfirmed_mount_change_and_accepts_a_confirmed_one',
        ],
        'composition-015' => [
            ComponentCeilingServingTest::class,
            'test_the_composition_names_only_the_components_the_reader_may_read',
        ],
        'composition-016' => [
            ComponentCeilingServingTest::class,
            'test_a_mount_that_narrows_the_version_keeps_its_composition_from_a_reader_it_refuses',
        ],
        'composition-017' => [
            ComponentCeilingServingTest::class,
            'test_the_page_data_names_no_component_the_reader_may_not_open',
        ],
        'composition-018' => [
            BuildIdentityTest::class,
            'test_a_composed_build_is_never_reused_as_one_components',
        ],
        'composition-019' => [
            ComponentCeilingServingTest::class,
            'test_a_component_tightened_after_publishing_stays_closed_when_the_project_opens',
        ],
    ];

    /** 🛑 Every case's `expect` is something this product can actually answer. */
    public function test_every_case_expects_something_the_code_can_produce(): void
    {
        $known = [
            /*
             * The statuses §8.12.23 permits a refusal to be, and the one the
             * controls assert. Listed rather than pattern-matched so that a
             * typo — `4040`, `403` — is still caught.
             */
            '401', '404', '200',
            /*
             * The beacon's refusal is the ABSENCE of a header rather than a
             * status: it answers 204 either way, which is the oracle defence
             * {@see \App\Http\Controllers\Serving\AnalyticsBeaconController}
             * is built around. So the corpus names the observable.
             */
            'no_analytics_header',
            /*
             * Search refuses by leaving a version out of the reader's scope
             * rather than with a status, so the corpus names that observable
             * too (B-02).
             */
            'absent_from_search_scope',
            /* And `/_/composition` leaves out a component the reader may not
             * read rather than refusing the whole document (RM-254). */
            'absent_from_composition',
            /* And the page data leaves one out of its navigation and its
             * cross-reference map (RM-296). */
            'absent_from_page_data',
            /* §8.7.9's reuse has no status: a build is offered to a version or
             * it is not. */
            'not_reused',
            /* And the reason the gate reports when the ceiling is the conjunct
             * that refused, in case a later case asserts on it directly. */
            AccessReason::ComponentMinAccess->value,
            /* §8.7.8's refusal, which is a write-time answer rather than a
             * reader's: the API's 422 carries it (B-03). */
            CompositionRejection::GrantMissing->value,
            /* An upload into a component another project mounts, refused
             * before the ingest (RM-211). */
            CompositionRejection::UploadIntoSharedComponent->value,
            /* §12.3's re-confirmation of the path rules a mount change
             * re-scopes (C-19). */
            CompositionRejection::PathRulesNeedReconfirmation->value,
        ];

        $unknown = [];

        foreach ($this->cases() as $case) {
            if (! in_array($case['expect'], $known, true)) {
                $unknown[] = $case['id'].' expects '.$case['expect'];
            }
        }

        $this->assertSame(
            [],
            $unknown,
            '🛑 §9.4: a corpus case expecting an outcome nothing produces fails later as a '
                .'dataset mismatch: '.implode('; ', $unknown),
        );
    }

    /** 🛑 §9.4's rule 3: a case appended now names its outcome. */
    public function test_no_case_is_coarse(): void
    {
        $coarse = [];

        foreach ($this->cases() as $case) {
            if (in_array($case['expect'], ['reject', 'refuse', 'deny', 'error'], true)) {
                $coarse[] = $case['id'];
            }
        }

        $this->assertSame(
            [],
            $coarse,
            'a case appended now must name its status or identifier: '.implode(', ', $coarse),
        );
    }

    /** 🛑 Every case has a live proof, and every proof covers a case. */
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

        /* And the other direction: a mapping for a case nobody wrote. */
        $ids = array_map(static fn (array $case): string => $case['id'], $this->cases());
        $orphans = array_values(array_diff(array_keys(self::PROVEN_BY), $ids));

        $this->assertSame(
            [],
            $orphans,
            'a proof mapped to no corpus case: '.implode(', ', $orphans),
        );
    }

    /**
     * 🛑 Every case names the requirement it defends (§9.4's rule 2).
     *
     * A case with no `defends` cannot be reviewed, because nobody can tell what
     * a pass means.
     */
    public function test_every_case_names_the_requirement_it_defends(): void
    {
        $undefended = [];

        foreach ($this->cases() as $case) {
            if (trim($case['defends']) === '') {
                $undefended[] = $case['id'];
            }
        }

        $this->assertSame([], $undefended, implode(', ', $undefended));
    }

    /**
     * Reflection, not `method_exists` — see the class note.
     *
     * @param  class-string  $class
     */
    private function methodExists(string $class, string $method): bool
    {
        $names = array_map(
            static fn (\ReflectionMethod $reflected): string => $reflected->getName(),
            (new \ReflectionClass($class))->getMethods(),
        );

        return in_array($method, $names, true);
    }

    /**
     * Every `composition` case, from the file on disk.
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
            if (($case['category'] ?? null) !== 'composition') {
                continue;
            }

            /** @var array{id: string, category: string, defends: string, expect: string, note: string} $case */
            $cases[] = $case;
        }

        $this->assertGreaterThanOrEqual(
            6,
            count($cases),
            'six `composition` cases were appended; the corpus is append-only (§9.4)',
        );

        return $cases;
    }
}
