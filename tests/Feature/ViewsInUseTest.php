<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Every Blade view is one the code renders.
 *
 * Laravel's stock welcome page shipped in every image though nothing showed
 * it, and Tailwind compiled its fifty one-off classes into the dashboard's
 * stylesheet, because it scans `resources` (RM-786, B42-10). A view nothing
 * names is dead weight of that kind, and one a route later renders could show
 * the framework's version to visitors.
 */
final class ViewsInUseTest extends TestCase
{
    public function test_every_view_is_named_by_the_code(): void
    {
        $code = '';

        foreach (['app', 'config', 'routes'] as $directory) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path($directory), \FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
                    $code .= (string) file_get_contents($file->getPathname());
                }
            }
        }

        $root = resource_path('views').DIRECTORY_SEPARATOR;
        $unused = [];

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (! $file instanceof \SplFileInfo || ! str_ends_with($file->getFilename(), '.blade.php')) {
                continue;
            }

            $name = str_replace(DIRECTORY_SEPARATOR, '.', substr($file->getPathname(), strlen($root), -strlen('.blade.php')));

            if (! str_contains($code, "'".$name."'")) {
                $unused[] = $name;
            }
        }

        $this->assertFileDoesNotExist(resource_path('views/welcome.blade.php'));
        $this->assertSame([], $unused, 'views nothing renders');
    }
}
