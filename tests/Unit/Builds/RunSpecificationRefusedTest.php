<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Builds;

use App\Builds\Exceptions\RunSpecificationRefused;
use PHPUnit\Framework\TestCase;

/**
 * What a refused run specification tells the operator.
 *
 * The identifier is pinned in RefusalIdentifierTest; this pins the other
 * half, the message naming the field, and that the refusal is still the
 * InvalidArgumentException every existing catch around the typed
 * specification expects.
 */
final class RunSpecificationRefusedTest extends TestCase
{
    public function test_each_refusal_names_the_field_it_refused(): void
    {
        $privilege = RunSpecificationRefused::privilegeSought('mounts');

        $this->assertInstanceOf(\InvalidArgumentException::class, $privilege);
        $this->assertSame('a run specification may not request container privileges: mounts (§8.5.13)', $privilege->getMessage());
        $this->assertSame(
            'unknown run specification field: colour',
            RunSpecificationRefused::unknownField('colour')->getMessage(),
        );
    }
}
