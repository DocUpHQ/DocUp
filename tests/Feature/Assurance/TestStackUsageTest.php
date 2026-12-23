<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Assurance;

use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * The commands that start the LDAP, OIDC, TLS and Meilisearch test stacks
 * name `compose.source.yaml`.
 *
 * Since RM-29, compose.yaml alone runs the published image, built with no
 * development dependencies and no tests/, so `./vendor/bin/pest` is not in
 * it and its root filesystem is read-only. Every usage line that left the
 * source overlay out had stopped working (RM-778, B43-8).
 */
final class TestStackUsageTest extends TestCase
{
    public function test_every_command_naming_a_test_overlay_names_the_source_overlay(): void
    {
        $files = (new Finder)->files()->in(base_path())->depth(0)->name('compose.*.yaml')->append(
            (new Finder)->files()->in(base_path('deploy'))->depth(0)->name('*.sh'),
        );

        $wrong = [];
        $seen = 0;

        foreach ($files as $file) {
            foreach ((array) file($file->getRealPath()) as $number => $line) {
                if (preg_match('/docker compose\b.*-f compose\.(ldap|oidc|tls|meilisearch)\.yaml/', (string) $line) !== 1) {
                    continue;
                }

                $seen++;

                if (! str_contains((string) $line, '-f compose.source.yaml')) {
                    $wrong[] = $file->getFilename().':'.($number + 1);
                }
            }
        }

        $this->assertGreaterThan(5, $seen, 'no usage line was found, so this checked nothing');
        $this->assertSame([], $wrong, 'these start a test stack on the published image, which has no tests and a read-only root');
    }
}
