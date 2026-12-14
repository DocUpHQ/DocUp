<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Docs;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * 🛑 The manual does not promise a weakenings screen the dashboard lacks (RM-152).
 *
 * branding.md and operations.md said each per-project weakening was "surfaced
 * in the project's settings as a weakening" and "shown in the settings UI as
 * a weakening". No dashboard page names one. An operator who trusts that
 * sentence checks a screen, sees nothing flagged, and concludes the project
 * runs on the defaults.
 */
final class WeakeningOptionsDocsTest extends TestCase
{
    #[Test]
    public function the_manual_says_no_screen_gathers_the_weakenings_while_none_does(): void
    {
        $screens = $this->dashboardSourcesMentioning('weakening');

        // If a screen is ever built, this fails, and the two pages must say where it is.
        $this->assertSame([], $screens, 'a dashboard screen now shows weakenings: update branding.md and operations.md to point at it');

        $branding = $this->flat('docs/operator/docs/branding.md');
        $operations = $this->flat('docs/operator/docs/operations.md');

        $this->assertStringNotContainsString("surfaced in the project's settings as a weakening", $branding);
        $this->assertStringNotContainsString('shown in the settings UI as a weakening', $operations);
        $this->assertStringContainsString('the dashboard does **not** gather them on one screen', $branding);
        $this->assertStringContainsString('No screen lists them together', $operations);
    }

    /** @return list<string> */
    private function dashboardSourcesMentioning(string $word): array
    {
        $found = [];

        /** @var \RecursiveIteratorIterator<\RecursiveDirectoryIterator> $files */
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(resource_path('js'), \FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            if ($file instanceof \SplFileInfo && in_array($file->getExtension(), ['vue', 'ts', 'js', 'json'], true)
                && stripos((string) file_get_contents($file->getPathname()), $word) !== false) {
                $found[] = $file->getPathname();
            }
        }

        return $found;
    }

    private function flat(string $path): string
    {
        return (string) preg_replace('/\s+/', ' ', (string) file_get_contents(base_path($path)));
    }
}
