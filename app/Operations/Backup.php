<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Operations;

use Illuminate\Support\Facades\DB;

/**
 * Writes a backup: §15.2's set, in §15.2's order, with a manifest.
 *
 * 🛑 **Artifacts before the database.** §15.2 gives the reason — "version rows
 * reference build ids" — and the consequence of reversing it is not a failed
 * restore but a working one that serves 404s: every row resolves, every
 * authorisation decision is correct, and the edge finds no file. `BackupItem`
 * declares the order and `BackupSetTest` asserts this class follows it.
 *
 * 🛑 **The manifest is written last.** It is therefore the commit record: a
 * backup interrupted halfway has no `manifest.json`, and `Restore` refuses a
 * directory without one. The alternative — writing the manifest first, as a
 * header — produces a directory that describes a complete backup and contains
 * part of one, which is the single worst artefact in this whole phase.
 *
 * 🛑 **An object-store artifact disk is not copied.** §15.2 says "the artifact
 * tree **or** object store", and a bucket is not something a PHP process should
 * stream through itself to a local directory: it is the operator's replication
 * and versioning to configure. The manifest records the bucket as operator-held
 * with that sentence in it, rather than silently omitting the largest member of
 * the set.
 */
final class Backup
{
    public const string FORMAT = 'docup.backup/1';

    public const string MANIFEST = 'manifest.json';

    /** Written when `--checksums` is passed; the input to `restore --verify`. */
    public const string CHECKSUMS = 'checksums.sha256';

    /** @param  DatabaseDump  $dump  the database half of a backup (§15.2) */
    public function __construct(private readonly DatabaseDump $dump) {}

    /**
     * @param  list<string>  $skipTables
     * @return array<string, mixed> the manifest, as written
     *
     * @throws \RuntimeException when the destination is not usable
     */
    public function write(string $destination, bool $checksums = false, array $skipTables = []): array
    {
        /*
         * 🛑 Every file and directory this writes is its owner's alone. The
         * dump holds password hashes, reader identities and sealed secrets,
         * and in a destination the operator made first, usually 0755, it was
         * written 0644, readable by every account on the host (RM-803,
         * B31-8). The time-stamped default was already 0700.
         */
        $previous = umask(0o077);

        try {
            return $this->writeEverything($destination, $checksums, $skipTables);
        } finally {
            umask($previous);
        }
    }

    /**
     * @param  list<string>  $skipTables
     * @return array<string, mixed> the manifest, as written
     *
     * @throws \RuntimeException when the destination is not usable
     */
    private function writeEverything(string $destination, bool $checksums, array $skipTables): array
    {
        $this->prepare($destination);

        $lines = [];

        /*
         * 🛑 The database first, then the files (RM-665, §15.2). Copying the
         * artifacts takes minutes to hours on a live installation; a build
         * published meanwhile had its rows in the later dump and its bytes in
         * no copy, so it restored as a 404. Every file a dumped row names is
         * now on disk before the copy starts, and a file the dump does not
         * name is only an orphan the collector reclaims. The restore order
         * is unchanged: files first, then the database that names them, and
         * the manifest lists the items in that order.
         */
        $database = $this->writeDatabase($destination, $skipTables, $checksums, $lines);
        $items = [];

        foreach (BackupItem::inRestoreOrder() as $item) {
            $items[$item->value] = match ($item) {
                BackupItem::Database => $database,
                BackupItem::Artifacts => $this->copyDisk($item, 'artifacts', $destination, $checksums, $lines),
                BackupItem::ThemeAssets => $this->copyDisk($item, 'theme-assets', $destination, $checksums, $lines),
                default => $this->declaration($item),
            };
        }

        if ($checksums) {
            sort($lines);
            file_put_contents($destination.'/'.self::CHECKSUMS, implode(PHP_EOL, $lines).PHP_EOL);
        }

        $manifest = [
            'format' => self::FORMAT,
            'created_at' => gmdate('c'),
            'release' => config('docup.release') ?? 'unknown',
            'checksums' => $checksums,
            'keys' => KeyFingerprint::current(),
            'items' => $items,
        ];

        file_put_contents(
            $destination.'/'.self::MANIFEST,
            json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).PHP_EOL,
        );

