<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Portability;

/**
 * Writes a bundle to a directory, refusing to write anywhere surprising.
 *
 * 🛑 **Every path is checked against the bundle root before it is opened.**
 * The paths come from a project's own data — a version slug, a language code,
 * a manifest path — and §8.4 already refuses a traversing entry at ingest, so
 * this is a second line rather than the only one. It exists because an
 * exporter is the one place that writes to an operator-supplied directory with
 * the application's own privileges: a `..` that survived ingest would here
 * become a write outside the bundle, and "it cannot happen upstream" is the
 * sentence that precedes it happening.
 */
final class BundleWriter
{
    /** @param  string  $root  the bundle's directory; nothing is written outside it */
    public function __construct(private readonly string $root) {}

    /**
     * An absolute, existing, writable, empty-or-bundle directory.
     *
     * 🛑 Refuses a directory holding anything that is not already a bundle.
     * `--to=/srv/www` typed once writes a `bundle.json` beside somebody's
     * site; `--to=/` typed once is worse. A directory that already holds a
     * descriptor is a re-export and is allowed.
     *
     * @throws PortabilityRefused
     */
    public static function prepare(string $directory): string
    {
        if (! is_dir($directory)) {
            throw PortabilityRefused::of(
                PortabilityRejection::DestinationUnusable,
                $directory.' is not a directory; create it first',
            );
        }

        $root = realpath($directory);

        if ($root === false || ! is_writable($root)) {
            throw PortabilityRefused::of(
                PortabilityRejection::DestinationUnusable,
                $directory.' is not writable',
            );
        }

        $entries = scandir($root);
        $entries = $entries === false ? [] : array_diff($entries, ['.', '..']);

        if ($entries !== [] && ! is_file($root.'/'.BundleFormat::DESCRIPTOR)) {
            throw PortabilityRefused::of(
                PortabilityRejection::DestinationUnusable,
                $directory.' is not empty and holds no '.BundleFormat::DESCRIPTOR
                    .'; refusing to write a bundle over somebody else\'s files',
            );
        }

        if ($entries !== []) {
            self::clearPrevious($root);
        }

        return $root;
    }

    /**
     * Remove what the previous export wrote, by its own manifest (RM-637, §8.21.4).
     *
     * 🛑 A re-export wrote over the old tree and kept everything it did not
     * write again: a version made private since, or a deleted project, stayed
     * in a published mirror, and the new digests listed it. Only the files
     * the previous MANIFEST.sha256 names are removed, so nothing outside the
     * last export's own list is touched, and a path that would leave the
     * directory is ignored.
     */
    private static function clearPrevious(string $root): void
    {
        $manifest = @file($root.'/'.BundleFormat::DIGESTS, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

        foreach ($manifest === false ? [] : $manifest as $line) {
            $relative = substr($line, 66);

            if ($relative === '' || str_starts_with($relative, '/') || in_array('..', explode('/', $relative), true)) {
                continue;
            }

            $path = $root.'/'.$relative;

            if (is_file($path) && ! is_link($path)) {
                unlink($path);
                self::removeEmptyParents(dirname($path), $root);
            }
        }

        foreach ([BundleFormat::DIGESTS, BundleFormat::DESCRIPTOR] as $own) {
            if (is_file($root.'/'.$own)) {
                unlink($root.'/'.$own);
            }
        }
    }

    /** Remove directories left empty below the bundle's root, never the root. */
    private static function removeEmptyParents(string $directory, string $root): void
    {
        while ($directory !== $root && str_starts_with($directory, $root.'/') && is_dir($directory)) {
            $left = scandir($directory);

            if ($left === false || array_diff($left, ['.', '..']) !== []) {
                return;
            }

            rmdir($directory);
            $directory = dirname($directory);
        }
    }

    /** @param  list<array<string, mixed>>  $rows */
    public function collection(string $name, array $rows): void
    {
        $this->write($name, $this->json($rows));
    }

    /** @param  array<string, mixed>  $descriptor */
    public function descriptor(array $descriptor): void
    {
        $this->write(BundleFormat::DESCRIPTOR, $this->json($descriptor));
    }

    /** Write one file of an artifact under the bundle's artifact directory. */
    public function artifact(string $path, string $contents): void
    {
        $this->write(BundleFormat::ARTIFACT_DIR.'/'.$path, $contents);
    }

    /**
     * A plain file at an arbitrary relative path, for §8.21.4's static tree.
     *
     * Shares {@see self::write()}'s containment check, which is the reason it
     * is here rather than a second `file_put_contents` in the static
     * exporter.
     */
    public function file(string $path, string $contents): void
    {
        $this->write($path, $contents);
    }

    /**
     * 🛑 `MANIFEST.sha256`, covering every file in the bundle but itself.
     *
     * Written last, and the descriptor is included: a bundle whose
     * `bundle.json` was edited to claim more versions than it holds is the
     * failure this catches.
     */
    public function digests(): void
    {
        $lines = [];

        foreach ($this->walk($this->root) as $relative) {
            if ($relative === BundleFormat::DIGESTS) {
                continue;
            }

            $hash = hash_file('sha256', $this->root.'/'.$relative);

            if ($hash !== false) {
                $lines[] = $hash.'  '.$relative;
            }
        }

        sort($lines);

        $this->write(BundleFormat::DIGESTS, implode("\n", $lines)."\n");
    }

    /**
     * Every file under a directory, as bundle-relative paths.
     *
     * @return list<string>
     */
    private function walk(string $directory, string $prefix = ''): array
    {
        $entries = scandir($directory);

        if ($entries === false) {
            return [];
        }

        $paths = [];

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $absolute = $directory.'/'.$entry;
            $relative = $prefix === '' ? $entry : $prefix.'/'.$entry;

            if (is_dir($absolute)) {
                $paths = [...$paths, ...$this->walk($absolute, $relative)];

                continue;
            }

            $paths[] = $relative;
        }

        return $paths;
    }

    /** @throws PortabilityRefused */
    private function write(string $relative, string $contents): void
    {
        $target = $this->resolve($relative);
        $directory = dirname($target);

        if (! is_dir($directory) && ! mkdir($directory, 0o755, true) && ! is_dir($directory)) {
            throw PortabilityRefused::of(PortabilityRejection::DestinationUnusable, $directory);
        }

        if (file_put_contents($target, $contents) === false) {
            throw PortabilityRefused::of(PortabilityRejection::DestinationUnusable, $relative);
        }
    }

    /**
     * 🛑 A bundle-relative path, resolved without trusting it.
     *
     * The check is on the normalised string rather than on `realpath`,
     * because the file does not exist yet — `realpath` of a path being
     * created returns false, and a containment check that returns false on
     * its own success is a check that gets removed.
     *
     * @throws PortabilityRefused
     */
    private function resolve(string $relative): string
    {
        $segments = [];

        foreach (explode('/', str_replace('\\', '/', $relative)) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }

            if ($segment === '..') {
                throw PortabilityRefused::of(
                    PortabilityRejection::SlugUnsafe,
                    'a bundle path may not traverse: '.$relative,
                );
            }

            $segments[] = $segment;
        }

        if ($segments === []) {
            throw PortabilityRefused::of(PortabilityRejection::SlugUnsafe, 'empty bundle path');
        }

        return $this->root.'/'.implode('/', $segments);
    }

    /** @param  array<array-key, mixed>  $value */
    private function json(array $value): string
    {
        return (string) json_encode(
            $value,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        )."\n";
    }
}
