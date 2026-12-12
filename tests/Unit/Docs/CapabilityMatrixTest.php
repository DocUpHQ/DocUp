<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Docs;

use App\Auth\Capability;
use App\Auth\Role;
use App\Docs\CapabilityMatrix;
use PHPUnit\Framework\TestCase;

/**
 * 🛑 §12.2's matrix states what the code grants, row for row (C-19).
 *
 * The page is generated, and `DogfoodManualTest` fails when the committed
 * copy is stale. What that cannot catch is a renderer that drops a row or
 * names the wrong roles: the stale-copy check compares the page with the
 * renderer, never the renderer with `Role::capabilities()`. This does, by
 * reading the table back.
 */
final class CapabilityMatrixTest extends TestCase
{
    public function test_every_capability_has_one_row_naming_exactly_the_roles_that_hold_it(): void
    {
        $rows = [];

        foreach (explode("\n", trim(CapabilityMatrix::toMarkdown())) as $line) {
            if (preg_match('/^\| `([a-z0-9._]+)` \| .+ \| (.+) \|$/', $line, $cells) !== 1) {
                continue;
            }

            $this->assertArrayNotHasKey($cells[1], $rows, $cells[1].' has two rows');

            $rows[$cells[1]] = $cells[2] === 'no role'
                ? []
                : array_map(static fn (string $role): string => trim($role, ' `'), explode(',', $cells[2]));
        }

        $this->assertSame(
            array_map(static fn (Capability $capability): string => $capability->value, Capability::cases()),
            array_keys($rows),
            'every capability, once, in the enum\'s order',
        );

        foreach (Capability::cases() as $capability) {
            $holders = [];

            foreach (Role::cases() as $role) {
                if (in_array($capability, $role->capabilities(), true)) {
                    $holders[] = $role->value;
                }
            }

            $this->assertSame(
                $holders,
                $rows[$capability->value],
                '🛑 §12.2: the operator page misstates who holds '.$capability->value,
            );
        }
    }
}
