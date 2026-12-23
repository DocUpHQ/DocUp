<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Support;

use Pest\Arch\Factories\ObjectDescriptionFactory;
use Pest\Arch\Repositories\ObjectsRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\SharedSyntaxTrees;

/**
 * The two things that keep the full suite inside phpunit.xml's memory_limit.
 *
 * 🛑 Measured, not supposed: the four architecture presets hold about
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

    /**
     * The Laravel preset asks for `App` both with PHP's own functions and
     * without. Each way must give the same trees, or the presets hold the
     * whole source twice and die at the memory_limit.
     */
    public function test_a_file_asked_for_in_two_ways_is_held_once(): void
    {
        SharedSyntaxTrees::install();

        try {
            $file = dirname(__DIR__, 3).'/app/Auth/AccessLevel.php';
            $one = ObjectDescriptionFactory::make($file, true);
            $other = ObjectDescriptionFactory::make($file, false);

            $this->assertNotNull($one);
            $this->assertNotNull($other);
            $this->assertNotSame([], $one->stmts);
            $this->assertSame($one->stmts, $other->stmts);

            SharedSyntaxTrees::release();
            $this->assertNotSame($one->stmts, ObjectDescriptionFactory::make($file, true)?->stmts, 'and it is let go when the presets are done');
        } finally {
            SharedSyntaxTrees::release();
        }
    }
}
