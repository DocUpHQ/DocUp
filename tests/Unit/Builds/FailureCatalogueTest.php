<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Builds;

use App\Builds\FailureCatalogue;
use App\Builds\FailureClass;
use PHPUnit\Framework\TestCase;

/**
 * Every failure identifier this application raises has a sentence for the
 * author (§8.5.15, §8.5.24).
 *
 * 🛑 Found by reading the code, not by listing what the catalogue already
 * holds. Fourteen identifiers, every `source.*` among them, fell back to "no
 * description is recorded", and a deleted branch told its author nothing they
 * could act on (RM-791, B13-20). An identifier added later without a sentence
 * fails here.
 *
 * Identifiers the runner and its scripts produce at run time arrive as data
 * and are not in this application's source; their entries are kept by hand,
 * as {@see FailureCatalogue} says.
 */
final class FailureCatalogueTest extends TestCase
{
    public function test_every_identifier_the_application_raises_has_a_message(): void
    {
        $classes = [];

        foreach (FailureClass::cases() as $case) {
            $classes[$case->name] = $case->value;
        }

        $raised = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 3).'/app', \FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            if (! $file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }

            $source = (string) file_get_contents($file->getPathname());

            // BuildFailure::of(FailureClass::Source, 'ref_not_found', …): the
            // literal form, which is every identifier this application decides.
            preg_match_all('/BuildFailure::of\(\s*FailureClass::(\w+),\s*\'([a-z0-9_]+)\'/', $source, $matches, PREG_SET_ORDER);

            foreach ($matches as [, $class, $reason]) {
                $raised[($classes[$class] ?? $class).'.'.$reason] = $file->getFilename();
            }
        }

        $this->assertGreaterThan(20, count($raised), 'the scan found too few identifiers to be reading the code');

        $missing = array_keys(array_filter($raised, static fn (string $file, string $identifier): bool => ! FailureCatalogue::has($identifier), ARRAY_FILTER_USE_BOTH));

        $this->assertSame([], $missing, 'these identifiers have no sentence for the author');
    }

    /** The three read from a match at the source-host refusal are covered too (RM-793). */
    public function test_the_ref_advertisement_refusals_have_messages(): void
    {
        foreach (['source.remote_unreachable', 'source.ref_advertisement_too_large', 'source.remote_redirected'] as $identifier) {
            $this->assertTrue(FailureCatalogue::has($identifier), $identifier);
        }
    }
}