        return $manifest;
    }

    /**
     * 🛑 A non-empty destination is refused rather than merged into.
     *
     * Two backups sharing a directory produce one manifest describing some of
     * each, and the artifact trees interleave by path, so the result restores
     * without error and serves a mixture of two installations.
     */
    private function prepare(string $destination): void
    {
        if (! is_dir($destination) && ! mkdir($destination, 0o700, true) && ! is_dir($destination)) {
            throw new \RuntimeException('the destination could not be created: '.$destination);
        }

        if (! is_writable($destination)) {
            throw new \RuntimeException('the destination is not writable: '.$destination);
        }

        $entries = array_diff((array) scandir($destination), ['.', '..']);

        if ($entries !== []) {
            throw new \RuntimeException(
                'the destination is not empty, and a backup is never merged into another: '.$destination,
            );
        }
    }

    /**
     * @param  list<string>  $skipTables
     * @param  list<string>  $lines
     * @return array<string, mixed>
     */
    private function writeDatabase(string $destination, array $skipTables, bool $checksums, array &$lines): array
    {
        $item = BackupItem::Database;
        $path = (string) $item->path();
        $full = $destination.'/'.$path;

        $handle = fopen($full, 'wb');

        if ($handle === false) {
            throw new \RuntimeException('the dump file could not be opened for writing: '.$full);
        }

        try {
            $summary = $this->dump->writeTo($handle, $skipTables);
        } finally {
            fclose($handle);
        }

        if ($checksums) {
            $lines[] = hash_file('sha256', $full).'  '.$path;
        }

        return [
            'kind' => $item->kind()->value,
            'describes' => $item->describes(),
            'path' => $path,
            'bytes' => (int) filesize($full),
            'digest' => hash_file('sha256', $full),
            'schema' => $summary['schema'],
            'server' => $summary['server'],
            'tables' => count($summary['tables']),
            'rows' => array_sum($summary['tables']),
            'skipped_tables' => $summary['skipped'],
            'triggers' => count($summary['triggers']),
        ];
    }

    /**
     * @param  list<string>  $lines
     * @return array<string, mixed>
     */
    private function copyDisk(BackupItem $item, string $disk, string $destination, bool $checksums, array &$lines): array
    {
        $driver = config('filesystems.disks.'.$disk.'.driver');

        if ($driver !== 'local') {
            return [
                'kind' => BackupKind::OperatorHeld->value,
                'describes' => $item->describes(),
                'driver' => is_string($driver) ? $driver : 'unknown',
                'reason' => 'the disk is not local, so this member is the operator'
                    ."'s replication and versioning to configure; SPEC 15.2 says "
                    .'"the artifact tree OR object store" and a bucket is not streamed '
                    .'through PHP into a directory',
            ];
        }

        $root = config('filesystems.disks.'.$disk.'.root');
        $root = is_string($root) ? rtrim($root, '/') : '';
        $path = (string) $item->path();
        $target = $destination.'/'.$path;

        if ($root === '' || ! is_dir($root)) {
            $this->assertNothingExpected($item);

            return [
                'kind' => $item->kind()->value,
                'describes' => $item->describes(),
                'path' => $path,
                'files' => 0,
                'bytes' => 0,
                'tree_digest' => $this->treeDigest([]),
                'note' => 'the disk root does not exist yet; nothing has been written to it',
            ];
        }

        if (! mkdir($target, 0o700, true) && ! is_dir($target)) {
            throw new \RuntimeException('the archive directory could not be created: '.$target);
        }

        $files = 0;
        $bytes = 0;
        $tree = [];

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST,
        );

        foreach ($iterator as $entry) {
            /** @var \SplFileInfo $entry */
            $relative = substr($entry->getPathname(), strlen($root) + 1);
            $relative = str_replace(DIRECTORY_SEPARATOR, '/', $relative);

            if ($entry->isDir()) {
                if (! is_dir($target.'/'.$relative) && ! mkdir($target.'/'.$relative, 0o700, true)) {
                    throw new \RuntimeException('a directory could not be created in the archive: '.$relative);
                }

                continue;
            }

            if (! $entry->isFile()) {
                continue;
            }

            if (! copy($entry->getPathname(), $target.'/'.$relative)) {
                throw new \RuntimeException('a file could not be copied into the archive: '.$relative);
            }

            FileDate::keep($entry, $target.'/'.$relative);

            $size = (int) $entry->getSize();
            $files++;
            $bytes += $size;
            $tree[] = $relative."\0".$size;

            if ($checksums) {
                $lines[] = hash_file('sha256', $entry->getPathname()).'  '.$path.'/'.$relative;
            }
        }

        if ($files === 0) {
            $this->assertNothingExpected($item);
        }

        return [
            'kind' => $item->kind()->value,
            'describes' => $item->describes(),
            'path' => $path,
            'files' => $files,
            'bytes' => $bytes,
            'tree_digest' => $this->treeDigest($tree),
        ];
    }

    /**
     * 🛑 A disk with no files, when the database says there should be some,
     * fails the backup.
     *
     * An artifact volume that did not mount, or a mistyped root, gave a
     * backup of zero files that exited 0 and printed "Backup written", while
     * retention rotated the good backups out (RM-803, B31-9). An empty disk on
     * an installation with nothing published is still a backup.
     *
     * @throws \RuntimeException when the database names files the disk does not have
     */
    private function assertNothingExpected(BackupItem $item): void
    {
        $table = match ($item) {
            BackupItem::Artifacts => 'build_outputs',
            BackupItem::ThemeAssets => 'theme_assets',
            default => null,
        };

        if ($table !== null && DB::table($table)->exists()) {
            throw new \RuntimeException(sprintf(
                'the %s disk holds no files, but the database names %s; is the volume mounted?',
                $item->value,
                $table,
            ));
        }
    }

    /**
     * A digest over the file list and sizes, not the bytes.
     *
     * 🛑 What it proves and what it does not, because the difference matters at
     * three in the morning: it catches a missing file, an extra file and a
     * truncated file, which are what an interrupted or out-of-space copy
     * produces. It does NOT catch a file whose contents changed while keeping
     * its length. `--checksums` is for that, and it costs a full read of the
     * tree, which is why it is not the default on a store §9.2 sizes in
     * hundreds of gigabytes.
     *
     * @param  list<string>  $tree
     */
    private function treeDigest(array $tree): string
    {
        sort($tree);

        return hash('sha256', implode("\n", $tree));
    }

    /** @return array<string, mixed> */
    private function declaration(BackupItem $item): array
    {
        return array_filter([
            'kind' => $item->kind()->value,
            'describes' => $item->describes(),
            'variable' => $item->variable(),
            'reason' => $item->reason(),
        ], static fn (mixed $value): bool => $value !== null);
    }
}
