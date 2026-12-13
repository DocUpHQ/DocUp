<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Arch;

use Tests\Support\CodeHealth;
use Tests\TestCase;

/**
 * 🛑 The code-health ratchet (Q-07, Q-08, Q-17).
 *
 * Four quantities may only fall: methods over a hundred code lines, classes over
 * a thousand, public methods with no PHPDoc (CLAUDE.md's rule is PHPDoc on every
 * public method), and phases of the build plan named in the tree. A phase is
 * history, which belongs in a commit message; the reason for a rule belongs
 * beside it, with the section it satisfies.
 *
 * - a method or class over its ceiling, a file with an undocumented public
 *   method, or a file that names a phase, fails unless
 *   `code-health-baseline.json` records it;
 * - a recorded entry may not grow;
 * - a recorded entry that shrank must be lowered, or removed, in the same
 *   change. Otherwise the room it freed could be spent again unseen.
 *
 * Adding an entry or raising one is a gate narrowing:
 * `.github/scripts/gate-scope.php` reads the same file at the base and the
 * head, and fails the change (§9.4's decrease check).
 *
 * {@see CodeHealth} says what counts as a code line and as documented.
 */
final class CodeHealthTest extends TestCase
{
    private const string BASELINE = 'tests/Arch/code-health-baseline.json';

    /** @var array{methods: array<string, int>, classes: array<string, int>, undocumented: array<string, int>}|null */
    private static ?array $measured = null;

    /** @var array<string, int>|null */
    private static ?array $phases = null;

    public function test_no_method_is_longer_than_the_ceiling_or_its_recorded_length(): void
    {
        $problems = $this->drift('methods', 'method_code_lines_ceiling', 'code lines');

        $this->assertSame([], $problems, implode("\n", $problems));
    }

    public function test_no_class_is_longer_than_the_ceiling_or_its_recorded_length(): void
    {
        $problems = $this->drift('classes', 'class_code_lines_ceiling', 'code lines');

        $this->assertSame([], $problems, implode("\n", $problems));
    }

    public function test_no_file_has_more_undocumented_public_methods_than_recorded(): void
    {
        $problems = $this->drift('undocumented', null, 'undocumented public methods');

        $this->assertSame([], $problems, implode("\n", $problems));
    }

    public function test_no_file_names_a_phase_more_often_than_recorded(): void
    {
        $problems = $this->drift(
            'phase_history',
            null,
            'references to a phase',
            ' Cite the section the rule satisfies; the history belongs in the commit message.',
        );

        $this->assertSame([], $problems, implode("\n", $problems));
    }

    /**
     * Every way the measured tree and the baseline disagree, for one quantity.
     *
     * @param  'methods'|'classes'|'undocumented'|'phase_history'  $kind
     * @param  'method_code_lines_ceiling'|'class_code_lines_ceiling'|null  $ceilingKey  the baseline key holding the ceiling; null when it is zero
     * @param  string  $remedy  what to do instead of recording a new entry
     * @return list<string>
     */
    private function drift(string $kind, ?string $ceilingKey, string $unit, string $remedy = ''): array
    {
        $baseline = $this->baseline();
        $ceiling = $ceilingKey === null ? 0 : $baseline[$ceilingKey];
        $recorded = $baseline[$kind];
        // A walk of every text file, kept apart from the parse of app/ so neither pays for the other.
        $measured = $kind === 'phase_history' ? (self::$phases ??= CodeHealth::phaseHistory()) : $this->measured()[$kind];
        $problems = [];

        foreach ($measured as $name => $size) {
            if (! isset($recorded[$name])) {
                $problems[] = "{$name}: {$size} {$unit}, over the ceiling of {$ceiling}. Bring it under; recording it in ".self::BASELINE.' is a narrowing the decrease check refuses.'.$remedy;
            } elseif ($size > $recorded[$name]) {
                $problems[] = "{$name}: grew from {$recorded[$name]} to {$size} {$unit}.";
            }
        }

        foreach ($recorded as $name => $size) {
            $now = $measured[$name] ?? null;

            if ($now === null) {
                $problems[] = "{$name}: no longer over the ceiling. Remove its entry from ".self::BASELINE.', so the room it freed cannot be spent again.';
            } elseif ($now < $size) {
                $problems[] = "{$name}: down from {$size} to {$now} {$unit}. Lower its entry in ".self::BASELINE.' to match, so the improvement holds.';
            }
        }

        return $problems;
    }

    /**
     * @return array{method_code_lines_ceiling: int, class_code_lines_ceiling: int, methods: array<string, int>, classes: array<string, int>, undocumented: array<string, int>, phase_history: array<string, int>}
     */
    private function baseline(): array
    {
        /** @var array{method_code_lines_ceiling: int, class_code_lines_ceiling: int, methods: array<string, int>, classes: array<string, int>, undocumented: array<string, int>, phase_history: array<string, int>} $baseline */
        $baseline = json_decode((string) file_get_contents(base_path(self::BASELINE)), true, flags: JSON_THROW_ON_ERROR);

        return $baseline;
    }

    /**
     * The parsed measurements, taken once for the three tests that read them: a measurement parses every file in app/.
     *
     * @return array{methods: array<string, int>, classes: array<string, int>, undocumented: array<string, int>}
     */
    private function measured(): array
    {
        $baseline = $this->baseline();

        return self::$measured ??= CodeHealth::measure('app', $baseline['method_code_lines_ceiling'], $baseline['class_code_lines_ceiling']);
    }
}
