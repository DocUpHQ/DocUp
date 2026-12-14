<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Arch;

use Tests\TestCase;

final class ValidationArchitectureTest extends TestCase
{
    /**
     * 🛑 No uniqueness rule excludes a row through `ignore()` or `ignoreModel()` (RM-269).
     *
     * Both write the excluded id into a string rule that the validator parses
     * back, and the parse is not byte-safe: `prepareUniqueId()` reads `[…]` as
     * a field reference and `stripslashes()` removes `\`. Every key here is a
     * binary UUIDv7 (§9.1), so about one row in 375 came back as a different id
     * and was counted against itself. A `where()` condition is bound, and
     * carries the bytes unchanged.
     */
    public function test_no_unique_rule_excludes_a_row_through_the_string_rule(): void
    {
        $offenders = [];

        foreach ($this->phpSources() as $path) {
            $code = $this->withoutComments((string) file_get_contents($path));

            if (preg_match('/->\s*ignore(?:Model)?\s*\(/', $code) === 1) {
                $offenders[] = substr($path, strlen(base_path()) + 1);
            }
        }

        $this->assertSame([], $offenders, 'exclude the row with ->where(fn ($q) => $q->where(\'id\', \'!=\', $id)) instead');
    }

    /** The source with comments and docblocks removed, so a comment that names the trap is not the trap. */
    private function withoutComments(string $source): string
    {
        $code = '';

        foreach (token_get_all($source) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            $code .= is_array($token) ? $token[1] : $token;
        }

        return $code;
    }

    /** @return list<string> */
    private function phpSources(): array
    {
        $paths = [];

        /** @var \RecursiveIteratorIterator<\RecursiveDirectoryIterator> $files */
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path(), \FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
                $paths[] = $file->getPathname();
            }
        }

        sort($paths);

        return $paths;
    }
}
