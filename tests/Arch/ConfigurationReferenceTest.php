<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Arch;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Every `DOCUP_` variable `config/` reads is named in `.env.example`.
 *
 * `.env.example` is the file an operator copies, and so the only configuration
 * reference most of them read. A variable that exists in `config/` and not there
 * is one nobody knows to set. The review found 74 missing, among them the
 * retention periods, the S3 artifact store, the MFA requirement and the image
 * digests (RM-91). Each of those security settings ran on its default with
 * nothing to say it could be changed.
 *
 * Only `DOCUP_` keys are checked. The framework's own variables (`REDIS_`,
 * `MAIL_`, `SESSION_`...) are documented by Laravel. Some of them are kept out
 * of `.env.example` deliberately, because a value there overrides a decision
 * `config/` makes (see its SESSION_ block).
 *
 * A key may be present commented out (`# DOCUP_X=default`). That form is the
 * point: it documents the variable without creating a second source for its
 * default that could drift from `config/`.
 */
final class ConfigurationReferenceTest extends TestCase
{
    #[Test]
    public function every_docup_variable_config_reads_is_in_the_example_file(): void
    {
        $read = $this->variablesReadByConfig();
        $named = $this->variablesNamedByExample();

        // A scan that finds nothing passes every assertion below, so prove it found the known shape first.
        $this->assertGreaterThan(100, count($read), 'the config scan found almost no DOCUP_ variables; the pattern is broken');
        $this->assertContains('DOCUP_AUDIT_RETENTION_DAYS', $read);

        $missing = array_values(array_diff($read, $named));

        $this->assertSame(
            [],
            $missing,
            "config/ reads these and .env.example does not name them. Add each, commented out at its default:\n  ".implode("\n  ", $missing),
        );
    }

    #[Test]
    public function the_example_file_names_no_docup_variable_that_nothing_reads(): void
    {
        // The other direction: a documented variable nothing reads is a setting an operator changes to no effect.
        // That is how DOCUP_ARTIFACT_DISK, _MAX_BYTES and _MAX_RATIO sat in config/docup.php for months.
        $readAnywhere = $this->variablesReadAnywhere();

        $unread = array_values(array_diff($this->variablesNamedByExample(), $readAnywhere));

        $this->assertSame(
            [],
            $unread,
            ".env.example names these and no shipped file reads them:\n  ".implode("\n  ", $unread),
        );
    }

    /**
     * @return list<string> sorted, unique
     */
    private function variablesReadByConfig(): array
    {
        $found = [];

        foreach ((array) glob(base_path('config/*.php')) as $path) {
            $found = [...$found, ...$this->envCalls((string) file_get_contents((string) $path))];
        }

        return $this->normalise($found);
    }

    /**
     * Variables read by anything shipped: `env()` in config, and the names the
     * compose files, entrypoints and edge configuration read from the
     * environment directly, which never pass through `config/`.
     *
     * @return list<string> sorted, unique
     */
    private function variablesReadAnywhere(): array
    {
        $found = $this->variablesReadByConfig();

        foreach (['deploy', 'docker'] as $root) {
            if (! is_dir(base_path($root))) {
                continue;
            }

            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path($root), \FilesystemIterator::SKIP_DOTS));

            foreach ($files as $file) {
                if ($file instanceof \SplFileInfo && $file->isFile()) {
                    $found = [...$found, ...$this->bareNames((string) file_get_contents($file->getPathname()))];
                }
            }
        }

        foreach ((array) glob(base_path('{compose,docker-compose}*.y*ml'), GLOB_BRACE) as $path) {
            $found = [...$found, ...$this->bareNames((string) file_get_contents((string) $path))];
        }

        return $this->normalise($found);
    }

    /**
     * Keys `.env.example` names, set or commented out.
     *
     * @return list<string> sorted, unique
     */
    private function variablesNamedByExample(): array
    {
        preg_match_all('/^#?[ \t]*(DOCUP_[A-Z0-9_]+)=/m', (string) file_get_contents(base_path('.env.example')), $matches);

        return $this->normalise($matches[1]);
    }

    /**
     * `env('DOCUP_X'` call sites, with comments removed first. A docblock that
     * quotes an old `env()` call is the record of a change, not a read.
     *
     * @return list<string>
     */
    private function envCalls(string $source): array
    {
        $code = '';

        foreach (token_get_all($source) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            $code .= is_array($token) ? $token[1] : $token;
        }

        preg_match_all("/env\\(\\s*'(DOCUP_[A-Z0-9_]+)'/", $code, $matches);

        return $matches[1];
    }

    /**
     * @return list<string>
     */
    private function bareNames(string $source): array
    {
        preg_match_all('/\b(DOCUP_[A-Z0-9_]+)\b/', $source, $matches);

        return $matches[1];
    }

    /**
     * @param  array<array-key, string>  $names
     * @return list<string>
     */
    private function normalise(array $names): array
    {
        $names = array_values(array_unique($names));
        sort($names);

        return $names;
    }
}
