<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Support;

use Pest\Arch\Repositories\ObjectsRepository;
use PHPUnit\Framework\TestCase;

/**
 * The two things that keep the full suite inside phpunit.xml's memory_limit.
 *
 * 🛑 Measured at the Phase 40 gate: the four architecture presets hold about
 * 520 MB of syntax trees in a process-wide singleton. tests/Arch/PresetsTest.php
 * releases them when it finishes, and phpunit.xml runs the Arch suite first,
 * so the presets parse before Unit and Feature have accumulated anything.
 * Undo either, and `php artisan test` dies at the limit in whichever file
 * comes next, which names a test that has nothing to do with the cause. These
 * tests name the cause instead.
 */
final class SuiteOrderTest extends TestCase
{
    public function test_the_architecture_suite_runs_first(): void
    {
        $config = simplexml_load_file(dirname(__DIR__, 3).'/phpunit.xml');
        $this->assertNotFalse($config, 'phpunit.xml parses');

        $names = [];

        foreach ($config->testsuites->testsuite as $suite) {
            $names[] = (string) $suite['name'];
        }

        $this->assertSame(
            ['Arch', 'Unit', 'Feature'],
            $names,
            'the presets must parse while the process is still small; phpunit.xml says why',
        );
    }

    /**
     * The release in PresetsTest reaches a plugin internal through reflection.
     * An upgrade that renames it would make that release throw; this says
     * what it was for.
     */
    public function test_the_cache_the_presets_release_is_still_where_they_release_it(): void
    {
        $property = (new \ReflectionClass(ObjectsRepository::class))->getProperty('instance');

        $this->assertTrue(
            $property->isStatic(),
            'pest-plugin-arch keeps its parsed trees in ObjectsRepository::$instance; tests/Arch/PresetsTest.php releases them there',
        );
    }
}
