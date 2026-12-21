<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Arch;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * 🛑 Sentry reaches the browser through one file, and only on demand
 * (SPEC 15.1, RM-376).
 *
 * `resources/js/error-reporting.js` imports `@sentry/vue` **dynamically**,
 * so Vite builds the SDK into a chunk of its own that a page downloads only
 * when the server gave it a browser DSN. Two ways that promise is lost, both
 * one line long and both easy to write without noticing:
 *
 * - a second file imports `@sentry/*` — a documentation script, a renderer
 *   loader, a component — and Sentry ships to pages that must never load it;
 * - the one file gains a static `import … from '@sentry/vue'`, and the SDK
 *   moves into the main bundle every dashboard visitor downloads, DSN or not.
 */
final class ErrorReportingArchitectureTest extends TestCase
{
    private const string THE_FILE = 'resources/js/error-reporting.js';

    #[Test]
    public function only_the_error_reporting_module_names_sentry(): void
    {
        $offenders = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path('resources'), \FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            if (! $file instanceof \SplFileInfo || ! in_array($file->getExtension(), ['js', 'mjs', 'vue', 'ts'], true)) {
                continue;
            }

            $relative = str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen(base_path()) + 1));

            if ($relative !== self::THE_FILE && str_contains((string) file_get_contents($file->getPathname()), '@sentry')) {
                $offenders[] = $relative;
            }
        }

        $this->assertSame([], $offenders, 'only '.self::THE_FILE.' may load Sentry: '.implode(', ', $offenders));
    }

    #[Test]
    public function the_sdk_is_loaded_on_demand_never_bundled(): void
    {
        $source = (string) file_get_contents(base_path(self::THE_FILE));

        $this->assertMatchesRegularExpression("/import\\(\\s*'@sentry\\/vue'\\s*\\)/", $source, 'the SDK is imported dynamically');
        $this->assertDoesNotMatchRegularExpression("/^\\s*import\\b[^(]*from\\s*'@sentry/m", $source, 'a static import would put the SDK in the main bundle');
    }
}
