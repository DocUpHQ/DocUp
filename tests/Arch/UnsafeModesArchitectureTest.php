<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Arch;

use App\Unsafe\UnsafeMode;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * 🛑 §8.22.11's required architecture test, verbatim:
 *
 * > "An architecture test MUST assert that every environment variable matching
 * > `DOCUP_UNSAFE_*`, `DOCUP_DANGEROUSLY_*`, `DOCUP_ACKNOWLEDGE_*` or
 * > `DOCUP_ALLOW_*` appears in the §20.4 registry."
 *
 * The failure it guards is a sixth escape hatch arriving as one `env()` call in
 * a config file — which is how all five of the present ones arrived — with no
 * banner, no audit event, no `doctor` finding and no row in the registry an
 * auditor reads. The naming convention is the detector: a hatch has to be
 * called something, and these four prefixes are what §8.22.11 reserves.
 *
 * It scans the shipped tree, not just `config/`: a variable read anywhere is a
 * variable that exists.
 */
final class UnsafeModesArchitectureTest extends TestCase
{
    /** §8.22.11's reserved prefixes. */
    private const array PREFIXES = [
        'DOCUP_UNSAFE_',
        'DOCUP_DANGEROUSLY_',
        'DOCUP_ACKNOWLEDGE_',
        'DOCUP_ALLOW_',
    ];

    /**
     * Where a flag could be read from, declared in, or documented.
     *
     * `_docs/` is deliberately absent: it is construction material and is not
     * in the repository, so a test that read the specification would pass on
     * this machine and fail in CI.
     */
    private const array ROOTS = [
        'app',
        'bootstrap',
        'config',
        'routes',
        'database',
        'resources',
        'deploy',
        'docs',
        'agents',
        'skills',
        'tests',
        '.github',
    ];

    /**
     * The file kinds a flag could be read or set in. A Dockerfile, a
     * Caddyfile or an extensionless script is matched by having no
     * extension (RM-761, B48-5).
     */
    private const array EXTENSIONS = ['php', 'yml', 'yaml', 'md', 'sh', 'ts', 'js', 'mjs', 'py', 'vue', 'conf', 'json', 'neon', 'ini', 'toml', ''];

    #[Test]
    public function every_reserved_variable_is_in_the_registry(): void
    {
        $declared = array_map(
            static fn (UnsafeMode $mode): string => $mode->variable(),
            UnsafeMode::cases(),
        );

        $found = [];

        foreach ($this->files() as $file) {
            $contents = (string) file_get_contents($file);

            if (! preg_match_all('/DOCUP_(?:UNSAFE|DANGEROUSLY|ACKNOWLEDGE|ALLOW)_[A-Z0-9_]+/', $contents, $matches)) {
                continue;
            }

            foreach ($matches[0] as $variable) {
                /*
                 * The prefixes themselves appear in this test and in
                 * UnsafeMode as data. A bare prefix is not a variable.
                 */
                if (in_array($variable, self::PREFIXES, true)) {
                    continue;
                }

                $found[$variable][] = str_replace(base_path().DIRECTORY_SEPARATOR, '', $file);
            }
        }

        $undeclared = [];

        foreach ($found as $variable => $sites) {
            if (! in_array($variable, $declared, true) && ! array_key_exists($variable, UnsafeMode::WITHDRAWN)) {
                $undeclared[] = $variable.' (in '.implode(', ', array_unique($sites)).')';
            }
        }

        $this->assertSame(
            [],
            $undeclared,
            '§8.22.11: an escape hatch outside §20.4\'s registry, so it has no banner, no audit '
            .'event and no doctor finding: '.implode('; ', $undeclared),
        );

        // And the other direction: a registry entry nothing mentions would be
        // a flag that was renamed or removed with the registry left behind.
        foreach ($declared as $variable) {
            $this->assertArrayHasKey(
                $variable,
                $found,
                $variable.' is in the registry and appears nowhere in the shipped tree',
            );
        }
    }

