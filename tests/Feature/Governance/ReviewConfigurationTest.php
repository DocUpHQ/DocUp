<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Governance;

use Tests\TestCase;

/**
 * The automated reviewer weighs authorisation findings first in every
 * namespace held at PHPStan level 9, and in no others (§9.4).
 *
 * Its list named 16 namespaces while `phpstan-strict.neon` held 37, and the
 * missing ones included app/Access, app/Readers and app/Http/Middleware: the
 * most sensitive code was reviewed without the instruction (RM-776, B45-11).
 */
final class ReviewConfigurationTest extends TestCase
{
    public function test_the_reviewers_strict_paths_are_phpstans_strict_paths(): void
    {
        $neon = (string) file_get_contents(base_path('phpstan-strict.neon'));
        if (preg_match('/^\s*paths:\s*\n((?:\s*(?:-\s*app\/\S+|#.*)\s*\n)+)/m', $neon, $block) !== 1) {
            $this->fail('phpstan-strict.neon has no paths list');
        }

        preg_match_all('/^\s*-\s*app\/(\S+)/m', $block[1], $strict);

        $review = (string) file_get_contents(base_path('.coderabbit.yaml'));
        if (preg_match('/- path: "app\/\{([^}]+)\}\/\*\*\/\*\.php"/', $review, $glob) !== 1) {
            $this->fail('.coderabbit.yaml has no strict-namespace path');
        }

        $this->assertGreaterThan(30, count($strict[1]));
        $this->assertSame($strict[1], explode(',', $glob[1]));
    }
}
