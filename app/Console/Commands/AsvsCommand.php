<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Operations\AsvsEvidence;
use Illuminate\Console\Command;
use Symfony\Component\Yaml\Yaml;

/**
 * `docup:asvs` - the ASVS 5.0.0 self-assessment check (§9.3.1, §9.4, §17).
 *
 * 🛑 **This is the command that makes Phase 37's exit criterion checkable
 * rather than claimed.** The criterion is that "every applicable ASVS
 * requirement maps to a passing test id or a signed compensating control,
 * published". A matrix nobody verifies decays the moment a test is renamed,
 * and then it is worse than nothing, because it is published and believed.
 *
 * What `--check` fails on, and why each one is a way the matrix could become a
 * lie:
 *
 * - **A requirement in the target set with no row.** The target set is
 *   computed from the published standard's own index, so a requirement cannot
 *   be omitted by forgetting it - only by writing a row that says why.
 * - **A row naming a test that does not exist.** The single most likely decay:
 *   a test is renamed in a refactor and the citation silently becomes
 *   fiction. Every `::method` must be a real method and every whole-file
 *   citation must be a real Pest `arch()` file.
 * - **A compensating control with no acceptance.** §15.6 makes the DCO
 *   sign-off the attestation, so a control with no `accepted_on` and
 *   `accepted_in` was never attested to by anybody.
 * - **An N/A with no reason.** "Not applicable" without a reason is the
 *   cheapest way to make a matrix look complete, and it is the first thing a
 *   reviewer should distrust.
 * - 🛑 **Any ASVS 4.x identifier, anywhere in the file.** §9.3.1: "any 4.x
 *   requirement identifier is stale and MUST NOT appear". 5.0.0 renumbered
 *   every chapter, so a `V2.1.1`-era citation is not merely old, it points at
 *   a different requirement.
 * - **A row outside the target set.** Not an error, but reported: a row for an
 *   L3 requirement DocUp does not target is extra credit, and conflating it
 *   with the target set would overstate coverage.
 *
 * - **With `--evidence`, a cited test that did not pass** (RM-72). The gate's
 *   jobs write JUnit reports and a job of its own judges every citation
 *   against them: passed somewhere and failed nowhere. See AsvsEvidence.
 *
 * It deliberately does NOT run the tests. The release gate does that (§9.4),
 * and a checker that ran the suite could not be the fast, always-on check that
 * catches a renamed method in a pull request.
 */
final class AsvsCommand extends Command
{
    protected $signature = 'docup:asvs
        {--check : Exit non-zero if the matrix is incomplete or cites anything that does not exist}
        {--json : Machine-readable output}
        {--chapter= : Report one chapter only, e.g. V6}
        {--publish : Regenerate the published page from the matrix}
        {--evidence= : A directory of JUnit reports; every cited test must have passed in one and failed in none}';

    protected $description = 'Check the ASVS 5.0.0 self-assessment against the standard and the test suite';

    /**
     * The published standard's own requirement index.
     *
     * Identifiers, chapters, sections and levels - never the prose. A copy of
     * the requirement text in this repository would be a second source of
     * truth that goes stale, and the matrix is reviewable without it because
     * every row carries its own claim in DocUp's words.
     */
    private const string INDEX = 'resources/assurance/asvs-5.0.0.json';

    private const string MATRIX = 'resources/assurance/asvs-matrix.yaml';

    /**
     * The published page.
     *
     * 🛑 GENERATED from the matrix rather than written beside it. Phase 37's
     * exit criterion requires the mapping to be published, and a page
     * maintained by hand alongside a YAML file is two sources of truth that
     * will disagree - at which point the published one is the one a buyer
     * reads and the wrong one. `AssurancePageTest` asserts that the committed
     * page is byte-identical to what this command generates, so the only way
     * to change the page is to change the matrix.
     */
    private const string PAGE = 'docs/operator/docs/asvs.md';

    /**
     * 🛑 The 4.x identifier pattern, as a denylist of CHAPTER numbers.
     *
     * ASVS 4.x chapters ran V1-V14 with entirely different meanings - 4.x's
     * V2 was Authentication, 5.0.0's V2 is Validation and Business Logic. The
     * identifiers therefore cannot be told apart by shape, only by context,
     * which is why the check looks for the one thing 4.x had and 5.0.0 does
     * not: a `V4.x` section numbering that no longer exists in the index.
     */
    private const string STALE_PATTERN = '/\bV(?:[1-9]|1[0-7])\.\d+\.\d+\b/';

