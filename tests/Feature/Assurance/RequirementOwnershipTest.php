<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Assurance;

use Tests\TestCase;

/**
 * 🛑 §17.2: "CI MUST additionally assert that every numbered requirement in
 * §8 is named by at least one phase's deliverables or exit criteria, and fail
 * when a new requirement is added without an owner." (Phase 46, RM-94 Q-14.)
 *
 * The review found no such check: the specification is not in the repository,
 * so nothing in CI could read it. `tests/Requirements/owners.txt`, generated
 * from the specification by `tests/Requirements/owners.php`, carries each
 * requirement's owning phases as numbers and labels only, and is compared
 * with the specification wherever it is present.
 *
 * Building it measured the gap: 205 of the 277 requirements are named by no
 * phase individually, only through their area's row in §17.2's table. They
 * are `tests/Requirements/unowned.txt`, a baseline that can only shrink, so
 * the half of the rule a check can hold today — a new requirement with no
 * owner fails — holds, and the half it cannot is recorded rather than
 * quietly dropped. Closing it is naming each in its phase, or amending §17.2
 * under §1.1; either is the maintainer's to choose.
 */
final class RequirementOwnershipTest extends TestCase
{
    private const string OWNERS = 'tests/Requirements/owners.txt';

    private const string BASELINE = 'tests/Requirements/unowned.txt';

    private const string SECTIONS = 'tests/Requirements/sections.txt';

    private const string SPECIFICATION = '_docs/01-CORE-SPECIFICATION.md';

    public function test_no_requirement_is_unowned_beyond_the_baseline_and_the_baseline_only_shrinks(): void
    {
        $unowned = array_keys(array_filter($this->owners(), static fn (array $phases): bool => $phases === []));
        $baseline = $this->lines(self::BASELINE);

        $this->assertSame(
            [],
            array_values(array_diff($unowned, $baseline)),
            '§17.2: these requirements were added with no phase naming them. Name each in its phase\'s deliverables or exit criteria.',
        );
        $this->assertSame(
            [],
            array_values(array_diff($baseline, $unowned)),
            'these requirements now have an owner: delete their lines from '.self::BASELINE.', which only shrinks',
        );
    }

    /** The two generated lists agree on what the requirements of §8 are. */
    public function test_every_requirement_of_section_eight_has_an_ownership_line(): void
    {
        $requirements = array_values(array_filter(
            $this->lines(self::SECTIONS),
            static fn (string $number): bool => preg_match('/^8\.\d+\.\d+$/', $number) === 1,
        ));

        $this->assertGreaterThan(250, count($requirements), 'the list is the generated one, not a stub');
        $this->assertSame($requirements, array_keys($this->owners()));
    }

    /** The generator does what the rule needs, on a specification small enough to read. */
    public function test_a_requirement_added_without_an_owner_is_found(): void
    {
        require_once base_path('tests/Requirements/owners.php');

        $mark = "\u{00A7}";
        $specification = implode("\n", [
            '## 8. Functional Requirements',
            '### 8.1 Installation',
            '1. The first requirement.',
            '2. A requirement added later, which no phase names.',
            '## 17. Phased Implementation Plan',
            '| '.$mark.'8.1 Installation | P01 |',
            '#### Phase 01 — Bedrock',
            "**Exit criteria:** {$mark}8.1.1 is demonstrated.",
            '## 18. Assumptions to Verify',
        ]);

        $this->assertSame(['8.1.1' => ['P01'], '8.1.2' => []], requirementOwners($specification));
    }

    public function test_the_list_matches_the_specification_where_it_is_present(): void
    {
        $specification = base_path(self::SPECIFICATION);

        if (! is_file($specification)) {
            // Not a skip, for the reason StopRequirementsNamedTest gives.
            $this->assertFileDoesNotExist($specification);

            return;
        }

        $generated = shell_exec(
            escapeshellarg(PHP_BINARY).' '.escapeshellarg(base_path('tests/Requirements/owners.php')).' '.escapeshellarg($specification),
        );

        $this->assertIsString($generated);
        $this->assertSame(
            array_values(array_filter(explode("\n", trim($generated)))),
            $this->lines(self::OWNERS),
            self::OWNERS.' is stale: regenerate it with tests/Requirements/owners.php',
        );
    }

    /** @return array<string, list<string>> requirement => owning phases */
    private function owners(): array
    {
        $owners = [];

        foreach ($this->lines(self::OWNERS) as $line) {
            [$requirement, $phases] = array_map('trim', explode(':', $line, 2)) + [1 => ''];
            $owners[$requirement] = $phases === '-' ? [] : array_map('trim', explode(',', $phases));
        }

        return $owners;
    }

    /** @return list<string> */
    private function lines(string $path): array
    {
        $lines = file(base_path($path), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

        $this->assertIsArray($lines, $path.' must exist');

        return array_values(array_filter(
            array_map(static fn (string $line): string => trim($line), $lines),
            static fn (string $line): bool => $line !== '' && ! str_starts_with($line, '#'),
        ));
    }
}
