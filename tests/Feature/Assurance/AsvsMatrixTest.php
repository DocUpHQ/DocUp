<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Assurance;

use App\Console\Commands\AsvsCommand;
use Illuminate\Support\Facades\Artisan;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/**
 * The ASVS 5.0.0 conformance matrix is a CI gate (§9.3.1, §9.4, §17 Phase 37).
 *
 * 🛑 **Phase 37's exit criterion is that every applicable requirement maps to
 * a passing test identifier or a signed compensating control, PUBLISHED.** The
 * publishing half is the easy half. The hard half is that it stays true: a
 * matrix nobody verifies decays the first time a test is renamed, and a decayed
 * matrix is worse than no matrix, because it is published and believed.
 *
 * So `docup:asvs --check` runs here, in CI, on every push - not as a release
 * ritual. The command does the work; this file is what makes it unskippable,
 * plus the assertions about the matrix that a checker cannot make about
 * itself: that the target set is the one §9.3.1 names, that requirement prose
 * is absent, and that the honest dispositions have not quietly become
 * optimistic ones.
 */
final class AsvsMatrixTest extends TestCase
{
    private const string MATRIX = __DIR__.'/../../../resources/assurance/asvs-matrix.yaml';

    private const string INDEX = __DIR__.'/../../../resources/assurance/asvs-5.0.0.json';

    /**
     * 🛑 The gate itself: the command passes.
     *
     * Every failure mode is the command's to describe, which is why this
     * assertion is one line and the command's output is the message. If this
     * fails, read it - it names the requirement and what is wrong with it.
     */
    public function test_the_matrix_passes_its_own_check(): void
    {
        $output = new BufferedOutput;

        $status = Artisan::call('docup:asvs', ['--check' => true], $output);

        $this->assertSame(
            0,
            $status,
            "the ASVS matrix check failed:\n".$output->fetch(),
        );
    }

    /**
     * 🛑 The target set is the one §9.3.1 names, computed from the standard.
     *
     * "Target OWASP ASVS 5.0.0 Level 2, with Level 3 on file handling,
     * authorisation, sandboxing and security logging." In 5.0.0 a level is the
     * LOWEST at which a requirement applies, so L2 means all 253 L1 and L2
     * requirements; the Level 3 areas add 16, for 269.
     *
     * The count is asserted so that lowering the target would be a visible
     * change to a committed number rather than a quiet edit to a YAML key -
     * §6's "no lowering a gate to make a phase pass" applied to the gate that
     * measures all the others.
     */
    public function test_the_target_set_is_the_specified_one(): void
    {
        $matrix = $this->matrix();

        /** @var array{level: int, level_3_chapters: array<string, string>, level_3_requirements: array<string, string>} $target */
        $target = $matrix['target'];

        $this->assertSame(2, $target['level']);

        $this->assertSame(
            ['V5', 'V8', 'V16'],
            array_keys($target['level_3_chapters']),
            'the Level 3 chapters are no longer file handling, authorisation and security logging',
        );

        /*
         * 🛑 Sandboxing is named requirement by requirement because ASVS 5.0.0
         * HAS NO SANDBOXING CHAPTER. Taking all of V15 at L3 would pull in
         * V15.4's Safe Concurrency set, which is about shared objects in
         * multi-threaded code - something this matrix cannot evidence, so
         * claiming it would be claiming something untrue.
         */
        $this->assertSame(
            ['V13.3.3', 'V15.1.4', 'V15.1.5', 'V15.2.4', 'V15.2.5'],
            array_keys($target['level_3_requirements']),
        );

        $index = $this->index();

        $l1l2 = array_filter(
            $index['requirements'],
            static fn (array $requirement): bool => $requirement['level'] <= 2,
        );

        $this->assertCount(253, $l1l2, 'the published standard no longer has 253 L1+L2 requirements');
        $this->assertCount(345, $index['requirements'], 'the published standard no longer has 345 requirements');

        $this->assertCount(
            269,
            $matrix['requirements'],
            'the matrix no longer has 269 rows; if the target set genuinely changed, change this '
            .'number in the same commit and say why - do not let coverage drift silently',
        );
    }

    /**
     * 🛑 Requirement PROSE is not in this repository, and that is deliberate.
     *
     * A copied paraphrase of the standard would be a second source of truth
     * that goes stale, and it would make every row twice as long while adding
     * nothing a reader cannot get from the standard itself. What makes a row
     * reviewable is its own one-line claim in DocUp's words - which is why the
     * checker requires one on every row.
     *
     * Asserted by shape: the standard's requirements all begin "Verify that",
     * so a matrix containing that phrase has started copying them.
     */
    public function test_the_standards_prose_is_not_copied_into_the_repository(): void
    {
        $source = (string) file_get_contents(self::MATRIX);

        $this->assertStringNotContainsString(
            'Verify that',
            $source,
            'the matrix has begun copying the standard\'s requirement text, which creates a '
            .'second source of truth that goes stale',
        );

        $index = (string) file_get_contents(self::INDEX);

        $this->assertStringNotContainsString('Verify that', $index);

        // And the provenance is recorded, so a reader can check the index.
        foreach (['$source_commit', '$source_published', '$licence'] as $field) {
            $this->assertStringContainsString($field, $index, 'the index no longer records '.$field);
        }
    }

