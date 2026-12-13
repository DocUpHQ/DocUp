<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Operations\Backup;
use App\Operations\BackupItem;
use App\Operations\BackupKind;
use App\Operations\OperatorAudit;
use Illuminate\Console\Command;

/**
 * `docup:backup` — §15.2's backup set, written in §15.2's order.
 *
 * The destination is a directory, not a tar: the artifact tree is the largest
 * thing here and an operator's own `tar`, `restic` or snapshot tool does a
 * better job of packing, deduplicating and encrypting it than anything this
 * command could embed. What this command owns is knowing WHAT to copy, in what
 * order, and what is deliberately missing — which is the part §15.2 calls
 * non-obvious and the part no generic tool can know.
 *
 * 🛑 It prints the three operator-held keys and what losing each costs, every
 * run, pass or fail. That text is the only reason an operator reads this output
 * on a good day, and a good day is when they still have the keys.
 */
final class BackupCommand extends Command
{
    protected $signature = 'docup:backup
        {--destination= : Directory to write into; defaults to config operations.backup.destination plus a UTC timestamp}
        {--checksums : Record a SHA-256 per file; costs a full read of the artifact tree}
        {--skip-table=* : Omit a table from the dump; every omission is recorded in the manifest}
        {--json : Machine-readable output}';

    protected $description = 'Write the SPEC 15.2 backup set: artifacts, then the database, with a manifest';

    /** Write the §15.2 backup set: artifacts, then the database, with a manifest. */
    public function handle(Backup $backup): int
    {
        $destination = $this->destination();

        /** @var list<string> $skip */
        $skip = array_values(array_map('strval', (array) $this->option('skip-table')));

        // §8.22.4: a backup set holds everything, so it is recorded before
        // the first byte of it is written. The event is in the set it opens.
        OperatorAudit::record('installation.backed_up', 'installation', ['skipped_tables' => count($skip)]);

        try {
            $manifest = $backup->write($destination, $this->option('checksums') === true, $skip);
        } catch (\RuntimeException $failure) {
            if ($this->option('json') === true) {
                $this->line((string) json_encode(['error' => $failure->getMessage()], JSON_THROW_ON_ERROR));
            } else {
                $this->newLine();
                $this->line('  <fg=red>backup refused</> '.$failure->getMessage());
                $this->newLine();
            }

            return self::FAILURE;
        }

        if ($this->option('json') === true) {
            $this->line((string) json_encode(
                ['destination' => $destination] + $manifest,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
            ));

            return self::SUCCESS;
        }

        $this->render($destination, $manifest);

        return self::SUCCESS;
    }

    private function destination(): string
    {
        $given = $this->option('destination');

        if (is_string($given) && $given !== '') {
            return rtrim($given, '/');
        }

        $root = config('operations.backup.destination');
        $root = is_string($root) && $root !== '' ? rtrim($root, '/') : '/var/lib/docup/backups';

        return $root.'/'.gmdate('Ymd\THis\Z');
    }

    /** @param  array<string, mixed>  $manifest */
    private function render(string $destination, array $manifest): void
    {
        /** @var array<string, array<string, mixed>> $items */
        $items = is_array($manifest['items'] ?? null) ? $manifest['items'] : [];

        $this->newLine();
        $this->line('  <options=bold>Backup written</> '.$destination);
        $this->newLine();

        $rows = [];

        foreach (BackupItem::inRestoreOrder() as $item) {
            $recorded = $items[$item->value] ?? [];
            $kind = is_string($recorded['kind'] ?? null) ? $recorded['kind'] : $item->kind()->value;
            $size = match (true) {
                isset($recorded['files']) => (string) $recorded['files'].' files, '.$this->bytes($recorded['bytes'] ?? 0),
                isset($recorded['rows']) => (string) $recorded['rows'].' rows, '.$this->bytes($recorded['bytes'] ?? 0),
                default => '',
            };

            $rows[] = [
                $item->value,
                BackupKind::from($kind)->label(),
                $size,
            ];
        }

        $this->table(['member', 'held', 'size'], $rows);

        $this->newLine();
        $this->line('  <options=bold>Keys this backup does not contain</>');
        $this->newLine();

        /** @var array<string, string|null> $keys */
        $keys = is_array($manifest['keys'] ?? null) ? $manifest['keys'] : [];

        foreach (BackupItem::ofKind(BackupKind::OperatorHeld) as $item) {
            $variable = (string) $item->variable();
            $fingerprint = $keys[$variable] ?? null;

            $this->line('  '.$variable.'  '.($fingerprint === null
                ? '<fg=yellow>not configured</>'
                : '<fg=green>'.$fingerprint.'</>'));
            $this->line('    '.(string) $item->reason());
        }

        $this->newLine();
        $this->line('  Restore with: <options=bold>docup:restore --source='.$destination.'</>');
        $this->newLine();
    }

    private function bytes(mixed $bytes): string
    {
        $value = is_numeric($bytes) ? (float) $bytes : 0.0;

        foreach (['B', 'KiB', 'MiB', 'GiB', 'TiB'] as $unit) {
            if ($value < 1024 || $unit === 'TiB') {
                return round($value, $unit === 'B' ? 0 : 1).' '.$unit;
            }

            $value /= 1024;
        }

        return (string) $bytes;
    }
}
