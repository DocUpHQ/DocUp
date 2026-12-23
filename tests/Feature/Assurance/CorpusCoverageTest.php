<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Assurance;

use Tests\Support\AbuseCorpus;
use Tests\TestCase;

/**
 * 🛑 §17's Phase 37 criterion: "the abuse corpus ... gates CI".
 *
 * The corpus is a commitment made before any production code existed, and
 * §9.4 requires every security-critical phase to append a named case to it.
 * Hundreds of cases say nothing until something asks whether each one is
 * *driven* by anything.
 *
 * Most were. Measured, **40 cases across seven families were run by
 * nothing**, including all ten `sandbox` cases that the same criterion names.
 * The behaviour was covered: `SandboxRefusalsTest` fires a fork bomb at the
 * sandbox. What was missing was any connection between the test and the case,
 * which has two costs.
 *
 * The first is that a case can be appended and never driven, and the suite
 * still reports green — an attack written down and filed as if it were
 * defended. The second is the one that had already happened: with nothing
 * reading them, four of the six `config` expectations had drifted to
 * identifiers the application cannot produce (`config.max_depth_exceeded`
 * against a shipped `config.too_deep`). 🛑 The family with no driver was the
 * family with the wrong expectations. That is not a coincidence; it is the
 * mechanism, and it is why this file exists.
 *
 * What "claimed" means here is deliberately mechanical, because a gate that
 * needs judgement is a gate that gets argued with: either the case's
 * identifier appears literally in a test file, or a test file enumerates its
 * whole family. Both are visible to a reader and to grep. Neither can be
 * satisfied by intending to write the test.
 */
final class CorpusCoverageTest extends TestCase
{
    /**
     * 🛑 RM-738: families a family filter may not claim. Their drivers each
     * skip some inputs or only check that an expectation is a known word,
     * so "this file filters the family" said nothing about whether a given
     * case was run. Each case in them is named, in code, by the test that
     * proves it.
     */
    private const array NAMED_ONLY = ['runner', 'host', 'header', 'authz', 'reader', 'redirect', 'path'];

    /**
     * 🛑 Every case is driven by something.
     *
     * @see self::claims() for what counts as driving one
     */
    public function test_every_corpus_case_is_claimed_by_a_test(): void
    {
        [$literal, $families] = self::claims();

        $unclaimed = [];

        foreach (AbuseCorpus::all() as $case) {
            $id = (string) $case['id'];
            $category = (string) $case['category'];

            if (isset($literal[$id]) || (isset($families[$category]) && ! in_array($category, self::NAMED_ONLY, true))) {
                continue;
            }

            $unclaimed[] = $id.' ('.$category.', defends §'.$case['defends'].')';
        }

        $this->assertSame([], $unclaimed, implode("\n", array_merge(
            ['These abuse-corpus cases are driven by no test:'],
            $unclaimed,
            [
                '',
                'Name the case in the test that defends it:',
                "    \$this->assertSame('...', AbuseCorpus::expect('case-001'));",
                'or have one test enumerate the family. A case nothing runs is an',
                'attack written down and filed as though it were defended (§9.4).',
            ],
        )));
    }

    /**
     * 🛑 Every identifier-shaped expectation names a refusal the application
     * can actually produce.
     *
     * The generalisation of two checks that already existed for `archive` and
     * `git_url` alone (`ArchitectureTest`), and the one that would have caught
     * the `config` drift six phases earlier. An expectation naming an
     * identifier nothing emits can never pass, so a case carrying one is not a
     * test waiting to be written — it is a test that would fail the day
     * somebody wrote it.
     *
     * Identifier-shaped is `family.reason`: the corpus also expects HTTP
     * statuses, prose and structured outcomes, and those are each the right
     * answer for the case that carries them.
     */
    public function test_every_expected_identifier_is_one_the_application_emits(): void
    {
        $emitted = self::identifiersEmittedByTheApplication();
        $unknown = [];

        foreach (AbuseCorpus::all() as $case) {
            $expect = is_string($case['expect'] ?? null) ? trim($case['expect']) : '';

            if (preg_match('/^[a-z][a-z0-9_]*\.[a-z][a-z0-9_.]*$/', $expect) !== 1) {
                continue;
            }

            if (! in_array($expect, $emitted, true)) {
                $unknown[] = $case['id'].' expects ['.$expect.']';
            }
        }

        $this->assertSame([], $unknown, implode("\n", array_merge(
            ['These corpus cases expect an identifier no code in app/ produces:'],
            $unknown,
            ['', 'Either the application lost a refusal, or the corpus names one it never had.'],
        )));
    }

    /**
     * 🛑 The corpus never shrinks.
     *
     * §9.4 calls it permanent and append-only, and `config/docup.php` carries
     * the floor so that the `thresholds` CI job — which fails when a committed
     * number decreases — covers it like every other gate. A case deleted to
     * make a phase pass is the exact failure that rule exists for.
     */
    public function test_the_corpus_has_not_shrunk(): void
    {
        $floor = (int) config('docup.gates.security_critical.corpus_min_cases');

        $this->assertGreaterThan(0, $floor, 'docup.gates.security_critical.corpus_min_cases is not configured');

        // Equal, so a removed case cannot hide under a loose floor (RM-780, B71-1).
        $this->assertSame(
            $floor,
            count(AbuseCorpus::all()),
            'the abuse corpus and the committed floor differ. Fewer cases: §9.4 says it is append-only. '
            .'More: raise corpus_min_cases in config/docup.php in the same commit that adds them.',
        );
    }

