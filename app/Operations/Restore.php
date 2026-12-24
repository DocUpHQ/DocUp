<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Operations;

use App\Support\Invalidation;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Restores a backup written by `Backup`, pre-flight first.
 *
 * 🛑 **Every check that can run before anything is written, runs before
 * anything is written.** A restore is performed by somebody having a bad day,
 * usually once, usually against a host that holds nothing yet — and the
 * failures that matter are the ones that are invisible afterwards. A wrong
 * `APP_KEY` restores perfectly and strands every provider secret (§9.1.7). A
 * truncated dump restores most of a schema. A tree missing a thousand files
 * resolves and 404s. So `preflight()` answers all three from the archive and
 * the environment, and `run()` refuses to start while any of them says no.
 *
 * `--force` exists because a restore is sometimes deliberately partial — onto a
 * host where the keys will be re-entered, for instance (§15.2's "re-enter all
 * IdP secrets" procedure). It does not skip the checks; it carries them out
 * and proceeds anyway, so the findings are still on the operator's screen and
 * still in the exit code.
 */
final class Restore
{
    /** @param  DatabaseRestore  $restore  applies a database dump (§15.2) */
    public function __construct(
        private readonly DatabaseRestore $restore,
    ) {}

    /**
     * @return list<array{status: string, check: string, detail: string}>
     */
    public function preflight(string $source): array
    {
        $findings = [];
        $manifest = $this->manifest($source);

        if ($manifest === null) {
            return [[
                'status' => 'fail',
                'check' => 'Manifest',
                'detail' => 'no readable '.Backup::MANIFEST.' in '.$source
                    .'. The manifest is written last, so a directory without one holds an '
                    .'interrupted backup rather than a complete one.',
            ]];
        }

        $format = $manifest['format'] ?? null;

        $findings[] = $format === Backup::FORMAT
            ? ['status' => 'ok', 'check' => 'Manifest', 'detail' => 'format '.Backup::FORMAT.', written '.self::text($manifest['created_at'] ?? null)]
            : ['status' => 'fail', 'check' => 'Manifest', 'detail' => 'format is '.self::text($format, 'absent').' and this build writes '.Backup::FORMAT];

        foreach ($this->keyFindings($manifest) as $finding) {
            $findings[] = $finding;
        }

        foreach ($this->contentFindings($source, $manifest) as $finding) {
            $findings[] = $finding;
        }

        $findings[] = $this->targetFinding();
        $findings[] = $this->accountFinding();

        return $findings;
    }

    /**
     * @param  list<array{status: string, check: string, detail: string}>  $findings
     */
    public static function blocked(array $findings): bool
    {
        foreach ($findings as $finding) {
            if ($finding['status'] === 'fail') {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{artifacts: int, theme_assets: int, statements: int, triggers: int, trigger_failures: list<string>}
     *
     * @throws \RuntimeException
     */
    public function run(string $source): array
    {
        $manifest = $this->manifest($source);

        if ($manifest === null) {
            throw new \RuntimeException('there is no manifest to restore from');
        }

        // Before anything is dropped: the epochs the live timeline has reached (RM-804, B32-0).
        $floors = Invalidation::restoreFloors();

        $copied = [];

        foreach (BackupItem::inRestoreOrder() as $item) {
            if ($item === BackupItem::Artifacts) {
                $copied['artifacts'] = $this->restoreDisk($item, 'artifacts', $source);
            }

            if ($item === BackupItem::ThemeAssets) {
                $copied['theme_assets'] = $this->restoreDisk($item, 'theme-assets', $source);
            }
        }

        $dump = $source.'/'.(string) BackupItem::Database->path();
        $handle = fopen($dump, 'rb');

        if ($handle === false) {
            throw new \RuntimeException('the dump could not be opened: '.$dump);
        }

        try {
            $applied = $this->restore->apply($handle);
        } finally {
            fclose($handle);
        }

        /*
         * 🛑 Then past them, and the cache emptied. A grant or a cached policy
         * from before the restore must not outlive a revocation made after
         * it, and a policy cached while the tables were half restored must
         * not be read (RM-804, B32-0).
         */
        Invalidation::advancePastRestore($floors);
        Cache::flush();

        return [
            'artifacts' => $copied['artifacts'] ?? 0,
            'theme_assets' => $copied['theme_assets'] ?? 0,
            'statements' => $applied['statements'],
            'triggers' => $applied['triggers'],
            'trigger_failures' => $applied['trigger_failures'],
        ];
    }

    /**
     * 🛑 The whole point of `KeyFingerprint`, spent here.
     *
     * @param  array<string, mixed>  $manifest
     * @return list<array{status: string, check: string, detail: string}>
     */
    private function keyFindings(array $manifest): array
    {
        /** @var array<string, string|null> $recorded */
        $recorded = is_array($manifest['keys'] ?? null) ? $manifest['keys'] : [];
        $current = KeyFingerprint::current();
        $findings = [];

        foreach (BackupItem::ofKind(BackupKind::OperatorHeld) as $item) {
            $variable = $item->variable();

            if ($variable === null) {
                continue;
            }

            $was = $recorded[$variable] ?? null;
            $is = $current[$variable] ?? null;

            if ($was === $is) {
                $findings[] = [
                    'status' => 'ok',
                    'check' => $variable,
                    'detail' => $was === null
                        ? 'not configured when the backup was taken, and not configured here'
                        : 'matches the key that sealed this backup ('.$was.')',
                ];

                continue;
            }

            if ($was === null) {
                $findings[] = [
                    'status' => 'warn',
                    'check' => $variable,
                    'detail' => 'the backup was taken with no '.$variable.' configured, and this '
                        .'environment has one. Nothing in the archive was sealed under it. '.(string) $item->reason(),
                ];

                continue;
            }

            $findings[] = [
                'status' => 'fail',
                'check' => $variable,
                'detail' => $is === null
                    ? $variable.' is not configured here, and this backup was sealed with one ('
                        .$was.'). '.(string) $item->reason()
                    : $variable.' here fingerprints as '.$is.' and this backup was sealed with '
                        .$was.'. '.(string) $item->reason(),
            ];
        }

        return $findings;
    }

    /**
     * @param  array<string, mixed>  $manifest
     * @return list<array{status: string, check: string, detail: string}>
     */
    private function contentFindings(string $source, array $manifest): array
    {
        /** @var array<string, mixed> $items */
        $items = is_array($manifest['items'] ?? null) ? $manifest['items'] : [];
        $findings = [];

        $database = is_array($items[BackupItem::Database->value] ?? null)
            ? $items[BackupItem::Database->value]
            : [];

        $dump = $source.'/'.(string) BackupItem::Database->path();
        $digest = is_string($database['digest'] ?? null) ? $database['digest'] : null;

        if (! is_file($dump)) {
            $findings[] = ['status' => 'fail', 'check' => 'Database dump', 'detail' => 'absent from the archive: '.$dump];
        } elseif ($digest !== null && hash_file('sha256', $dump) !== $digest) {
            $findings[] = [
                'status' => 'fail',
                'check' => 'Database dump',
                'detail' => 'the file does not match the digest the manifest recorded; it is truncated or altered',
            ];
        } else {
            $findings[] = [
                'status' => 'ok',
                'check' => 'Database dump',
                'detail' => self::text($database['tables'] ?? null, '0').' tables, '.self::text($database['rows'] ?? null, '0')
                    .' rows, from MySQL '.self::text($database['server'] ?? null),
            ];
        }

        foreach ([BackupItem::Artifacts, BackupItem::ThemeAssets] as $item) {
            $recorded = is_array($items[$item->value] ?? null) ? $items[$item->value] : [];

            if (($recorded['kind'] ?? null) !== BackupKind::Copied->value) {
                $findings[] = [
                    'status' => 'warn',
                    'check' => ucfirst(str_replace('_', ' ', $item->value)),
                    'detail' => 'not in this archive: '.self::text($recorded['reason'] ?? null, 'no reason recorded'),
                ];

                continue;
            }

            $findings[] = $this->treeFinding($item, $source, $recorded);
        }

        return $findings;
    }

    /**
     * @param  array<string, mixed>  $recorded
     * @return array{status: string, check: string, detail: string}
     */
    private function treeFinding(BackupItem $item, string $source, array $recorded): array
    {
        $label = ucfirst(str_replace('_', ' ', $item->value));
        $path = $source.'/'.(string) $item->path();
        $tree = [];

        if (is_dir($path)) {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            );

            foreach ($iterator as $entry) {
                /** @var \SplFileInfo $entry */
                if (! $entry->isFile()) {
                    continue;
                }

                $relative = str_replace(
                    DIRECTORY_SEPARATOR,
                    '/',
                    substr($entry->getPathname(), strlen($path) + 1),
                );

                $tree[] = $relative."\0".(int) $entry->getSize();
            }
        }

        sort($tree);
        $digest = hash('sha256', implode("\n", $tree));

        if ($digest !== ($recorded['tree_digest'] ?? null)) {
            return [
                'status' => 'fail',
                'check' => $label,
                'detail' => 'the archive holds '.count($tree).' files and the manifest recorded '
                    .self::text($recorded['files'] ?? null, '0').'; the tree digest does not match, so a file is '
                    .'missing, extra or truncated',
            ];
        }

        return [
            'status' => 'ok',
            'check' => $label,
            'detail' => count($tree).' files, '.self::text($recorded['bytes'] ?? null, '0').' bytes, tree digest agrees',
        ];
    }

    /** @return array{status: string, check: string, detail: string} */
    private function targetFinding(): array
    {
        $schema = (string) DB::connection()->getDatabaseName();

        /** @var list<object{c: int}> $rows */
        $rows = DB::select(
            'SELECT COUNT(*) AS c FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = ?',
            [$schema, 'BASE TABLE'],
        );

        $tables = (int) ($rows[0]->c ?? 0);

        if ($tables === 0) {
            return ['status' => 'ok', 'check' => 'Target schema', 'detail' => $schema.' is empty'];
        }

        return [
            'status' => 'warn',
            'check' => 'Target schema',
            'detail' => $schema.' already holds '.$tables.' tables, and every one named in the dump '
                .'will be dropped and replaced. Tables NOT in the dump are left untouched, so a '
                .'restore over a newer schema leaves the newer tables behind.',
        ];
    }

    /**
     * 🛑 Can the account this runs as recreate the tables a restore replaces?
     *
     * Once `deploy/mysql/init/30-application-principal.sql` is applied it
     * cannot, by design (§8.22.1): the application's own account
     * holds no privilege that changes a table's definition, so that it cannot
     * remove the audit log's guards. A restore drops and recreates every
     * table, so it runs as the database's owner. Said before the first `DROP`,
     * because a restore that fails part way leaves neither the old schema nor
     * the new one.
     *
     * @return array{status: string, check: string, detail: string}
     */
    private function accountFinding(): array
    {
        $missing = SchemaPrivileges::missingForMigrations();
        $account = SchemaPrivileges::account();

        if ($missing === []) {
            return ['status' => 'ok', 'check' => 'Database account', 'detail' => $account.' can recreate the schema'];
        }

        return [
            'status' => 'fail',
            'check' => 'Database account',
            'detail' => $account.' lacks '.implode(', ', $missing).', so it cannot recreate the tables a restore '
                .'replaces. That is deliberate once 30-application-principal.sql is applied (SPEC 8.22.1). '
                .'Restore as the database\'s owner (docs/operator/docs/backup.md), then apply '
                .'10-audit-append-only.sql and 30-application-principal.sql again.',
        ];
    }

    /**
     * 🛑 Files are written 0444 by `LocalArtifactStore`, so an existing target
     * cannot be overwritten in place; it is unlinked first. Copying onto a
     * write-once store without this fails on the second restore to the same
     * host, which is the one somebody does under pressure.
     */
    private function restoreDisk(BackupItem $item, string $disk, string $source): int
    {
        $driver = config('filesystems.disks.'.$disk.'.driver');
        $root = config('filesystems.disks.'.$disk.'.root');
        $path = $source.'/'.(string) $item->path();

        if ($driver !== 'local' || ! is_string($root) || $root === '' || ! is_dir($path)) {
            return 0;
        }

        $root = rtrim($root, '/');

        if (! is_dir($root) && ! mkdir($root, 0o755, true) && ! is_dir($root)) {
            throw new \RuntimeException('the disk root could not be created: '.$root);
        }

        $copied = 0;

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST,
        );

        foreach ($iterator as $entry) {
            /** @var \SplFileInfo $entry */
            $relative = str_replace(
                DIRECTORY_SEPARATOR,
                '/',
                substr($entry->getPathname(), strlen($path) + 1),
            );

            $target = $root.'/'.$relative;

            /*
             * 🛑 §8.9.8: a link is refused, never copied. Followed, a link to
             * a file copied what it pointed at into the tree, and the default
             * edge serves what a link points at; ingest has never let one in,
             * so a backup that holds one did not come from DocUp unaltered
             * (RM-778, B43-7).
             */
            if ($entry->isLink()) {
                throw new \RuntimeException('the backup holds a symbolic link, which DocUp never writes: '.$relative);
            }

            if ($entry->isDir()) {
                if (! is_dir($target) && ! mkdir($target, 0o755, true) && ! is_dir($target)) {
                    throw new \RuntimeException('a directory could not be created under the disk root: '.$relative);
                }

                continue;
            }

            if (! $entry->isFile()) {
                continue;
            }

            if (is_file($target) && ! unlink($target)) {
                throw new \RuntimeException('an existing file could not be replaced: '.$target);
            }

            if (! copy($entry->getPathname(), $target)) {
                throw new \RuntimeException('a file could not be restored: '.$relative);
            }

            FileDate::keep($entry, $target);

            chmod($target, 0o444);
            $copied++;
        }

        return $copied;
    }

    /**
     * A manifest value as text.
     *
     * 🛑 Every read from a manifest is `mixed` and will stay that way: the file
     * was written by whichever build took the backup, which on the day this
     * matters is an older one than the code reading it. A cast would turn a
     * field that moved or changed shape into the word `Array` in the middle of
     * an operator's only diagnostic; naming the absence is the honest form.
     */
    private static function text(mixed $value, string $absent = 'unknown'): string
    {
        if (! is_scalar($value)) {
            return $absent;
        }

        return is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
    }

    /** @return array<string, mixed>|null */
    private function manifest(string $source): ?array
    {
        $path = $source.'/'.Backup::MANIFEST;

        if (! is_file($path)) {
            return null;
        }

        $contents = file_get_contents($path);

        if ($contents === false) {
            return null;
        }

        try {
            /** @var array<string, mixed> $manifest */
            $manifest = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        return $manifest;
    }
}
