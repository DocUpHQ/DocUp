<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

/*
 * Prints every §8 requirement with the phases that own it, one per line, from
 * the specification at the path given (Phase 46, RM-94 Q-14).
 *
 *     php tests/Requirements/owners.php _docs/01-CORE-SPECIFICATION.md > tests/Requirements/owners.txt
 *
 * §17.2: "CI MUST additionally assert that every numbered requirement in §8
 * is named by at least one phase's deliverables or exit criteria". A phase
 * owns a requirement when its block in §17 cites it (`§8.5.12`), or when
 * §17.2's coverage table names it in that phase's parenthesis
 * (`P21 (§8.2.10 project visibility)`). A requirement no phase names is
 * printed with `-`. Numbers and phase labels only, as stop-requirements.txt.
 */

if (PHP_SAPI === 'cli' && isset($argv[0]) && realpath($argv[0]) === __FILE__) {
    if (! isset($argv[1]) || ! is_file($argv[1])) {
        fwrite(STDERR, "usage: php tests/Requirements/owners.php <specification.md>\n");
        exit(2);
    }

    foreach (requirementOwners((string) file_get_contents($argv[1])) as $requirement => $phases) {
        echo $requirement, ': ', $phases === [] ? '-' : implode(', ', $phases), "\n";
    }
}

/**
 * Every §8 requirement, in order, with the phases that name it.
 *
 * @return array<string, list<string>> requirement number => phase labels (`P05`), sorted
 */
function requirementOwners(string $specification): array
{
    $owners = [];
    $area = null;
    $inEight = false;

    foreach (explode("\n", $specification) as $line) {
        if (str_starts_with($line, '## ')) {
            $inEight = str_starts_with($line, '## 8.');
            $area = null;

            continue;
        }

        if ($inEight && preg_match('/^### (8\.\d+)\b/', $line, $match) === 1) {
            $area = $match[1];

            continue;
        }

        if ($area !== null && preg_match('/^(\d+)\. /', $line, $match) === 1) {
            $owners[$area.'.'.$match[1]] = [];
        }
    }

    $start = strpos($specification, "\n## 17.");
    $end = $start === false ? false : strpos($specification, "\n## 18.", $start);
    $plan = ($start === false || $end === false) ? '' : substr($specification, $start, $end - $start);

    // A phase's block: from its heading to the next heading of any level.
    preg_match_all('/^#### Phase (\d+)\b.*?(?=^#{2,4} |\z)/ms', $plan, $blocks, PREG_SET_ORDER);

    foreach ($blocks as $block) {
        preg_match_all('/\x{00A7}(8\.\d+\.\d+)/u', $block[0], $cited);

        foreach ($cited[1] as $requirement) {
            if (isset($owners[$requirement])) {
                $owners[$requirement][] = 'P'.$block[1];
            }
        }
    }

    // §17.2's table: `P21 (§8.2.10 project visibility)` names one for P21.
    preg_match_all('/\bP(\d+) \(([^)]*)\)/u', $plan, $mentions, PREG_SET_ORDER);

    foreach ($mentions as $mention) {
        preg_match_all('/\x{00A7}(8\.\d+\.\d+)/u', $mention[2], $cited);

        foreach ($cited[1] as $requirement) {
            if (isset($owners[$requirement])) {
                $owners[$requirement][] = 'P'.$mention[1];
            }
        }
    }

    foreach ($owners as $requirement => $phases) {
        $phases = array_values(array_unique($phases));
        sort($phases);
        $owners[$requirement] = $phases;
    }

    return $owners;
}
