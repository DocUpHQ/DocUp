<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Portability;

/**
 * Reads a bundle directory, refusing anything that is not one.
 *
 * 🛑 **A bundle is untrusted input.** It arrived from another installation, or
 * from a backup, or from an email — so every path is resolved inside the
 * bundle root, the descriptor's format version is checked before any row is
 * read, and a missing collection is an empty list rather than a crash. The
 * format check comes **first**: reading rows from a format this DocUp does not
 * understand and then failing on a key is how an import gets halfway.
 */
final readonly class BundleReader
{
    private string $root;

    /** @throws PortabilityRefused */
    public function __construct(string $directory)
    {
        $root = realpath($directory);

        if ($root === false || ! is_dir($root)) {
            throw PortabilityRefused::of(
                PortabilityRejection::SourceUnreachable,
                $directory.' is not a directory',
            );
        }

        if (! is_file($root.'/'.BundleFormat::DESCRIPTOR)) {
            throw PortabilityRefused::of(
                PortabilityRejection::BundleMalformed,
                $directory.' holds no '.BundleFormat::DESCRIPTOR.', so it is not a bundle',
            );
        }

        $this->root = $root;
    }

    /** Where the bundle is read from, as the import report names it. */
    public function describe(): string
    {
        return 'bundle at '.$this->root;
    }

    /**
     * The bundle's own descriptor, with its format checked.
     *
     * @return array{format: string, project: string|null, includes_artifacts: bool}
     *
     * @throws PortabilityRefused
     */
    public function descriptor(): array
    {
        $payload = $this->json(BundleFormat::DESCRIPTOR);

        $format = $payload['format'] ?? null;

        if (! is_string($format) || $format === '') {
            throw PortabilityRefused::of(
                PortabilityRejection::BundleMalformed,
                BundleFormat::DESCRIPTOR.' declares no format version',
            );
        }

        if ($format !== BundleFormat::VERSION) {
            /*
             * 🛑 Refused, not best-effort. §8.21.4 is a procurement claim,
             * and a claim is worth something only if a bundle this DocUp
             * cannot read is refused rather than half-read. The message names
             * both versions, because the operator's next question is which
             * way round the mismatch is.
             */
            throw PortabilityRefused::of(
                PortabilityRejection::BundleUnsupported,
                'the bundle is format '.$format.' and this DocUp reads format '.BundleFormat::VERSION,
            );
        }

        return [
            'format' => $format,
            'project' => is_string($payload['project'] ?? null) ? $payload['project'] : null,
            // Absent means an older writer that always included them.
            'includes_artifacts' => ($payload['includes_artifacts'] ?? true) !== false,
        ];
    }

    /**
     * One collection's rows, or an empty list when the file is absent.
     *
     * @return list<array<string, mixed>>
     *
     * @throws PortabilityRefused
     */
    public function rows(string $name): array
    {
        if (! in_array($name, BundleFormat::COLLECTIONS, true)) {
            throw PortabilityRefused::of(PortabilityRejection::BundleMalformed, $name.' is not a bundle collection');
        }

        if (! is_file($this->root.'/'.$name)) {
            return [];
        }

        $rows = [];

        foreach ($this->json($name) as $row) {
            if (is_array($row)) {
                /** @var array<string, mixed> $row */
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /**
     * 🛑 Verify `MANIFEST.sha256` against what is on disk.
     *
     * Returns the paths that do not match, so a caller can report them. A
     * truncated transfer is the threat this answers — a bundle whose
     * `index.html` is 4 KiB of a 40 KiB file imports without complaint
     * otherwise, and the symptom appears when somebody reads the page.
     *
     * @return list<string>
     */
    public function mismatchedDigests(): array
    {
        $file = $this->root.'/'.BundleFormat::DIGESTS;

        /*
         * 🛑 No digest file is a failure, not a match. A copy that stopped
         * part way lost it with some artifacts, and the empty list read as
         * "everything matches" (RM-804, B33-21). `--skip-digest-check` is
         * still the operator's way past a bundle they trust.
         */
        if (! is_file($file)) {
            throw PortabilityRefused::of(PortabilityRejection::BundleMalformed, BundleFormat::DIGESTS.' is missing; the bundle may be incomplete');
        }

        $contents = file_get_contents($file);

        if ($contents === false) {
            throw PortabilityRefused::of(PortabilityRejection::BundleMalformed, BundleFormat::DIGESTS.' cannot be read');
        }

        $bad = [];

        foreach (explode("\n", $contents) as $line) {
            $parts = preg_split('/\s+/', trim($line), 2);

            if ($parts === false || count($parts) !== 2 || $parts[0] === '') {
                continue;
            }

            [$expected, $relative] = $parts;

            $target = $this->resolve($relative);

            if (! is_file($target) || hash_file('sha256', $target) !== $expected) {
                $bad[] = $relative;
            }
        }

        return $bad;
    }

    /**
     * @return array<array-key, mixed>
     *
     * @throws PortabilityRefused
     */
    private function json(string $name): array
    {
        $contents = file_get_contents($this->resolve($name));

        if ($contents === false) {
            throw PortabilityRefused::of(PortabilityRejection::BundleMalformed, $name.' could not be read');
        }

        $payload = json_decode($contents, true);

        if (! is_array($payload)) {
            throw PortabilityRefused::of(PortabilityRejection::BundleMalformed, $name.' is not JSON');
        }

        return $payload;
    }

    /**
     * A bundle-relative path, resolved without trusting it.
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
                    PortabilityRejection::BundleMalformed,
                    'a bundle path may not traverse: '.$relative,
                );
            }

            $segments[] = $segment;
        }

        return $this->root.'/'.implode('/', $segments);
    }
}
