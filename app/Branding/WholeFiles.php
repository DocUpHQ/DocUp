<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Branding;

use Illuminate\Contracts\Filesystem\Filesystem;

/**
 * 🛑 A content-addressed file is whole or absent (§8.14.4, §8.14.11).
 *
 * The theme stylesheets and the uploaded assets are served as `immutable`
 * for a year, under an address that names their bytes. A file left short by
 * a write that failed part way, on a full disk, was taken as present by the
 * next write and served broken for good (RM-800, B30-10, B29-16). So each is
 * written under a temporary name and moved into place, which is a rename on
 * a local disk, and a stored file whose size is not the content's is
 * written again.
 */
final class WholeFiles
{
    /**
     * Write `$contents` at `$path` unless a file of exactly its size is there.
     *
     * @param  Filesystem  $disk  the store's disk
     * @param  string  $path  the content-addressed path
     * @param  string  $contents  the bytes the path names
     */
    public static function ensure(Filesystem $disk, string $path, string $contents): void
    {
        if ($disk->exists($path) && $disk->size($path) === strlen($contents)) {
            return;
        }

        $temporary = $path.'.'.bin2hex(random_bytes(16)).'.part';

        if (! $disk->put($temporary, $contents)) {
            $disk->delete($temporary);

            throw new \RuntimeException('a content-addressed file could not be written: '.$path);
        }

        $disk->move($temporary, $path);
    }
}