    /** Check the ASVS 5.0.0 self-assessment against the standard and the test suite (§9.3.1). */
    public function handle(): int
    {
        $index = $this->index();
        $matrix = $this->matrix();

        if ($index === null || $matrix === null) {
            return self::FAILURE;
        }

        $target = $this->targetSet($index, $matrix);
        $rows = $this->rows($matrix);

        $problems = [
            'missing' => $this->missingRequirements($target, $rows),
            'duplicate' => $this->duplicateRows($matrix),
            'unresolved' => $this->unresolvedCitations($rows),
            'unaccepted' => $this->unacceptedControls($rows),
            'unreasoned' => $this->unreasonedExclusions($rows),
            'stale' => $this->staleIdentifiers($index),
            'malformed' => $this->malformedRows($rows),
            'prose' => $this->citationsInProse($rows),
            'repeated' => $this->repeatedCitations($rows),
        ];

        // RM-72: existing is not passing. With the gate's JUnit reports, a
        // citation that never ran, or only ever skipped, is a problem too.
        $evidence = $this->option('evidence');

        if (is_string($evidence) && $evidence !== '') {
            try {
                $problems['unproven'] = AsvsEvidence::fromDirectory($evidence)->unproven($rows);
            } catch (\RuntimeException $e) {
                $this->error('  '.$e->getMessage());

                return self::FAILURE;
            }
        }

        $extra = array_values(array_diff(array_keys($rows), $target));

        $counts = $this->counts($rows, $this->option('chapter'));

        if ($this->option('publish')) {
            $written = $this->publish($matrix, $rows, $counts, $target);

            $this->line('  Wrote '.self::PAGE.' ('.number_format($written).' bytes).');
        }

        if ($this->option('json')) {
            $this->line((string) json_encode([
                'version' => $matrix['version'] ?? null,
                'target' => count($target),
                'rows' => count($rows),
                'counts' => $counts,
                'outside_target_set' => $extra,
                'problems' => array_filter($problems),
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } else {
            $this->report($target, $rows, $counts, $extra, $problems);
        }

        $failed = array_filter($problems) !== [];

        return $failed && $this->option('check') ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Every requirement DocUp targets, per §9.3.1 and the matrix's own header.
     *
     * 🛑 Computed from the standard's index and the matrix's declared target,
     * never enumerated by hand. In ASVS 5.0.0 a requirement's level is the
     * LOWEST level at which it applies, so "target L2" means every L1 and L2
     * requirement - 253 of the 345 - plus the named Level 3 areas.
     *
     * @param  array{requirements: list<array{id: string, chapter: string, level: int}>}  $index
     * @param  array<string, mixed>  $matrix
     * @return list<string>
     */
    private function targetSet(array $index, array $matrix): array
    {
        /** @var array{level?: int, level_3_chapters?: array<string, string>, level_3_requirements?: array<string, string>} $target */
        $target = $matrix['target'] ?? [];

        $level = (int) ($target['level'] ?? 2);
        $chapters = array_keys($target['level_3_chapters'] ?? []);
        $named = array_keys($target['level_3_requirements'] ?? []);

        $set = [];

        foreach ($index['requirements'] as $requirement) {
            $applies = $requirement['level'] <= $level
                || (in_array($requirement['chapter'], $chapters, true) && $requirement['level'] <= 3)
                || in_array($requirement['id'], $named, true);

            if ($applies) {
                $set[] = $requirement['id'];
            }
        }

        return $set;
    }

    /**
     * Requirements in the target set with no row at all.
     *
     * @param  list<string>  $target
     * @param  array<string, array<string, mixed>>  $rows
     * @return list<string>
     */
    private function missingRequirements(array $target, array $rows): array
    {
        return array_values(array_diff($target, array_keys($rows)));
    }

    /**
     * 🛑 Two rows for one requirement, which `$rows` would otherwise hide.
     *
     * The rows are keyed by identifier, so a duplicate silently wins and the
     * losing row - possibly the honest `compensating` one - disappears from
     * the published matrix while still sitting in the file.
     *
     * @param  array<string, mixed>  $matrix
     * @return list<string>
     */
    private function duplicateRows(array $matrix): array
    {
        /** @var list<array{req?: string}> $raw */
        $raw = $matrix['requirements'] ?? [];

        $seen = [];
        $duplicates = [];

        foreach ($raw as $row) {
            $id = $row['req'] ?? null;

            if (! is_string($id)) {
                continue;
            }

            if (isset($seen[$id])) {
                $duplicates[] = $id;
            }

            $seen[$id] = true;
        }

        return array_values(array_unique($duplicates));
    }

    /**
     * Every cited test that does not exist.
     *
     * 🛑 The most important check in this command, because it is the one that
     * fires in ordinary development: somebody renames a test in a refactor and
     * the matrix keeps citing the old name. Two legal forms, both verified -
     * `path::method`, where the method must appear in the file, and a bare
     * `tests/Arch/*.php` path, which must exist and contain at least one
     * `arch()` expectation (a Pest architecture file has no named methods, so
     * there is nothing finer to cite).
     *
     * @param  array<string, array<string, mixed>>  $rows
     * @return list<string>
     */
    private function unresolvedCitations(array $rows): array
    {
        $unresolved = [];
        $sources = [];

        foreach ($rows as $id => $row) {
            /** @var list<string> $tests */
            $tests = $row['tests'] ?? [];

            foreach ($tests as $citation) {
                [$path, $method] = array_pad(explode('::', $citation, 2), 2, null);

                $absolute = base_path((string) $path);

                if (! is_file($absolute)) {
                    $unresolved[] = $id.' -> '.$citation.' (file missing)';

                    continue;
                }

                $source = $sources[$path] ??= (string) file_get_contents($absolute);

                if ($method === null) {
                    // A whole-file citation: it must be an architecture file
                    // that actually asserts something.
                    if (! str_contains($source, 'arch()')) {
                        $unresolved[] = $id.' -> '.$citation.' (whole-file citation with no arch() expectation)';
                    }

                    continue;
                }

                if (! str_contains($source, 'function '.$method.'(')) {
                    $unresolved[] = $id.' -> '.$citation.' (method missing)';
                }
            }
        }

        return $unresolved;
    }

    /**
     * Compensating controls and gaps with no acceptance recorded. A gap is
     * accepted too: somebody decided to ship without it, and the row says who.
     *
     * §15.6 makes the DCO sign-off the attestation and the row records which
     * commit carried it. A control with no `accepted_on` and `accepted_in` was
     * attested to by nobody.
     *
     * @param  array<string, array<string, mixed>>  $rows
     * @return list<string>
     */
    private function unacceptedControls(array $rows): array
    {
        $unaccepted = [];

        foreach ($rows as $id => $row) {
            if (! in_array($row['disposition'] ?? '', ['compensating', 'gap'], true)) {
                continue;
            }

            foreach (['control', 'accepted_on', 'accepted_in'] as $field) {
                if (! is_string($row[$field] ?? null) || trim((string) $row[$field]) === '') {
                    $unaccepted[] = $id.' (no '.$field.')';
                }
            }
        }

        return $unaccepted;
    }

    /**
     * `not_applicable` rows with no reason.
     *
     * 🛑 The cheapest way to make a matrix look complete is to mark things N/A
     * and move on, which is why this is a failure rather than a warning.
     *
     * @param  array<string, array<string, mixed>>  $rows
     * @return list<string>
     */
    private function unreasonedExclusions(array $rows): array
    {
        $unreasoned = [];

        foreach ($rows as $id => $row) {
            if (($row['disposition'] ?? '') !== 'not_applicable') {
                continue;
            }

            if (! is_string($row['reason'] ?? null) || trim((string) $row['reason']) === '') {
                $unreasoned[] = $id;
            }
        }

        return $unreasoned;
    }

    /**
     * A test named in a row's prose rather than under `tests:`.
     *
     * Only `tests:` is resolved and run, so a test named in a claim or a
     * reason can be renamed or deleted and the row still reads as evidenced
     * (RM-783, B41-11). Cite it under `tests:`, or describe it in words.
     *
     * @param  array<string, array<string, mixed>>  $rows
     * @return list<string>
     */
    private function citationsInProse(array $rows): array
    {
        $found = [];

        foreach ($rows as $id => $row) {
            foreach (['claim', 'control', 'reason', 'note'] as $field) {
                $text = $row[$field] ?? null;

                if (is_string($text) && preg_match('~\btests/[\w/.-]+\.php::~', $text) === 1) {
                    $found[] = $id.' -> '.$field;
                }
            }
        }

        return $found;
    }

    /**
     * A row that cites the same test twice, which counts one piece of evidence
     * as two (RM-783, B41-11).
     *
     * @param  array<string, array<string, mixed>>  $rows
     * @return list<string>
     */
    private function repeatedCitations(array $rows): array
    {
        $found = [];

        foreach ($rows as $id => $row) {
            /** @var list<string> $tests */
            $tests = $row['tests'] ?? [];

            foreach (array_keys(array_filter(array_count_values($tests), static fn (int $n): bool => $n > 1)) as $citation) {
                $found[] = $id.' -> '.$citation;
            }
        }

        return $found;
    }

    /**
     * 🛑 Any identifier that is not in the 5.0.0 index (§9.3.1).
     *
     * 5.0.0 renumbered every chapter, so a 4.x identifier does not merely look
     * old - it points at a different requirement. `V2.1.1` was Authentication
     * in 4.x and is Validation and Business Logic in 5.0.0, which is exactly
     * the sort of citation that reads as correct and is not.
     *
     * @param  array{requirements: list<array{id: string}>}  $index
     * @return list<string>
     */
    private function staleIdentifiers(array $index): array
    {
        $known = array_column($index['requirements'], 'id');

        $matrix = (string) file_get_contents(base_path(self::MATRIX));

        preg_match_all(self::STALE_PATTERN, $matrix, $matches);

        $stale = array_values(array_unique(array_diff($matches[0], $known)));

        sort($stale);

        return $stale;
    }

    /**
     * Rows whose shape is wrong for their disposition.
     *
     * A `test` row with no tests is the one that matters: it reads as evidence
     * and carries none.
     *
     * @param  array<string, array<string, mixed>>  $rows
     * @return list<string>
     */
    private function malformedRows(array $rows): array
    {
        $malformed = [];

        foreach ($rows as $id => $row) {
            $disposition = $row['disposition'] ?? null;

            if (! in_array($disposition, ['test', 'compensating', 'gap', 'not_applicable'], true)) {
                /*
                 * `get_debug_type` rather than a debug printer: the Pest `php`
                 * preset forbids those outright, and it is right to - a
                 * var_export left in shipped code is how a value's innards
                 * reach a log. The type is what a reader needs anyway, since a
                 * disposition is either one of four strings or a mistake.
                 */
                $malformed[] = $id.' (unknown disposition: '.(
                    is_string($disposition) ? "'".$disposition."'" : get_debug_type($disposition)
                ).')';

                continue;
            }

            if (! is_string($row['claim'] ?? null) || trim((string) $row['claim']) === '') {
                $malformed[] = $id.' (no claim)';
            }

            if ($disposition === 'test' && ($row['tests'] ?? []) === []) {
                $malformed[] = $id.' (disposition `test` with no test identifiers)';
            }
        }

        return $malformed;
    }

    /**
     * Rows by chapter and disposition.
     *
     * @param  array<string, array<string, mixed>>  $rows
     * @return array<string, array<string, int>>
     */
    private function counts(array $rows, ?string $only): array
    {
        $counts = [];

        foreach ($rows as $id => $row) {
            $chapter = explode('.', $id)[0];

            if (is_string($only) && $only !== '' && $chapter !== $only) {
                continue;
            }

            $disposition = (string) ($row['disposition'] ?? 'unknown');

            $counts[$chapter][$disposition] = ($counts[$chapter][$disposition] ?? 0) + 1;
            $counts[$chapter]['total'] = ($counts[$chapter]['total'] ?? 0) + 1;
        }

        uksort($counts, static fn (string $a, string $b): int => (int) substr($a, 1) <=> (int) substr($b, 1));

        return $counts;
    }

    /**
     * @param  list<string>  $target
     * @param  array<string, array<string, mixed>>  $rows
     * @param  array<string, array<string, int>>  $counts
     * @param  list<string>  $extra
     * @param  array<string, list<string>>  $problems
     */
    private function report(array $target, array $rows, array $counts, array $extra, array $problems): void
    {
        $this->newLine();
        $this->line(sprintf(
            '  ASVS %s - %d of %d targeted requirements mapped.',
            (string) config('docup.assurance.asvs_version', '5.0.0'),
            count(array_intersect($target, array_keys($rows))),
            count($target),
        ));
        $this->newLine();

        $rowsOut = [];

        foreach ($counts as $chapter => $byDisposition) {
            $rowsOut[] = [
                $chapter,
                (string) ($byDisposition['total'] ?? 0),
                (string) ($byDisposition['test'] ?? 0),
                (string) ($byDisposition['compensating'] ?? 0),
                (string) ($byDisposition['gap'] ?? 0),
                (string) ($byDisposition['not_applicable'] ?? 0),
            ];
        }

        $this->table(['Chapter', 'Rows', 'Tested', 'Compensating', 'Not met', 'N/A'], $rowsOut);

        if ($extra !== []) {
            $this->newLine();
            $this->line('  <fg=gray>Rows outside the target set (extra credit, not counted): '
                .implode(', ', $extra).'</>');
        }

        $labels = [
            'missing' => 'Targeted requirements with no row',
            'duplicate' => 'Requirements with more than one row',
            'unresolved' => 'Cited tests that do not exist',
            'unproven' => 'Cited tests that never passed in the gate',
            'unaccepted' => 'Compensating controls and gaps with no acceptance',
            'unreasoned' => 'Not-applicable rows with no reason',
            'stale' => 'ASVS identifiers not in the 5.0.0 index (SPEC 9.3.1)',
            'malformed' => 'Rows whose shape is wrong',
            'prose' => 'Tests cited in prose, where nothing checks them',
            'repeated' => 'Rows that cite one test twice',
        ];

        foreach ($problems as $key => $entries) {
            if ($entries === []) {
                continue;
            }

            $this->newLine();
            $this->line('  <fg=red>'.$labels[$key].':</>');

            foreach (array_slice($entries, 0, 20) as $entry) {
                $this->line('    - '.$entry);
            }

            if (count($entries) > 20) {
                $this->line(sprintf('    ... and %d more', count($entries) - 20));
            }
        }

        if (array_filter($problems) === []) {
            $this->newLine();
            $this->line('  <fg=green>Every targeted requirement has a row, every citation resolves,</>');
            $this->line('  <fg=green>every compensating control and gap is accepted, and every exclusion has a reason.</>');
        }

        $this->newLine();
    }

    /**
     * Regenerate the published page from the matrix.
     *
     * 🛑 Deterministic, because `AssurancePageTest` compares the committed
     * page against this output byte for byte. No timestamp, no run id, no
     * "generated on" line - those would make every run produce a different
     * page and the comparison impossible, and a date on a generated page is
     * the date it was generated rather than the date anything was true.
     *
     * @param  array<string, mixed>  $matrix
     * @param  array<string, array<string, mixed>>  $rows
     * @param  array<string, array<string, int>>  $counts
     * @param  list<string>  $target
     * @return int bytes written
     */
    private function publish(array $matrix, array $rows, array $counts, array $target): int
    {
        /** @var array<string, string> $chapters */
        $chapters = $this->chapterNames();

        $contents = implode("\n", [
            ...$this->preamble($matrix, $target),
            ...$this->coverage($counts, $chapters),
            ...$this->sections($rows, $chapters),
        ]);

        file_put_contents(base_path(self::PAGE), $contents);

        return strlen($contents);
    }

    /**
     * The page's opening: what the target is, what each disposition means,
     * and why a compensating control is the reader's to accept.
     *
     * @param  array<string, mixed>  $matrix
     * @param  list<string>  $target
     * @return list<string>
     */
    private function preamble(array $matrix, array $target): array
    {
        $out = [];

        $out[] = '# The ASVS 5.0.0 self-assessment';
        $out[] = '';
        $out[] = '<!-- GENERATED FILE. Do not edit. Run `php artisan docup:asvs --publish`.';
        $out[] = '     The source is `resources/assurance/asvs-matrix.yaml`; this page is';
        $out[] = '     generated from it so the two cannot disagree, and a test asserts it. -->';
        $out[] = '';
        $out[] = "DocUp's own assessment of its security against the OWASP Application Security";
        $out[] = 'Verification Standard (ASVS), requirement by requirement. Use it to decide';
        $out[] = "whether DocUp's controls meet your needs.";
        $out[] = '';
        $out[] = '**DocUp does not claim ASVS Level 2.** Nobody independent has reviewed this';
        $out[] = 'assessment, and no independent penetration test has been done.';
        $out[] = '';
        $out[] = 'The checklist is **OWASP ASVS '.(string) ($matrix['version'] ?? '5.0.0').' Level 2**, with Level 3 on file handling,';
        $out[] = "authorisation, sandboxing and security logging. In 5.0.0, a requirement's level";
        $out[] = 'is the *lowest* level at which it applies, so Level 2 means every Level 1 and';
        $out[] = 'Level 2 requirement: '.count($target).' of the standard\'s 345 in all, once the Level 3 areas';
        $out[] = 'are added.';
        $out[] = '';
        $out[] = 'Every one of them has an entry below, and each entry has one of four results:';
        $out[] = '';
        $out[] = '| Result | What it means |';
        $out[] = '|---|---|';
        $out[] = '| **Tested** | Named tests prove it. CI runs them, and renaming a test fails the matrix check, so an entry cannot quietly become fiction. |';
        $out[] = '| **Compensating** | **Not met as written.** The entry states the control DocUp has instead, what it does *not* cover, and the date it was accepted. |';
        $out[] = '| **Not met** | DocUp does not do this. The entry says what is missing, what limits the effect, and the date that was accepted. |';
        $out[] = '| **Not applicable** | The requirement concerns something DocUp does not have, and the entry says why. |';
        $out[] = '';
        $out[] = '## Before you rely on a compensating control';
        $out[] = '';
        $out[] = "Each control here was written during DocUp's development, and accepted by the";
        $out[] = 'sign-off on its own commit. **That is a maintainer\'s attestation, not an';
        $out[] = 'independent review.** DocUp makes your own compliance possible; it does not';
        $out[] = 'confer it.';
        $out[] = '';
        $out[] = 'So read each control, and decide whether *you* accept it. An entry\'s value is its';
        $out[] = 'reasoning, written out in full for that purpose, not the fact that someone';
        $out[] = 'accepted it.';
        $out[] = '';
        $out[] = 'Requirement text is not reproduced here: read it in the [published';
        $out[] = "standard](https://github.com/OWASP/ASVS). Each entry states its claim in DocUp's";
        $out[] = 'own words instead, so you can check it.';
        $out[] = '';

        return $out;
    }

    /**
     * The coverage table: one row per chapter, then the totals.
     *
     * @param  array<string, array<string, int>>  $counts
     * @param  array<string, string>  $chapters
     * @return list<string>
     */
    private function coverage(array $counts, array $chapters): array
    {
        $out = [];

        $out[] = '## Coverage';
        $out[] = '';
        $out[] = '| Chapter | Requirements | Tested | Compensating | Not met | Not applicable |';
        $out[] = '|---|---|---|---|---|---|';

        $totals = ['total' => 0, 'test' => 0, 'compensating' => 0, 'gap' => 0, 'not_applicable' => 0];

        foreach ($counts as $chapter => $byDisposition) {
            foreach (array_keys($totals) as $key) {
                $totals[$key] += $byDisposition[$key] ?? 0;
            }

            $out[] = sprintf(
                '| %s %s | %d | %d | %d | %d | %d |',
                $chapter,
                $chapters[$chapter] ?? '',
                $byDisposition['total'] ?? 0,
                $byDisposition['test'] ?? 0,
                $byDisposition['compensating'] ?? 0,
                $byDisposition['gap'] ?? 0,
                $byDisposition['not_applicable'] ?? 0,
            );
        }

        $out[] = sprintf(
            '| **Total** | **%d** | **%d** | **%d** | **%d** | **%d** |',
            $totals['total'],
            $totals['test'],
            $totals['compensating'],
            $totals['gap'],
            $totals['not_applicable'],
        );

        $out[] = '';

        return $out;
    }

    /**
     * Every row, under its chapter's heading.
     *
     * @param  array<string, array<string, mixed>>  $rows
     * @param  array<string, string>  $chapters
     * @return list<string>
     */
    private function sections(array $rows, array $chapters): array
    {
        $out = [];

        /*
         * 🛑 Sorted by identifier for the page, not left in the matrix's
         * insertion order.
         *
         * The matrix was written chapter by chapter as each was mapped, so its
         * file order is the order of the work - V5 first, V6 nearly last. That
         * is useful history in the YAML and useless to a reader looking up
         * V1.2.3, who expects V1 before V2 and 2 before 10.
         */
        $ordered = $rows;

        uksort($ordered, static function (string $a, string $b): int {
            $left = array_map('intval', explode('.', ltrim($a, 'V')));
            $right = array_map('intval', explode('.', ltrim($b, 'V')));

            return $left <=> $right;
        });

        $current = null;

        foreach ($ordered as $id => $row) {
            $chapter = explode('.', $id)[0];

            if ($chapter !== $current) {
                $current = $chapter;
                $out[] = '## '.$chapter.' '.($chapters[$chapter] ?? '');
                $out[] = '';
            }

            array_push($out, ...$this->rowSection($id, $row));
        }

        return $out;
    }

    /**
     * One requirement's section: its disposition and level, its claim, and
     * whichever of the control, the reason, the note and the evidence it has.
     *
     * @param  array<string, mixed>  $row
     * @return list<string>
     */
    private function rowSection(string $id, array $row): array
    {
        $out = [];

        $out[] = '### '.$id;
        $out[] = '';
        $out[] = '**'.$this->label((string) $row['disposition']).'** · Level '
            .(string) ($row['level'] ?? '?');
        $out[] = '';
        $out[] = $this->flatten((string) $row['claim']);
        $out[] = '';

        if (is_string($row['control'] ?? null)) {
            $out[] = (($row['disposition'] ?? '') === 'gap' ? '**What limits the effect.** ' : '**The control instead.** ')
                .$this->flatten((string) $row['control']);
            $out[] = '';
            $out[] = '*Accepted '.(string) $row['accepted_on'].' in '
                .(string) $row['accepted_in'].'.*';
            $out[] = '';
        }

        if (is_string($row['reason'] ?? null)) {
            $out[] = '**Why it does not apply.** '.$this->flatten((string) $row['reason']);
            $out[] = '';
        }

        if (is_string($row['note'] ?? null)) {
            $out[] = '**Note.** '.$this->flatten((string) $row['note']);
            $out[] = '';
        }

        /** @var list<string> $tests */
        $tests = $row['tests'] ?? [];

        if ($tests !== []) {
            $out[] = '<details><summary>Evidence ('.count($tests).')</summary>';
            $out[] = '';

            foreach ($tests as $citation) {
                $out[] = '- `'.$citation.'`';
            }

            $out[] = '';
            $out[] = '</details>';
            $out[] = '';
        }

        return $out;
    }

    /**
     * Fold a YAML folded-scalar claim onto one line.
     *
     * The matrix wraps its prose for review; the page should not inherit the
     * wrap points, which are an artefact of a text editor and not of meaning.
     */
    private function flatten(string $text): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $text));
    }

    private function label(string $disposition): string
    {
        return match ($disposition) {
            'test' => 'Tested',
            'compensating' => 'Compensating control',
            'gap' => 'Not met',
            'not_applicable' => 'Not applicable',
            default => $disposition,
        };
    }

    /**
     * Chapter names, from the standard's own index.
     *
     * @return array<string, string>
     */
    private function chapterNames(): array
    {
        /** @var array{chapters: list<array{id: string, name: string}>} $index */
        $index = json_decode(
            (string) file_get_contents(base_path(self::INDEX)),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        return array_column($index['chapters'], 'name', 'id');
    }

    /**
     * @return array{requirements: list<array{id: string, chapter: string, level: int}>}|null
     */
    private function index(): ?array
    {
        $path = base_path(self::INDEX);

        if (! is_file($path)) {
            $this->error(self::INDEX.' is missing; the target set cannot be computed.');

            return null;
        }

        /** @var array{requirements: list<array{id: string, chapter: string, level: int}>} $decoded */
        $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

        return $decoded;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function matrix(): ?array
    {
        $path = base_path(self::MATRIX);

        if (! is_file($path)) {
            $this->error(self::MATRIX.' is missing.');

            return null;
        }

        /** @var array<string, mixed> $parsed */
        $parsed = Yaml::parseFile($path);

        return $parsed;
    }

    /**
     * The matrix's rows, keyed by requirement identifier.
     *
     * @param  array<string, mixed>  $matrix
     * @return array<string, array<string, mixed>>
     */
    private function rows(array $matrix): array
    {
        /** @var list<array<string, mixed>> $raw */
        $raw = $matrix['requirements'] ?? [];

        $rows = [];

        foreach ($raw as $row) {
            $id = $row['req'] ?? null;

            if (is_string($id)) {
                $rows[$id] = $row;
            }
        }

        return $rows;
    }
}
