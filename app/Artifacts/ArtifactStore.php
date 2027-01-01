<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Artifacts;

/**
 * Write-once storage for artifact trees (§8.8.1, §10.3).
 *
 * 🛑 **Every key is derived from the build id alone.** §8.8.1: "No project
 * slug, version slug, language or user-supplied name MUST appear in any storage
 * key, so renaming can never strand or invalidate stored artifacts." That is
 * why {@see self::keyFor()} takes a build id and a media type and nothing else,
 * and why an architecture test asserts the shape — a slug in a key is the kind
 * of convenience that only hurts the first time somebody renames a project,
 * by which point every stored artifact is unreachable.
 *
 * 🛑 **Write-once.** An artifact that can be overwritten is an artifact whose
 * published bytes are not the bytes that were reviewed, and §8.8.5 depends on
 * the previous build remaining "intact and immediately re-selectable" for
 * rollback. Implementations refuse to write a key that already exists rather
 * than silently replacing it.
 *
 * The two drivers §17 asks for sit behind this: {@see LocalArtifactStore} and
 * {@see S3ArtifactStore}. They share their path handling through
 * {@see FilesystemArtifactStore} because both are Flysystem adapters
 * underneath; they differ in how write-once is actually enforced, which is the
 * part that cannot be shared.
 */
interface ArtifactStore
{
    /**
     * Everything one build owns, as a prefix.
     *
     * 🛑 Exists so that §8.8.1's key grammar has exactly **one** construction
     * site, which an architecture test asserts by counting the places that
     * write the literal `'builds/'`. The Publisher needs this prefix to sweep a
     * refused build's objects, and it built the string itself until that test
     * caught it — which is precisely how a slug reaches a storage key: not by
     * anyone deciding to put one there, but by a second place that assembles
     * the path and later grows a convenience.
     *
     * @param  string  $buildId  raw 16 bytes, as every key in this schema is
     */
    public function prefixFor(string $buildId): string;

    /**
     * Everything one SWEEP owns, as a prefix: §10.3's `quarantine/<sweep_id>/`.
     *
     * 🛑 The second key grammar in this schema, and here for the same reason
     * the first one is: one construction site. §8.8.9 requires swept objects to
     * be moved "to a quarantine prefix with a 14-day grace before permanent
     * deletion", and a collector that assembled that path itself would be a
     * second place that knows where bytes live — which is how the wrong prefix
     * eventually gets deleted.
     *
     * Keyed by the SWEEP and not by the build, deliberately: an operator
     * restoring from quarantine is recovering from one bad run, so the unit of
     * recovery is the run. A per-build quarantine would make them hunt.
     *
     * @param  string  $sweepId  raw 16 bytes
     */
    public function quarantinePrefixFor(string $sweepId): string;

    /**
     * Move every object under one prefix to another, returning how many moved.
     *
     * 🛑 A move, not a copy-then-delete by the caller, because the window
     * between the two is the dangerous part: a copy that succeeds and a delete
     * that fails leaves the bytes in two places and §8.8.10's quota counting
     * twice, and the reverse leaves a published build with no bytes. Neither
     * driver can make it atomic across a whole prefix — an object store has no
     * directory to rename — so this is per-object and the caller must treat a
     * partial result as a partial result.
     *
     * Returns the number of objects moved rather than void, so a caller can
     * tell "nothing was there" from "everything moved".
     */
    public function movePrefix(string $from, string $to): int;

    /**
     * The storage key for one media type of one build.
     *
     * @param  string  $buildId  raw 16 bytes, as every key in this schema is
     * @param  string  $mediaType  one of §10.3's formats
     */
    public function keyFor(string $buildId, string $mediaType): string;

    /**
     * Write a file, refusing to replace an existing key.
     *
     * @param  resource|string  $contents
     *
     * @throws Exceptions\ArtifactWriteRefused when the key already exists
     */
    public function put(string $key, mixed $contents): void;

    /** Whether a key exists. */
    public function exists(string $key): bool;

    /** Read a file back, or null when the key does not exist. */
    public function get(string $key): ?string;

    /**
     * Every key under a prefix, sorted.
     *
     * @return list<string>
     */
    public function list(string $prefix): array;

    /**
     * Delete everything under a prefix.
     *
     * 🛑 Only for §8.8.9 garbage collection and for a build that failed before
     * publication. Never for a published build: §8.8.5 requires the previous
     * build to stay re-selectable, and §8.8.9 routes sweeps through a
     * quarantine prefix with a 14-day grace rather than deleting outright.
     */
    public function deletePrefix(string $prefix): void;

    /** Total bytes under a prefix, for quota reporting. */
    public function sizeOfPrefix(string $prefix): int;

    /**
     * Every build id that has a prefix in the store, whether or not a row
     * names it (RM-820, §8.8.9).
     *
     * 🛑 The collector starts from build rows, so a tree stored by a process
     * killed before it wrote its row is found only by starting from the
     * store. A directory name that is not a build id is left out, never
     * guessed at.
     *
     * @return list<string> raw 16 bytes each
     */
    public function buildIds(): array;

    /**
     * Every sweep id that has a prefix under the quarantine (§10.3).
     *
     * @return list<string> raw 16 bytes each
     */
    public function quarantineSweepIds(): array;

    /**
     * When the newest object under a prefix was written, as a Unix
     * timestamp, or null when the prefix holds nothing.
     */
    public function newestUnder(string $prefix): ?int;

    /** The driver's name, for `doctor` and for build provenance. */
    public function driver(): string;
}
