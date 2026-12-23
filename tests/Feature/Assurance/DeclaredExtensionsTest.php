<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Assurance;

use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * Every PHP extension the application's code calls is declared in
 * composer.json, so an install on a PHP without it fails at `composer install`
 * rather than at the first upload (§11.2).
 *
 * zip, gd and zlib were used and undeclared: a host without them installed
 * cleanly, then answered 500 to the first zip upload and the first logo
 * (RM-777, B46-10).
 */
final class DeclaredExtensionsTest extends TestCase
{
    /**
     * A use that only the extension provides, and the extension.
     *
     * @var array<string, string>
     */
    private const array USES = [
        '/\bnew\s+\\\\?ZipArchive\b|\bZipArchive::/' => 'ext-zip',
        '/\bimage(?:createfromstring|createtruecolor|png|webp|scale|copyresampled|colorallocatealpha|alphablending|savealpha)\s*\(/' => 'ext-gd',
        '/\bgz(?:encode|decode|compress|uncompress|deflate|inflate|open)\s*\(|\b(?:deflate|inflate)_init\s*\(/' => 'ext-zlib',
        '/\bcurl_(?:init|exec|setopt|setopt_array|getinfo|close)\s*\(/' => 'ext-curl',
        '/\bnew\s+\\\\?DOMDocument\b/' => 'ext-dom',
        '/\bmb_[a-z_]+\s*\(/' => 'ext-mbstring',
        '/\bopenssl_[a-z_]+\s*\(/' => 'ext-openssl',
        '/\bsodium_[a-z_]+\s*\(/' => 'ext-sodium',
    ];

    public function test_every_extension_the_code_calls_is_declared(): void
    {
        /** @var array{require: array<string, string>} $composer */
        $composer = json_decode((string) file_get_contents(base_path('composer.json')), true, 512, JSON_THROW_ON_ERROR);
        $used = [];

        foreach ((new Finder)->files()->in(base_path('app'))->name('*.php') as $file) {
            $source = (string) file_get_contents($file->getRealPath());

            foreach (self::USES as $pattern => $extension) {
                if (preg_match($pattern, $source) === 1) {
                    $used[$extension][] = $file->getRelativePathname();
                }
            }
        }

        $this->assertArrayHasKey('ext-zip', $used, 'the walk found no zip use, so it is reading the wrong files');
        $this->assertArrayHasKey('ext-gd', $used);

        foreach ($used as $extension => $files) {
            $this->assertArrayHasKey($extension, $composer['require'], "{$extension} is used by ".$files[0].' and not declared in composer.json');
        }

        // The database driver is not a call the code makes, but nothing runs without it.
        $this->assertArrayHasKey('ext-pdo_mysql', $composer['require']);
    }
}