    /**
     * 🛑 Every compensating control still says what is NOT covered.
     *
     * The failure mode for a compensating control is not that it is missing -
     * the checker catches that. It is that it is written to sound like
     * compliance: adjacent controls listed as though they answered the
     * requirement, with the gap never stated. A reader cannot accept a risk
     * they have not been shown.
     *
     * So each control's text must be substantial, and the matrix's own header
     * must still carry the warning that these were accepted by a maintainer
     * during the build rather than independently reviewed.
     */
    public function test_every_compensating_control_states_what_it_does_not_cover(): void
    {
        $matrix = $this->matrix();

        $compensating = array_filter(
            $matrix['requirements'],
            static fn (array $row): bool => ($row['disposition'] ?? '') === 'compensating',
        );

        $this->assertGreaterThanOrEqual(
            10,
            count($compensating),
            'the number of compensating controls has dropped sharply; a matrix that is suddenly '
            .'almost all `test` rows is more likely to have become optimistic than to have '
            .'become compliant',
        );

        foreach ($compensating as $row) {
            $id = (string) $row['req'];

            $this->assertGreaterThan(
                180,
                strlen((string) $row['control']),
                $id.'\'s control text is too short to state both the control and the gap',
            );

            $this->assertMatchesRegularExpression(
                '/^\d{4}-\d{2}-\d{2}$/',
                (string) $row['accepted_on'],
                $id.'\'s acceptance date is not an ISO date',
            );

            // §15.6 makes the DCO sign-off the attestation, so the row names the
            // commit that carried it: a reader can open it and see who signed.
            $this->assertMatchesRegularExpression(
                '/^[0-9a-f]{7,40}$/',
                (string) $row['accepted_in'],
                $id.'\'s acceptance does not name the commit that carried it',
            );
        }

        $source = (string) file_get_contents(self::MATRIX);

        $this->assertStringContainsString(
            'not an independent review',
            $source,
            'the matrix no longer warns that its compensating controls were accepted by a '
            .'maintainer during the build',
        );

        $this->assertStringContainsString('DCO sign-off', $source);
    }

    /**
     * Every not-applicable row names the surface DocUp does not have.
     *
     * 🛑 "Not applicable" is the cheapest way to make a matrix look complete.
     * The reason has to be a reason - long enough to be an argument, not a
     * shrug - because this is the disposition a reviewer should distrust most.
     */
    public function test_every_exclusion_argues_its_case(): void
    {
        $matrix = $this->matrix();

        $excluded = array_filter(
            $matrix['requirements'],
            static fn (array $row): bool => ($row['disposition'] ?? '') === 'not_applicable',
        );

        foreach ($excluded as $row) {
            $this->assertGreaterThan(
                80,
                strlen((string) $row['reason']),
                (string) $row['req'].'\'s N/A reason is a shrug rather than an argument',
            );
        }
    }

    /**
     * 🛑 A `test` row cites at least one test, and in a legal form.
     *
     * The checker verifies that the cited tests exist. This verifies the
     * citation GRAMMAR, which is the thing that would let a plausible-looking
     * but unverifiable citation through: a bare class name, a Pest test
     * description, a `::` with nothing after it.
     */
    public function test_every_citation_is_in_a_legal_form(): void
    {
        $matrix = $this->matrix();

        foreach ($matrix['requirements'] as $row) {
            /** @var list<string> $tests */
            $tests = $row['tests'] ?? [];

            foreach ($tests as $citation) {
                $this->assertMatchesRegularExpression(
                    '#^tests/[\w/]+Test\.php(::test_\w+)?$#',
                    $citation,
                    (string) $row['req'].' cites `'.$citation.'`, which is neither '
                    .'`tests/path/ToTest.php::test_method` nor a whole architecture file',
                );

                if (! str_contains($citation, '::')) {
                    $this->assertStringStartsWith(
                        'tests/Arch/',
                        $citation,
                        (string) $row['req'].' cites a whole file that is not an architecture '
                        .'file; only those have no named methods to cite',
                    );
                }
            }
        }
    }

    /**
     * 🛑 The check refuses a test named in prose and a test cited twice. A
     * citation in a note is never resolved, so one was lost there unnoticed,
     * and a repeated one counts one piece of evidence as two (RM-783, B41-11).
     */
    public function test_the_check_refuses_a_prose_citation_and_a_repeated_one(): void
    {
        $command = new \ReflectionClass(AsvsCommand::class);
        $instance = $command->newInstanceWithoutConstructor();

        $rows = [
            'V9.9.1' => [
                'note' => 'see tests/Feature/UuidKeyTest.php::test_find_and_where_in_resolve_canonical_strings',
                'tests' => ['tests/A/BTest.php::test_c', 'tests/A/BTest.php::test_c'],
            ],
            'V9.9.2' => ['claim' => 'Words about tests, and tests/ as a folder.', 'tests' => ['tests/A/BTest.php::test_c']],
        ];

        $this->assertSame(['V9.9.1 -> note'], $command->getMethod('citationsInProse')->invoke($instance, $rows));
        $this->assertSame(['V9.9.1 -> tests/A/BTest.php::test_c'], $command->getMethod('repeatedCitations')->invoke($instance, $rows));
    }

    /**
     * @return array{target: array<string, mixed>, requirements: list<array<string, mixed>>, version: string}
     */
    private function matrix(): array
    {
        /** @var array{target: array<string, mixed>, requirements: list<array<string, mixed>>, version: string} $parsed */
        $parsed = Yaml::parseFile(self::MATRIX);

        return $parsed;
    }

    /**
     * @return array{requirements: list<array{id: string, chapter: string, level: int}>}
     */
    private function index(): array
    {
        /** @var array{requirements: list<array{id: string, chapter: string, level: int}>} $decoded */
        $decoded = json_decode(
            (string) file_get_contents(self::INDEX),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        return $decoded;
    }
}
