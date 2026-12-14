<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Operations;

/**
 * Whether each test the ASVS matrix cites actually ran and passed (RM-72).
 *
 * Goal G7 (§4.1) and §9.4's release gate both ask for a "passing test"
 * per requirement. `docup:asvs --check` proves the identifier exists. It
 * cannot prove that it passes, because it does not run the suite: a cited test that
 * is skipped in every job, or that names an environment no job provides,
 * resolves and is still not evidence. The independent review found exactly
 * that gap (D2-09).
 *
 * This reads the JUnit reports the gate's jobs write and judges each citation
 * against all of them together:
 *
 * - **passed** in at least one report, and **failed in none**. Several cited
 *   tests skip by design in the baseline job and run for real in the sandbox,
 *   LDAP, search or TLS job. A skip there is not a failure, and a pass
 *   elsewhere is the evidence.
 * - **never ran**: no report has it. The citation names a test that exists
 *   in a file no job runs.
 * - **only skipped**: every report that has it skipped it. The test exists
 *   and runs, and proves nothing.
 * - **failed** in some report. The gate is already red for this reason; it is
 *   repeated here so the matrix row it undermines is named.
 *
 * A whole-file citation (a Pest `arch()` file) is judged by every case the
 * file reports.
 *
 * Matching is by class and by name. PHPUnit's JUnit writer gives a test's
 * prettified name ("A push outside every subtree triggers nothing"), not its
 * method name, so both sides are reduced to lower-case letters and digits
 * with a leading `test` removed. A data-set suffix is dropped, and every data
 * set must pass.
 */
final class AsvsEvidence
{
    /** @var array<string, array<string, array{passed: int, skipped: int, failed: int}>> class => name => outcomes */
    private array $outcomes = [];

    private int $reports = 0;

    /**
     * Read every `*.xml` file under a directory, at any depth.
     *
     * The download step puts each job's artifact in a directory of its own,
     * so the reports are never at the top level.
     *
     * @throws \RuntimeException when the directory holds no report, or a report does not parse
     */
    public static function fromDirectory(string $directory): self
    {
        if (! is_dir($directory)) {
            throw new \RuntimeException("no evidence directory at {$directory}");
        }

        $evidence = new self;
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile() && strtolower($file->getExtension()) === 'xml') {
                $evidence->add((string) file_get_contents($file->getPathname()), $file->getPathname());
            }
        }

        if ($evidence->reports === 0) {
            // An empty directory would otherwise report every citation as
            // never run, which is true and useless: the fault is the plumbing.
            throw new \RuntimeException("no JUnit report under {$directory}");
        }

        return $evidence;
    }

    /**
     * Add one JUnit report.
     *
     * @throws \RuntimeException when the report is not a JUnit document
     */
    public function add(string $xml, string $source = 'report'): void
    {
        // The gate wrote these, but a DTD has no place in one either way, so
        // the parser never sees one.
        if (stripos($xml, '<!DOCTYPE') !== false) {
            throw new \RuntimeException("{$source} declares a DTD");
        }

        $document = new \DOMDocument;

        if (trim($xml) === '' || ! @$document->loadXML($xml, LIBXML_NONET)) {
            throw new \RuntimeException("{$source} is not XML");
        }

        foreach ($document->getElementsByTagName('testcase') as $case) {
            $class = $case->getAttribute('class');

            if ($class === '') {
                continue;
            }

            $name = self::key((string) preg_replace('/ with data set .*$/s', '', $case->getAttribute('name')));
            $outcome = match (true) {
                self::has($case, 'failure') || self::has($case, 'error') => 'failed',
                self::has($case, 'skipped') => 'skipped',
                default => 'passed',
            };

            $this->outcomes[$class][$name] ??= ['passed' => 0, 'skipped' => 0, 'failed' => 0];
            $this->outcomes[$class][$name][$outcome]++;
        }

        $this->reports++;
    }

    /**
     * Each citation that is not evidence, with the reason.
     *
     * @param  array<string, array<string, mixed>>  $rows  the matrix rows, keyed by requirement
     * @return list<string>
     */
    public function unproven(array $rows): array
    {
        $unproven = [];

        foreach ($rows as $id => $row) {
            if (($row['disposition'] ?? null) !== 'test') {
                continue;
            }

            /** @var list<string> $citations */
            $citations = $row['tests'] ?? [];

            foreach ($citations as $citation) {
                $verdict = $this->verdict($citation);

                if ($verdict !== null) {
                    $unproven[] = $id.' -> '.$citation.' ('.$verdict.')';
                }
            }
        }

        return $unproven;
    }

    /**
     * Why one citation is not evidence, or null when it is.
     */
    public function verdict(string $citation): ?string
    {
        [$path, $method] = array_pad(explode('::', $citation, 2), 2, null);

        $class = self::classFor((string) $path);
        $cases = $this->outcomes[$class] ?? [];

        if ($method !== null) {
            $key = self::key($method);
            $cases = isset($cases[$key]) ? [$key => $cases[$key]] : [];
        }

        if ($cases === []) {
            return 'never ran in any job';
        }

        $totals = ['passed' => 0, 'skipped' => 0, 'failed' => 0];

        foreach ($cases as $counts) {
            foreach ($counts as $outcome => $count) {
                $totals[$outcome] += $count;
            }
        }

        return match (true) {
            $totals['failed'] > 0 => 'failed',
            $totals['passed'] === 0 => 'only ever skipped',
            default => null,
        };
    }

    /**
     * `tests/Feature/Docs/FooTest.php` → `Tests\Feature\Docs\FooTest`, which is
     * what both PHPUnit and Pest write as a test case's `class`.
     */
    private static function classFor(string $path): string
    {
        $relative = (string) preg_replace('#^tests/|\.php$#', '', $path);

        return 'Tests\\'.str_replace('/', '\\', $relative);
    }

    /**
     * A name reduced so the method and its prettified form compare equal.
     */
    private static function key(string $name): string
    {
        $key = strtolower((string) preg_replace('/[^A-Za-z0-9]/', '', $name));

        return str_starts_with($key, 'test') ? substr($key, 4) : $key;
    }

    private static function has(\DOMElement $case, string $child): bool
    {
        return $case->getElementsByTagName($child)->length > 0;
    }
}
