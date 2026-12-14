<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Builds;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\GeneratorFixtures;

/**
 * 🛑 The npm generator fixtures resolve as of a fixed date (RM-268).
 *
 * A fixture with a `package.json` and no lockfile resolves its transitive
 * ranges when the build runs. Twice in one hour, CI failed on a version
 * published seconds earlier that the registry's CDN did not have yet. Each
 * such fixture must carry an `.npmrc` whose `before` date is in the past,
 * which makes npm ignore anything newer.
 */
final class FixtureResolutionTest extends TestCase
{
    #[Test]
    public function every_npm_fixture_without_a_lockfile_resolves_as_of_a_past_date(): void
    {
        $checked = 0;

        foreach (GeneratorFixtures::all() as $toolchain => $files) {
            if (! isset($files['package.json']) || isset($files['package-lock.json'])) {
                continue;
            }

            $checked++;
            $this->assertSame(GeneratorFixtures::NPMRC, $files['.npmrc'] ?? null, "{$toolchain} floats: its transitive ranges resolve to whatever npm published this minute");
        }

        $this->assertSame(3, $checked, 'docusaurus, vitepress and starlight are the npm fixtures; a different count means this walked the wrong thing');
    }

    #[Test]
    public function the_date_is_in_the_past(): void
    {
        $this->assertSame(1, preg_match('/^before=(\S+)\n$/', GeneratorFixtures::NPMRC, $match));

        $before = new \DateTimeImmutable($match[1] ?? 'tomorrow');

        $this->assertLessThan(new \DateTimeImmutable, $before, 'a future date would float exactly as no date does');
    }
}
