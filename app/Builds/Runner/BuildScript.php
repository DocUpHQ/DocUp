<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Builds\Runner;

use App\Builds\RunSpecification;

/**
 * Where §8.4.10's build script lives on disk: outside every workspace, in a
 * tree no container can write.
 *
 * 🛑 **Why the script is not in the workspace (S2-01, CWE-59).** It used to
 * be written to `<workspace>/.docup/build.sh` with `file_put_contents()`,
 * then `chmod`ed and `chown`ed. The workspace is bind-mounted read-write
 * into every stage, so a previous stage could replace `.docup/build.sh` with
 * a symbolic link — a `post_checkout` hook is enough. The runner is root and
 * follows links in its own mount namespace, so the next stage's script went
 * to whatever the link named, `/app/routes/console.php` included: the
 * application's own code, executed by the scheduler beside the database
 * credentials. Checking `is_link()` first would only move the bug: the fix
 * is to never write through a path untrusted code can change.
 *
 * So the script goes to `<workspace_root>/.scripts/<volume>/<stage>-<random>/build.sh`:
 *
 *  - `.scripts` can never be a workspace, because a workspace name must
 *    start with `[a-z0-9]` ({@see Workspace::pathFor()}). No container
 *    mounts it, or any directory above the stage directory.
 *  - The stage directory is new for every run: `mkdir()` fails on anything
 *    already at that name, symbolic links included. The file is then opened
 *    `x` (O_CREAT|O_EXCL), which also refuses an existing link, so a stale
 *    or planted entry is an error rather than a target.
 *  - The container sees the stage directory alone, **read-only**, at
 *    {@see RunSpecification::SCRIPT_DIRECTORY}. A build can read its script
 *    and nothing else here, and cannot change it under itself.
 *
 * The root is the workspace root, not a new configured path, for one reason:
 * the Docker daemon resolves a bind source on the host, and the workspace
 * root is the one directory already guaranteed to have the same path on the
 * host and in the runner ({@see Workspace}).
 */
final class BuildScript
{
    /** The name of the tree under the workspace root. Never a valid workspace name. */
    public const DIRECTORY = '.scripts';

    /**
     * Write the stage's script and return the host directory to mount.
     *
     * @return string the stage directory, to be bind-mounted read-only at
     *                {@see RunSpecification::SCRIPT_DIRECTORY}
     *
     * @throws \LogicException when the specification carries no script
     * @throws \RuntimeException when any part of the tree is not a real
     *                           directory, or the file cannot be created
     *                           exclusively
     */
    public static function write(RunSpecification $spec): string
    {
        if ($spec->script === null) {
            throw new \LogicException('this stage carries no script');
        }

        $volumeDirectory = self::volumeDirectory($spec->volume);

        self::realDirectory(dirname($volumeDirectory));
        self::realDirectory($volumeDirectory);

        /*
         * 128 bits of CSPRNG in the name: a retried stage must not find the
         * previous attempt's directory, and nothing outside the runner can
         * predict where the next one goes.
         */
        $stage = $spec->stage->value.($spec->pass === '' ? '' : '-'.$spec->pass);
        $directory = $volumeDirectory.'/'.$stage.'-'.bin2hex(random_bytes(16));

        if (! @mkdir($directory, 0o755)) {
            throw new \RuntimeException('could not create a fresh script directory');
        }

        // Explicit rather than umask-dependent: uid 10001 in the container
        // reads the script through the "other" bits.
        @chmod($directory, 0o755);

        $handle = @fopen($directory.'/build.sh', 'xb');

        if ($handle === false) {
            throw new \RuntimeException('could not create the build script exclusively');
        }

        $written = fwrite($handle, $spec->script);
        fclose($handle);

        if ($written !== strlen($spec->script)) {
            throw new \RuntimeException('the build script was written short');
        }

        /*
         * Read-only to everybody, so a mistaken writable mount would still
         * not let a build change what it runs. `chmod` by path is safe here
         * and only here: the directory was created a moment ago by this
         * process, and nothing else can write into it.
         */
        @chmod($directory.'/build.sh', 0o444);

        return $directory;
    }

    /**
     * Remove one stage's script directory once its container is gone.
     *
     * Refuses anything that is not a directory this class names, so a wrong
     * argument cannot become a recursive delete somewhere else.
     */
    public static function discard(string $directory): void
    {
        $tree = Workspace::root().'/'.self::DIRECTORY.'/';

        if (! str_starts_with($directory, $tree) || str_contains($directory, '..')) {
            return;
        }

        Workspace::remove($directory);
    }

    /**
     * The per-workspace directory every stage's script directory sits in.
     *
     * @throws \InvalidArgumentException when `$volume` is not a workspace name
     */
    public static function volumeDirectory(string $volume): string
    {
        // pathFor() validates the name; the script tree uses the same one.
        Workspace::pathFor($volume);

        return Workspace::root().'/'.self::DIRECTORY.'/'.$volume;
    }

    /**
     * Create `$path` if it is missing, and refuse it if it is a symbolic link
     * or anything other than a directory.
     *
     * No container mounts these directories, so a link here means something
     * other than a build is wrong with the host. Refusing is still cheaper
     * than reasoning about it.
     *
     * @throws \RuntimeException when `$path` is a link, not a directory, or cannot be created
     */
    private static function realDirectory(string $path): void
    {
        if (! is_link($path) && ! file_exists($path)) {
            if (! @mkdir($path, 0o755) && ! is_dir($path)) {
                throw new \RuntimeException('could not create the script tree');
            }
        }

        clearstatcache(true, $path);

        if (is_link($path) || ! is_dir($path)) {
            throw new \RuntimeException('the script tree is not a plain directory: '.basename($path));
        }
    }
}
