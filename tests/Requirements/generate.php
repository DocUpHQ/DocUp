<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

/*
 * Prints the 🛑 requirements of §8, one number per line, from the
 * specification at the path given (RM-154 L-05).
 *
 *     php tests/Requirements/generate.php _docs/01-CORE-SPECIFICATION.md > tests/Requirements/stop-requirements.txt
 *
 * A requirement is 🛑 when its numbered item carries the mark anywhere, on
 * its own line or a continuation line below it, amendment notes included: an amendment marked 🛑 changes a requirement that
 * a test must still name. Numbers only — no requirement text leaves the
 * specification through this file.
 */

if (! isset($argv[1]) || ! is_file($argv[1])) {
    fwrite(STDERR, "usage: php tests/Requirements/generate.php <specification.md>\n");
    exit(2);
}

$specification = (string) file_get_contents($argv[1]);

echo implode("\n", stopRequirements($specification)), "\n";

/**
 * @return list<string>
 */
function stopRequirements(string $specification): array
{
    $start = strpos($specification, "\n## 8.");
    $end = $start === false ? false : strpos($specification, "\n## 9.", $start);

    if ($start === false || $end === false) {
        fwrite(STDERR, "no §8 in this file\n");
        exit(1);
    }

    $section = null;
    $current = null;
    $numbers = [];

    foreach (explode("\n", substr($specification, $start, $end - $start)) as $line) {
        if (preg_match('/^### (8\.\d+)\b/', $line, $heading) === 1) {
            $section = $heading[1];
            $current = null;

            continue;
        }

        if (str_starts_with($line, '#')) {
            $current = null;

            continue;
        }

        if ($section !== null && preg_match('/^(\d+)\. (.*)$/u', $line, $item) === 1) {
            $current = $section.'.'.$item[1];
            $line = $item[2];
        }

        /*
         * The mark on the item's own line or on any line after it, until the
         * next item or heading: an indented amendment bullet or a quoted
         * condition belongs to the item above it (RM-761, B48-2).
         */
        if ($current !== null && str_contains($line, '🛑') && ! in_array($current, $numbers, true)) {
            $numbers[] = $current;
        }
    }

    return $numbers;
}