    /**
     * 🛑 A withdrawn flag (RM-660) may be named, so a guide can tell an
     * operator to delete the line, but nothing may read or set it: it would
     * be an escape hatch with no banner, no event and no finding again.
     */
    #[Test]
    public function no_withdrawn_flag_is_read_or_set(): void
    {
        $readers = [base_path('.env.example'), ...glob(base_path('compose*.yaml')) ?: [], ...glob(base_path('config/*.php')) ?: [], ...glob(base_path('deploy/*')) ?: []];

        foreach (array_keys(UnsafeMode::WITHDRAWN) as $variable) {
            foreach ($readers as $file) {
                if (! is_file($file)) {
                    continue;
                }

                $this->assertStringNotContainsString(
                    $variable,
                    (string) file_get_contents($file),
                    $variable.' was withdrawn ('.UnsafeMode::WITHDRAWN[$variable].') and is still read or set in '.basename($file),
                );
            }
        }
    }

    /**
     * 🛑 The registry is the sole reader.
     *
     * `(bool) config('docup.unsafe.x')` in eight files is how the five flags
     * came to have three different meanings for the same `.env` value —
     * `(bool)` opening on the string "no", `=== true` refusing a perfectly
     * ordinary `=1`, and the config default closing. {@see UnsafeMode} parses
     * once; this keeps it that way.
     */
    #[Test]
    public function nothing_outside_the_registry_reads_an_unsafe_flag(): void
    {
        $allowed = [
            // The declaration itself.
            'config'.DIRECTORY_SEPARATOR.'docup.php',
            // The registry.
            'app'.DIRECTORY_SEPARATOR.'Unsafe'.DIRECTORY_SEPARATOR.'UnsafeMode.php',
            'app'.DIRECTORY_SEPARATOR.'Unsafe'.DIRECTORY_SEPARATOR.'UnsafeModes.php',
        ];

        $offenders = [];

        foreach ($this->files() as $file) {
            $relative = str_replace(base_path().DIRECTORY_SEPARATOR, '', $file);

            if (in_array($relative, $allowed, true)) {
                continue;
            }

            // Tests set the config to drive the registry; that is the only way
            // to test a flag without rewriting the environment.
            if (str_starts_with($relative, 'tests'.DIRECTORY_SEPARATOR)) {
                continue;
            }

            if (! str_ends_with($file, '.php')) {
                continue;
            }

            $contents = $this->withoutComments((string) file_get_contents($file));

            /*
             * The whole array as well as one key, and through the facade or
             * the repository as well as the helper (RM-761, B48-5).
             */
            if (preg_match('/(?:config\(\s*|config\(\)\s*->\s*\w+\(\s*|Config::\w+\(\s*)[\'"]docup\\.unsafe\b/', $contents) === 1) {
                $offenders[] = $relative;
            }
        }

        $this->assertSame(
            [],
            $offenders,
            '§8.22.11: these read a §20.4 flag directly instead of asking the registry: '
            .implode(', ', $offenders),
        );
    }

    /** @return list<string> */
    private function files(): array
    {
        $files = [];

        foreach (self::ROOTS as $root) {
            $path = base_path($root);

            if (! is_dir($path)) {
                continue;
            }

            /** @var \RecursiveIteratorIterator<\RecursiveDirectoryIterator> $iterator */
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            );

            foreach ($iterator as $file) {
                if (! $file instanceof \SplFileInfo || ! $file->isFile()) {
                    continue;
                }

                $extension = $file->getExtension();

                // `Dockerfile.node` has the extension `node`: a Dockerfile by its name.
                if (in_array($extension, self::EXTENSIONS, true) || str_starts_with($file->getFilename(), 'Dockerfile')) {
                    $files[] = $file->getPathname();
                }
            }
        }

        // The compose files at the root, which is where an installation sets its environment.
        foreach (glob(base_path('compose*.y*ml')) ?: [] as $compose) {
            $files[] = $compose;
        }

        $files[] = base_path('.env.example');

        return array_values(array_filter($files, 'is_file'));
    }

    /**
     * Strip comments before looking for a call site.
     *
     * A comment EXPLAINING that the registry replaced
     * `config('docup.unsafe.acknowledge_unsandboxed')` is the record of the
     * fix, and a rule that failed on it would reward deleting the record.
     * `RetentionArchitectureTest` carries the same note for the same reason.
     */
    private function withoutComments(string $source): string
    {
        $kept = '';

        foreach (token_get_all($source) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            $kept .= is_array($token) ? $token[1] : $token;
        }

        return $kept;
    }
}