    /** Each case is a usable record: a unique identifier, a family, a requirement, an expectation. */
    public function test_every_case_is_well_formed(): void
    {
        $seen = [];

        foreach (AbuseCorpus::all() as $case) {
            foreach (['id', 'category', 'defends', 'expect'] as $field) {
                $this->assertArrayHasKey($field, $case, 'a corpus case is missing ['.$field.']');
            }

            $id = (string) $case['id'];

            $this->assertMatchesRegularExpression(
                '/^[a-z][a-z0-9_]*-\d{3}$/',
                $id,
                "corpus id [{$id}] is not family-NNN",
            );

            $this->assertSame(
                (string) $case['category'],
                (string) preg_replace('/-\d{3}$/', '', $id),
                "corpus case [{$id}] is filed under category [{$case['category']}]",
            );

            $this->assertArrayNotHasKey($id, $seen, "corpus id [{$id}] is used twice");
            $seen[$id] = true;

            $this->assertMatchesRegularExpression(
                '/^\d+(\.\d+)+/',
                (string) $case['defends'],
                "corpus case [{$id}] does not cite a requirement",
            );
        }
    }

    /**
     * Within a family the numbers run 001..N with no gaps.
     *
     * A gap is the shape a deleted case leaves. Append-only means the next
     * case takes the next number, so a missing one is either a deletion or a
     * case that was written, numbered and never committed — and both are worth
     * a failing test rather than a shrug.
     */
    public function test_no_family_has_a_gap_where_a_case_was_removed(): void
    {
        $families = [];

        foreach (AbuseCorpus::all() as $case) {
            $families[(string) $case['category']][] = (int) substr((string) $case['id'], -3);
        }

        foreach ($families as $family => $numbers) {
            sort($numbers);

            $this->assertSame(
                range(1, count($numbers)),
                $numbers,
                "the [{$family}] family is numbered ".implode(',', $numbers)
                .' — a gap is where a case used to be (§9.4 is append-only)',
            );
        }
    }

    /**
     * What counts as a test claiming a case.
     *
     * @return array{array<string, true>, array<string, true>}
     */
    private static function claims(): array
    {
        $literal = [];
        $families = [];

        foreach (self::everyTestSource() as $source) {
            foreach (AbuseCorpus::all() as $case) {
                if (str_contains($source, (string) $case['id'])) {
                    $literal[(string) $case['id']] = true;
                }
            }

            /*
             * A family driver either filters the decoded corpus on
             * `['category']` — the form nineteen suites predating
             * `AbuseCorpus` use — or asks for the family by name.
             */
            foreach (['/\[\'category\'\][^\n]*/', "/ofCategory\('[a-z_]+'\)/"] as $pattern) {
                if (preg_match_all($pattern, $source, $matches) === 0) {
                    continue;
                }

                foreach ($matches[0] as $hit) {
                    preg_match_all("/'([a-z][a-z0-9_]*)'/", $hit, $names);

                    foreach ($names[1] as $name) {
                        $families[$name] = true;
                    }
                }
            }
        }

        return [$literal, $families];
    }

    /**
     * Every test file's source.
     *
     * Not `testSources()`: Pint's `php_unit_method_casing` renames ANY method
     * in a test class whose name begins with `test`, private helpers included,
     * so that spelling became `test_sources()` on the first `pint --dirty` and
     * the caller stopped resolving.
     *
     * Excludes `_generated`, which holds built fixtures rather than tests, and
     * is where a case id could appear without any test having asserted a thing.
     *
     * @return list<string>
     */
    private static function everyTestSource(): array
    {
        $sources = [];

        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(base_path('tests'), \FilesystemIterator::SKIP_DOTS),
        );

        /** @var \SplFileInfo $file */
        foreach ($files as $file) {
            $path = str_replace('\\', '/', $file->getPathname());

            if ($file->getExtension() !== 'php' || str_contains($path, '/_generated/')) {
                continue;
            }

            $sources[] = self::withoutComments((string) file_get_contents($path));
        }

        return $sources;
    }

    /**
     * 🛑 RM-738: the code alone. A case named only in a docblock, or in an
     * unrelated file's comment, was counted as driven; prose drives nothing.
     */
    private static function withoutComments(string $source): string
    {
        $code = '';

        foreach (token_get_all($source) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            $code .= is_array($token) ? $token[1] : $token;
        }

        return $code;
    }

    /**
     * Every `family.reason` literal anywhere in `app/`.
     *
     * Read from the source rather than from a list of enums, because the
     * identifiers are assembled in several places — some are enum values
     * prefixed at the call site, some are catalogue keys — and a check that
     * knew about only the enums would miss the ones a catalogue carries.
     *
     * @return list<string>
     */
    private static function identifiersEmittedByTheApplication(): array
    {
        $identifiers = [];

        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(base_path('app'), \FilesystemIterator::SKIP_DOTS),
        );

        /** @var \SplFileInfo $file */
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $source = (string) file_get_contents($file->getPathname());

            preg_match_all(
                '/[\'"]([a-z][a-z0-9_]*\.[a-z][a-z0-9_.]*)[\'"]/',
                $source,
                $matches,
            );

            foreach ($matches[1] as $identifier) {
                $identifiers[$identifier] = true;
            }
        }

        return array_keys($identifiers);
    }
}
