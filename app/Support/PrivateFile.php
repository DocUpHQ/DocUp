<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Support;

/**
 * A file only its owner can read, from the moment it exists.
 *
 * 🛑 The mode is fixed by the umask in force at open(), not by a chmod
 * afterwards. Between an open() at the default umask (0644, typically) and a
 * later chmod there is a window in which any local account can open the file
 * and keep a descriptor that the chmod does not revoke: it then reads every
 * byte written after. For an escrow of the installation's keys or a
 * container's environment file, that window is the whole exposure (§15.2).
 *
 * 🛑 A link at the path is never followed. PHP's plain-file wrapper resolves
 * symbolic links in the path itself before calling open(2), so `x` mode
 * (O_CREAT|O_EXCL) does NOT refuse one: fopen($link, 'xb') on a dangling link
 * creates the link's target (verified in RM-156; the runner's env file
 * comment had claimed otherwise). So the secret is written to a fresh,
 * unpredictable name beside the target, the handle is checked to be that
 * directory entry and not something a link led to, and the file is then
 * rename(2)d into place, which replaces a link rather than following it.
 *
 * umask() is process-wide. PHP's CLI and FPM workers are single-threaded, so
 * nothing else in the process creates a file while it is narrowed; under a
 * threaded (ZTS) SAPI this would not hold.
 */
final class PrivateFile
{
    /** Permission bits a private file may not carry: group and other, all of them. */
    private const int SHARED_BITS = 0o077;

    /**
     * Create a new, empty file at mode 0600 and return its handle.
     *
     * @return resource an open, writable handle; the caller closes it
     *
     * @throws \RuntimeException when anything already exists at the path (a
     *                           file, or a link, dangling or not), the
     *                           directory refuses the create, the handle is
     *                           not the entry at the path, or the file carries
     *                           group or other bits anyway (a filesystem that
     *                           ignores the umask)
     */
    public static function create(string $path)
    {
        if (is_link($path) || file_exists($path)) {
            throw new \RuntimeException($path.' already exists');
        }

        if (! is_dir(dirname($path))) {
            throw new \RuntimeException('cannot create '.$path.': '.dirname($path).' is not a directory');
        }

        $previous = umask(self::SHARED_BITS);

        try {
            $handle = @fopen($path, 'xb');
        } finally {
            umask($previous);
        }

        if ($handle === false) {
            throw new \RuntimeException('cannot create '.$path.': its directory refuses it, or something took the name first');
        }

        clearstatcache(true, $path);
        $opened = fstat($handle);
        $entry = @lstat($path);

        // The check above and the open are two steps. Whatever raced in
        // between, the handle must be the file at the path itself: a link
        // there now has its own inode, and the file we opened is elsewhere.
        if ($opened === false || $entry === false || $opened['ino'] !== $entry['ino'] || $opened['dev'] !== $entry['dev']) {
            fclose($handle);

            throw new \RuntimeException('the file opened is not the one at '.$path.'; refusing to write a secret through a link');
        }

        if (($opened['mode'] & self::SHARED_BITS) !== 0) {
            fclose($handle);
            @unlink($path);

            throw new \RuntimeException('the filesystem holding '.$path.' did not honour the umask; refusing to write a secret there');
        }

        return $handle;
    }

    /**
     * Write $contents to a private file at $path.
     *
     * The contents go to a private file under a fresh, unpredictable name
     * beside the target, which is then renamed over it. A rename replaces
     * the directory entry: a link at the path is replaced rather than
     * followed, and an old file, whatever its mode and whoever holds it
     * open, never receives a byte of the new contents.
     *
     * Without $replace an existing path is refused. That guard is for the
     * operator who re-runs a command over a file they meant to keep, not a
     * security boundary: something created at the path between the check
     * and the rename is replaced, and the secret still never leaves the
     * private file.
     *
     * @throws \RuntimeException when the path exists and $replace is false,
     *                           or the file cannot be created, written in
     *                           full, or renamed into place; no partial file
     *                           is left behind
     */
    public static function write(string $path, string $contents, bool $replace = false): void
    {
        if (! $replace && (is_link($path) || file_exists($path))) {
            throw new \RuntimeException($path.' already exists');
        }

        $temporary = dirname($path).'/.'.basename($path).'.'.bin2hex(random_bytes(16)).'.tmp';

        $handle = self::create($temporary);
        $written = fwrite($handle, $contents);
        $flushed = fflush($handle);
        fclose($handle);

        if ($written !== strlen($contents) || ! $flushed || ! @rename($temporary, $path)) {
            @unlink($temporary);

            throw new \RuntimeException('could not write '.$path.' in full');
        }
    }
}
