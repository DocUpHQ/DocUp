<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Builds;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Each preset whose generator writes the build date fixes it (§18.13).
 *
 * MkDocs writes the date into sitemap.xml and its default theme's home page,
 * so two builds of one commit on different days differed. Its preset said it
 * was deterministic and set no SOURCE_DATE_EPOCH (RM-783, B42-9).
 */
final class ToolchainDatesTest extends TestCase
{
    /** One fixed date for every preset, so their outputs agree too. */
    private const string EPOCH = '315532800';

    public function test_each_preset_that_writes_a_date_fixes_it(): void
    {
        foreach (['mkdocs', 'sphinx', 'mdbook', 'antora'] as $key) {
            $preset = Yaml::parseFile(dirname(__DIR__, 3).'/resources/toolchains/'.$key.'.yaml');

            $this->assertIsArray($preset);
            $this->assertIsArray($preset['environment'] ?? null, $key.' has an environment');
            $this->assertSame(self::EPOCH, $preset['environment']['SOURCE_DATE_EPOCH'] ?? null, $key.' fixes the build date');
        }
    }
}
