<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Builds\Runner;

use App\Builds\BuildConfig;
use App\Builds\RunSpecification;

/**
 * The build workspace on disk, and §8.5.18's disk limit measured against it.
 *
 * 🛑 **Why the runner can see a build's files at all.** The workspace root
 * is bind-mounted into the runner at the same path it has on the host, so
 * the directory the daemon mounts into a build container is literally the
 * directory this process can `stat`. §8.5.18 requires an **enforced** disk
 * limit, explicitly contrasted with "Read the Docs' unenforced soft
 * limits", and the two ways to hand the kernel that job were both measured
 * and both refused — `--storage-opt size=` needs
 * overlay-on-xfs with pquota, and a `type=tmpfs` volume is remounted empty
 * for every container, which loses the checkout between stages.
 *
 * So the limit is enforced by measurement, from a process outside the
 * sandbox, on a cadence short enough that the overshoot is bounded by
 * whatever a build can write in one tick.
 */
final class Workspace
{
    /** The kernel's PATH_MAX: a longer path can be made step by step, and not named whole. */
    private const int LONGEST_PATH = 4096;

    /** What one file, directory or link counts as at least: a block, and an inode. */
    private const int ENTRY_BYTES = 4096;

    /**
     * Directories waiting to be read, at most (RM-576). A directory holding a
     * million subdirectories put a million paths on the stack, past the
     * runner's memory limit, before the walk had counted enough to stop.
     */
    public const int MAX_PENDING_DIRECTORIES = 131072;

    private const float REMOVE_SECONDS = 300.0;

    /**
     * The host path for a workspace name.
     *
     * 🛑 The name is a {@see RunSpecification} `volume`, which
     * that class validates against `[a-z0-9][a-z0-9_.-]{0,62}` — no
     * slashes, no `..`, no leading dot. That validation is what makes
     * appending it to a root safe, so it is restated here rather than
     * assumed: a path assembled from an unchecked name is a traversal, and
     * this one is handed to the container runtime as a bind source.
     */
    public static function pathFor(string $volume): string
    {
        if (preg_match('/^[a-z0-9][a-z0-9_.-]{0,62}$/', $volume) !== 1) {
            throw new \InvalidArgumentException('not a workspace name: '.substr($volume, 0, 64));
        }

        return self::root().'/'.$volume;
    }

    /**
     * The workspace name of a build.
     *
     * @param  string  $buildId  32 lowercase hex characters
     */
    public static function volumeFor(string $buildId): string
    {
        return BuildConfig::string('volume_prefix', 'docup-build-').$buildId;
    }

