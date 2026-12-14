<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Docs;

/**
 * NOTICE's licence boundaries, generated from the lock files (§13/5, RM-151).
 *
 * §13/5: "A generated `NOTICE` and third-party inventory derived from the
 * SBOM MUST record each" licence boundary — device-detector's LGPL,
 * Meilisearch Enterprise's BUSL, Typesense's GPL — "along with the licence of
 * the default theme and of DocUp's own documentation content". NOTICE was
 * hand-written and recorded none of them.
 *
 * The SBOM is built in the release run from the same two lock files, so they
 * are the source here: what Composer and npm resolved is what ships.
 *
 * 🛑 The inversion that makes this worth generating: a shipped dependency
 * whose licence is not permissive, and that has no entry in
 * {@see self::BOUNDARIES}, makes rendering throw, so `docup:docs:render
 * --check` fails in CI. A new copyleft dependency cannot arrive without
 * somebody writing down where its boundary runs. A dual-licensed package
 * with a permissive option needs no entry; it is recorded as taken under
 * that option.
 */
final class NoticeBoundaries
{
    /**
     * Licences that impose nothing beyond attribution, which the SBOM carries.
     *
     * @var list<string>
     */
    public const array PERMISSIVE = [
        'MIT', 'MIT-0', 'BSD-2-Clause', 'BSD-3-Clause', 'Apache-2.0', 'ISC',
        '0BSD', 'BlueOak-1.0.0', 'CC0-1.0', 'Unlicense', 'Python-2.0', 'CC-BY-4.0',
    ];

    /**
     * Where the boundary runs, per shipped dependency that is not permissive.
     *
     * @var array<string, string>
     */
    public const array BOUNDARIES = [
        'matomo/device-detector' => 'A Composer requirement, never vendored into DocUp\'s own source, so the boundary runs at the package edge. DocUp calls it from one class, App\\Analytics\\BotFilter, which neither subclasses nor patches it, and an operator can replace it without touching DocUp.',
    ];

    /**
     * Services DocUp may talk to and never bundles or links.
     *
     * @var array<string, string>
     */
    public const array SERVICES = [
        'Meilisearch' => 'MIT AND BUSL-1.1. The optional search engine, reached over HTTP and never bundled. Its Enterprise Edition features, the BUSL-1.1 part, are unreachable from DocUp\'s code: an architecture test (SearchArchitectureTest) refuses every endpoint off an allowlist.',
        'Typesense' => 'GPL-3.0. No Typesense driver ships. One would talk to the server over HTTP only, never bundle or link it.',
    ];

    /**
     * The NOTICE section, as plain text.
     *
     * @param  string|null  $composerLock  composer.lock's contents; the repository's when null
     * @param  string|null  $packageLock  package-lock.json's contents; the repository's when null
     *
     * @throws \LogicException when a shipped dependency is neither permissive nor in {@see self::BOUNDARIES}
     * @throws \JsonException when a lock file is not JSON
     */
    public static function toText(?string $composerLock = null, ?string $packageLock = null): string
    {
        $shipped = [...self::composer($composerLock ?? self::read('composer.lock')), ...self::npm($packageLock ?? self::read('package-lock.json'))];
        ksort($shipped, SORT_STRING);

        $lines = [
            'Licence boundaries',
            '------------------',
            '',
            'Generated from composer.lock and package-lock.json by',
            '`php artisan docup:docs:render`; CI fails when it is stale. It lists',
            'every dependency a release ships whose licence is not permissive, and',
            'where the boundary runs. Development-only dependencies are not',
            'distributed, and are not listed.',
            '',
        ];

        foreach ($shipped as $name => [$version, $licences]) {
            $permissive = array_values(array_intersect($licences, self::PERMISSIVE));

            if ($permissive !== [] && count($permissive) === count($licences)) {
                continue;
            }

            $offered = implode(' OR ', $licences);

            if ($permissive !== []) {
                $lines[] = '* '.$name.' '.$version.': '.$offered.'. DocUp takes it under '.$permissive[0].'.';

                continue;
            }

            $boundary = self::BOUNDARIES[$name] ?? throw new \LogicException(
                $name.' ships under '.$offered.', which is not permissive: add where its boundary runs to NoticeBoundaries::BOUNDARIES (§13/5)',
            );

            $lines[] = '* '.$name.' '.$version.': '.$offered.'. '.$boundary;
        }

        $lines[] = '';
        $lines[] = 'Services DocUp talks to and never bundles or links:';
        $lines[] = '';

        foreach (self::SERVICES as $name => $note) {
            $lines[] = '* '.$name.': '.$note;
        }

        $lines[] = '';
        $lines[] = 'DocUp\'s default theme and its own documentation (docs/) are part of';
        $lines[] = 'this repository and are licensed under Apache-2.0, like the code.';

        return implode("\n", array_map(self::wrap(...), $lines));
    }

    /**
     * Shipped Composer packages: `packages`, not `packages-dev`.
     *
     * @return array<string, array{string, list<string>}>
     *
     * @throws \JsonException
     */
    private static function composer(string $lock): array
    {
        $decoded = json_decode($lock, true, flags: JSON_THROW_ON_ERROR);
        $packages = is_array($decoded) && is_array($decoded['packages'] ?? null) ? $decoded['packages'] : [];
        $shipped = [];

        foreach ($packages as $package) {
            if (is_array($package) && is_string($package['name'] ?? null)) {
                $shipped[$package['name']] = [
                    is_string($package['version'] ?? null) ? $package['version'] : '',
                    array_values(array_filter(is_array($package['license'] ?? null) ? $package['license'] : [], is_string(...))),
                ];
            }
        }

        return $shipped;
    }

    /**
     * Shipped npm packages: every entry not marked `dev`, since those are
     * what the built assets can contain.
     *
     * @return array<string, array{string, list<string>}>
     *
     * @throws \JsonException
     */
    private static function npm(string $lock): array
    {
        $decoded = json_decode($lock, true, flags: JSON_THROW_ON_ERROR);
        $packages = is_array($decoded) && is_array($decoded['packages'] ?? null) ? $decoded['packages'] : [];
        $shipped = [];

        foreach ($packages as $path => $package) {
            if (! is_string($path) || $path === '' || ! is_array($package) || ($package['dev'] ?? false) === true) {
                continue;
            }

            $licence = is_string($package['license'] ?? null) ? $package['license'] : '';
            $name = 'npm:'.substr($path, (int) strrpos($path, 'node_modules/') + strlen('node_modules/'));
            $shipped[$name] = [
                is_string($package['version'] ?? null) ? $package['version'] : '',
                array_values(array_filter(array_map(trim(...), preg_split('/\s+OR\s+/', trim($licence, '()')) ?: []))),
            ];
        }

        return $shipped;
    }

    /** NOTICE is read in a terminal: wrap at 78, indenting a bullet's continuation. */
    private static function wrap(string $line): string
    {
        $indent = str_starts_with($line, '* ') ? '  ' : '';

        return wordwrap($line, 78 - strlen($indent), "\n".$indent, false);
    }

    private static function read(string $path): string
    {
        return (string) file_get_contents(base_path($path));
    }
}
