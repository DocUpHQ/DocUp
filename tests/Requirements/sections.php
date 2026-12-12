<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

/*
 * Prints every section number a citation may name, one per line, from the
 * specification at the path given (Phase 46, RM-101 L-04).
 *
 *     php tests/Requirements/sections.php _docs/01-CORE-SPECIFICATION.md > tests/Requirements/sections.txt
 *
 * A section is a numbered heading (`## 8.`, `### 8.9`, `#### …`), a numbered
 * item under one (`8.9.10`, and `13.5` under `## 13.`, which has items and no
 * subheadings), or a row of §18's table of assumptions (`18.18`). Numbers
 * only, as stop-requirements.txt is: no text leaves the specification through
 * this file.
 */

if (! isset($argv[1]) || ! is_file($argv[1])) {
    fwrite(STDERR, "usage: php tests/Requirements/sections.php <specification.md>\n");
    exit(2);
}

echo implode("\n", citableSections((string) file_get_contents($argv[1]))), "\n";

/**
 * @return list<string> every citable number, in document order of numbering
 */
function citableSections(string $specification): array
{
    $numbers = [];
    $section = null;

    foreach (explode("\n", $specification) as $line) {
        if (preg_match('/^## (\d+)\.\s/', $line, $match) === 1 || preg_match('/^### (\d+\.\d+)\b/', $line, $match) === 1) {
            // Items number from 1 again under every heading.
            $numbers[] = $section = $match[1];

            continue;
        }

        if (preg_match('/^#### (\d+\.\d+(?:\.\d+)?)\b/', $line, $match) === 1 || preg_match('/^\| (\d+\.\d+) \|/', $line, $match) === 1) {
            $numbers[] = $match[1];

            continue;
        }

        if ($section !== null && preg_match('/^(\d+)\. /', $line, $match) === 1) {
            $numbers[] = $section.'.'.$match[1];
        }
    }

    $numbers = array_values(array_unique($numbers));
    usort($numbers, static fn (string $a, string $b): int => version_compare($a, $b));

    return $numbers;
}
