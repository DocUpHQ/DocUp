<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Assurance;

use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * Nothing DocUp sends to a browser needs a plugin (§9.3.1, ASVS V3.7.1).
 *
 * Plugin technology is retired everywhere and patched nowhere, so one use of
 * it is a hole nobody will close. This reads every template and script the
 * dashboard and the reader's pages are built from.
 */
final class ClientSideTechnologyTest extends TestCase
{
    private const string PLUGIN = '/<(?:object|embed|applet|bgsound)[\s>]|\bActiveXObject\b|\bnavigator\.plugins\b|\bapplication\/x-(?:shockwave-flash|java-applet|silverlight)/i';

    public function test_no_page_or_script_uses_plugin_technology(): void
    {
        $files = Finder::create()->files()->in([resource_path('js'), resource_path('views')])->name(['*.vue', '*.ts', '*.js', '*.mjs', '*.php']);
        $found = [];

        foreach ($files as $file) {
            if (preg_match(self::PLUGIN, $file->getContents()) === 1) {
                $found[] = $file->getRelativePathname();
            }
        }

        $this->assertGreaterThan(20, count($files), 'the templates are being read from the wrong place');
        $this->assertSame([], $found, 'a page needs a browser plugin');
    }

    /** The guard: each form the pattern names is one it catches. */
    public function test_the_check_recognises_plugin_technology(): void
    {
        foreach (['<object data="a.swf">', '<embed src="x">', '<applet code="A">', 'new ActiveXObject("a")', 'navigator.plugins[0]'] as $use) {
            $this->assertMatchesRegularExpression(self::PLUGIN, $use);
        }

        $this->assertDoesNotMatchRegularExpression(self::PLUGIN, 'const embedded = Object.keys(plugins)');
    }
}