    /**
     * Workspaces nobody has touched for longer than any build can run.
     *
     * 🛑 RM-564's safety net: a worker killed mid-build never leaves its
     * release (Spool::requestRelease()), so the runner sweeps what is older
     * than the longest build. Only names this class makes are considered; the
     * scripts directory beside them is not a workspace.
     *
     * @param  int  $seconds  how old is abandoned
     * @return list<string> workspace names
     */
    public static function abandoned(int $seconds): array
    {
        $prefix = BuildConfig::string('volume_prefix', 'docup-build-');
        $names = [];

        foreach (glob(self::root().'/'.$prefix.'*', GLOB_ONLYDIR) ?: [] as $path) {
            $name = basename($path);
            $changed = @filemtime($path);

            if (preg_match('/^[a-z0-9][a-z0-9_.-]{0,62}$/', $name) === 1 && $changed !== false && $changed < time() - $seconds) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /** The configured workspace root, without a trailing slash. */
    public static function root(): string
    {
        return rtrim(BuildConfig::string('workspace_root', '/var/lib/docup/workspaces'), '/');
    }

    /** True when the runner can see the workspace root at all. */
    public static function rootIsVisible(): bool
    {
        return is_dir(BuildConfig::string('workspace_root', '/var/lib/docup/workspaces'));
    }

    /**
     * Bytes used by a workspace, stopping as soon as `$ceiling` is passed.
     *
     * 🛑 **The early exit is the design, not an optimisation.** This runs
     * in the loop that reads a container's output, so its cost has to be
     * proportional to the question being asked — and the question is "is
     * this build over its limit", not "exactly how large is it". A build
     * writing a 10 GB file is detected after one `stat`; a build with
     * fifty thousand small files under the cap is the slow case, and it is
     * the case where there is no urgency.
     *
     * Symlinks are not followed. A build that symlinks `/usr` into its
     * workspace has not used any disk, and following it would both
     * mis-measure and walk out of the tree being measured.
     *
     * 🛑 RM-459: what a build can hide from the walk counts against it.
     *
     *  - A file counts its length or its blocks, whichever is more. A sparse file
     *    uses no disk until something copies it, and collecting the output does.
     *  - Every entry counts one block, or a build could use every inode of the
     *    host with empty files and still measure nothing.
     *  - A directory that is there and cannot be read, or whose path is longer
     *    than the kernel takes, is over any limit. What is in it is not known.
     *  - So is a tree with more directories waiting to be read than
     *    MAX_PENDING_DIRECTORIES (RM-576).
     *
     * @param  string  $path  the workspace
     * @param  int  $ceiling  stop counting once past this
     * @param  int  $maxPending  directories waiting to be read, at most
     * @return int the bytes, or PHP_INT_MAX when part of the tree cannot be measured
     */
    public static function bytesUsed(string $path, int $ceiling = PHP_INT_MAX, int $maxPending = self::MAX_PENDING_DIRECTORIES): int
    {
        if (! is_dir($path)) {
            return 0;
        }

        $total = 0;
        $stack = [$path];

        while ($stack !== []) {
            $directory = array_pop($stack);
            $handle = @opendir($directory);

            if ($handle === false) {
                clearstatcache();

                // Gone since it was listed, which a running build does all the time.
                if (@lstat($directory) === false) {
                    continue;
                }

                return PHP_INT_MAX;
            }

            while (($entry = readdir($handle)) !== false) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }

                $full = $directory.'/'.$entry;

                if (strlen($full) >= self::LONGEST_PATH) {
                    closedir($handle);

                    return PHP_INT_MAX;
                }

                $stat = @lstat($full);

                if ($stat === false) {
                    continue;
                }

                $kind = $stat['mode'] & 0o170000;
                $total += max(
                    self::ENTRY_BYTES,
                    $kind === 0o100000 ? $stat['size'] : 0,
                    max(0, $stat['blocks']) * 512,
                );

                if ($total > $ceiling) {
                    closedir($handle);

                    return $total;
                }

                if ($kind === 0o040000) {
                    // More waiting than any build makes: not measured, so over (RM-576).
                    if (count($stack) >= $maxPending) {
                        closedir($handle);

                        return PHP_INT_MAX;
                    }

                    $stack[] = $full;
                }
            }

            closedir($handle);
        }

        return $total;
    }

    /**
     * Remove a workspace.
     *
     * 🛑 Refuses to walk out of the configured root. The caller passes a
     * path this class produced, so the check should never fire — which is
     * exactly why it is here: a recursive delete that trusts its argument
     * is one bad refactor away from removing something else.
     */
    public static function remove(string $path): void
    {
        $root = self::root();

        if (! str_starts_with($path, $root.'/') || str_contains($path, '..') || ! is_dir($path)) {
            return;
        }

        /*
         * 🛑 `rm`, which opens each directory from the one above it (RM-459). A
         * path is limited to 4,096 bytes and a tree is not: a build that nests
         * past that made directories nothing here could name, so their space was
         * never given back. It removes links and follows none.
         */
        $removed = Subprocess::run(['rm', '-rf', '--', $path], self::REMOVE_SECONDS);

        clearstatcache();

        if (is_dir($path)) {
            logger()->warning('a build workspace could not be removed', [
                'path' => $path,
                'stopped' => $removed->stopped,
                'error' => substr($removed->error, 0, 500),
            ]);
        }
    }
}
