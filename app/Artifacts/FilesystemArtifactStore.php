<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Artifacts;

use App\Artifacts\Exceptions\ArtifactWriteRefused;
use App\Support\Uuid;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;

/**
 * The path handling and write-once check both drivers share.
 *
 * Abstract rather than a single concrete class, because §17 asks for a local
 * driver and an S3 driver "behind the same interface" and the two genuinely
 * differ — see {@see LocalArtifactStore::enforceImmutability()} and
 * {@see S3ArtifactStore::enforceImmutability()}. What they do *not* differ in
 * is key construction, and duplicating that would be how the two drivers come
 * to disagree about where a build's bytes live.
 */
abstract class FilesystemArtifactStore implements ArtifactStore
{
    /** @param  string  $disk  the filesystem disk the objects are kept on */
    public function __construct(protected readonly string $disk) {}

    /**
     * 🛑 §8.8.1: `builds/{build_id}/{media_type}/…` and nothing else.
     *
     * The build id is rendered as canonical UUID text, which is the one place
     * raw key bytes become a string (ADR 0006's presentation boundary). No
     * slug, no version, no language, no user-supplied name — so a project
     * renamed an hour after publishing still serves the same bytes from the
     * same key.
     */
    public function prefixFor(string $buildId): string
    {
        return 'builds/'.Uuid::toText($buildId);
    }

    /**
     * 🛑 §10.3's `quarantine/<sweep_id>/`, rendered the same way a build
     * prefix is — canonical UUID text, ADR 0006's presentation boundary.
     *
     * Deliberately a SIBLING of `builds/`, not a child. A quarantine under
     * `builds/` would be inside the tree the edge serves, so an unreferenced
     * build on its way to deletion would still be reachable over HTTP by anyone
     * who knew its id. Moving it out of that tree is half of what the move
     * buys; the grace is the other half.
     */
    public function quarantinePrefixFor(string $sweepId): string
    {
        return 'quarantine/'.Uuid::toText($sweepId);
    }

    /**
     * Per object, because a prefix is not a thing either driver can rename.
     *
     * 🛑 The destination is checked before each move and the source after.
     * Flysystem's `move()` on a destination that exists is driver-dependent —
     * some adapters overwrite, some throw — and overwriting is the one outcome
     * this schema must never produce (§8.8.1 is write-once). A destination that
     * already holds the key means a sweep id has been reused, which cannot
     * happen by accident and must not be papered over.
     */
    public function movePrefix(string $from, string $to): int
    {
        $moved = 0;
        $from = rtrim($from, '/');
        $to = rtrim($to, '/');

        foreach ($this->list($from) as $file) {
            // The tail after the source prefix, so the shape under the
            // destination mirrors the shape under the source exactly. An
            // operator restoring from quarantine moves it back unchanged.
            $destination = $to.'/'.ltrim(substr($file, strlen($from)), '/');

            if ($this->filesystem()->exists($destination)) {
                throw ArtifactWriteRefused::keyExists($destination);
            }

            $this->prepareForMove($file);

            if ($this->filesystem()->move($file, $destination)) {
                $moved++;
            }
        }

        // The source directory itself, now empty. Left behind it would make
        // `holdsAnything()` on a local disk answer from a husk.
        if ($moved > 0) {
            $this->filesystem()->deleteDirectory($from);
        }

        return $moved;
    }

    /**
     * Whatever the driver has to undo before an object can be moved at all.
     *
     * The local driver drops the write bit on every written object, and a
     * read-only file cannot be unlinked from its directory. The object store
     * has nothing to undo. Separate for the reason `enforceImmutability()` is:
     * pretending the two are the same would mean one of them silently doing
     * nothing.
     */
    protected function prepareForMove(string $key): void
    {
        // Overridden where there is something to do.
    }

    public function keyFor(string $buildId, string $mediaType): string
    {
        return $this->prefixFor($buildId).'/'.$mediaType;
    }

    public function put(string $key, mixed $contents): void
    {
        /*
         * 🛑 Checked before writing, not after. An artifact that can be
         * replaced is one whose published bytes are not the bytes that were
         * reviewed, and §8.8.5 needs the previous build intact for rollback to
         * mean anything.
         *
         * This is a check-then-act, so it is not atomic against a concurrent
         * writer. It does not need to be: keys are derived from a build id, and
         * a build id is minted once. Two writers racing on one key would mean
         * the same build ingesting twice, which §10.3's UNIQUE content_key and
         * the in-flight build constraint already prevent. Said out loud because
         * "check-then-act" should always prompt the question.
         */
        if ($this->filesystem()->exists($key)) {
            throw ArtifactWriteRefused::keyExists($key);
        }

        $this->filesystem()->put($key, $contents);
        $this->enforceImmutability($key);
    }

    public function exists(string $key): bool
    {
        return $this->filesystem()->exists($key);
    }

    public function get(string $key): ?string
    {
        if (! $this->filesystem()->exists($key)) {
            return null;
        }

        $contents = $this->filesystem()->get($key);

        return is_string($contents) ? $contents : null;
    }

    /** @return list<string> */
    public function list(string $prefix): array
    {
        $files = $this->filesystem()->allFiles($prefix);

        // sort() reindexes in place, so the result is already a list.
        sort($files, SORT_STRING);

        return $files;
    }

    public function deletePrefix(string $prefix): void
    {
        $this->filesystem()->deleteDirectory($prefix);
    }

    public function sizeOfPrefix(string $prefix): int
    {
        $total = 0;

        foreach ($this->list($prefix) as $file) {
            $total += $this->filesystem()->size($file);
        }

        return $total;
    }

    public function buildIds(): array
    {
        return self::idsUnder($this->filesystem()->directories('builds'));
    }

    public function quarantineSweepIds(): array
    {
        return self::idsUnder($this->filesystem()->directories('quarantine'));
    }

    public function newestUnder(string $prefix): ?int
    {
        $newest = null;

        foreach ($this->list($prefix) as $file) {
            $newest = max($newest ?? 0, $this->filesystem()->lastModified($file));
        }

        return $newest;
    }

    /**
     * The ids the last segment of each directory names, skipping any that is
     * not a canonical UUID.
     *
     * @param  array<array-key, string>  $directories
     * @return list<string> raw 16 bytes each
     */
    private static function idsUnder(array $directories): array
    {
        $ids = [];

        foreach ($directories as $directory) {
            $segment = basename($directory);
            $id = Uuid::tryToBytes($segment);

            // Canonical text only: a name that merely decodes is not one this store wrote.
            if ($id !== null && Uuid::toText($id) === $segment) {
                $ids[] = $id;
            }
        }

        sort($ids, SORT_STRING);

        return $ids;
    }

    protected function filesystem(): Filesystem
    {
        return Storage::disk($this->disk);
    }

    /**
     * Make a written object as hard to change as the backing store allows.
     *
     * Separate from {@see self::put()} because this is the one thing the two
     * drivers cannot share: a POSIX filesystem and an object store have
     * genuinely different mechanisms, and pretending otherwise would mean one
     * of them silently doing nothing.
     */
    abstract protected function enforceImmutability(string $key): void;
}
