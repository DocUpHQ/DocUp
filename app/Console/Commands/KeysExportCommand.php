<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Operations\BackupItem;
use App\Operations\BackupKind;
use App\Operations\KeyFingerprint;
use App\Operations\OperatorAudit;
use App\Support\PrivateFile;
use Illuminate\Console\Command;

/**
 * `docup:keys:export` — §15.2's key-escrow path.
 *
 * 🛑 §15.2 requires "a key-export/escrow path", and the reason it is a command
 * rather than a paragraph telling operators to copy three environment variables
 * is that the paragraph is what people skip. `docup:backup` deliberately does
 * NOT put these keys in the archive — an archive that contains both the
 * ciphertext and the key that opens it is a single artefact whose theft loses
 * everything — so the keys have to leave by a separate, deliberate door. This
 * is that door.
 *
 * 🛑 **Nothing is printed to the terminal by default.** Without `--out` the
 * command reports only fingerprints and tells the operator what to do; key
 * material is written to a file, created with mode 0600, and only when a path
 * is asked for. Terminals scroll back, get screenshotted, and end up in
 * recordings of incident calls; a secret printed once is a secret in three
 * places by the end of the day.
 *
 * The fingerprints are the SAME key check values `docup:backup` records in its
 * manifest ({@see KeyFingerprint}), so an operator can hold an escrow envelope
 * beside an archive and know, before a restore, that the two belong together.
 */
final class KeysExportCommand extends Command
{
    protected $signature = 'docup:keys:export
        {--out= : Write the key material to this file, created with mode 0600}
        {--force : Overwrite an existing file at --out}
        {--json : Machine-readable output}';

    protected $description = 'Export the operator-held keys for escrow (SPEC 15.2)';

    /** The escrow file's format, so a reader in five years knows what it is. */
    private const string FORMAT = 'docup.keys/1';

    /** Export the operator-held keys for escrow (§15.2). */
    public function handle(): int
    {
        $fingerprints = KeyFingerprint::current();
        $out = $this->option('out');
        $written = null;

        if (is_string($out) && $out !== '') {
            // §8.22.4: recorded before the file exists, so an escrow copy of
            // every key never goes unrecorded.
            OperatorAudit::record('installation.keys.exported', 'operator_keys');

            $failure = $this->write($out, $fingerprints);

            if ($failure !== null) {
                $this->error($failure);

                return self::FAILURE;
            }

            $written = $out;
        }

        if ($this->option('json') === true) {
            $this->line((string) json_encode([
                'format' => self::FORMAT,
                'fingerprints' => $fingerprints,
                'written_to' => $written,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }

        $this->newLine();
        $this->line('  <options=bold>Operator-held keys</>');
        $this->newLine();

        foreach (BackupItem::ofKind(BackupKind::OperatorHeld) as $item) {
            $variable = $item->variable();

            if ($variable === null) {
                continue;
            }

            $fingerprint = $fingerprints[$variable] ?? null;

            $this->line('  <options=bold>'.$variable.'</>  '.($fingerprint ?? '<fg=yellow>not configured</>'));
            $this->line('    '.$item->reason());
        }

        $this->newLine();

        if ($written === null) {
            $this->line('  Nothing was written. These are fingerprints, not keys: they identify a key');
            $this->line('  without revealing it, and they match the ones in a backup manifest.');
            $this->newLine();
            $this->line('  To escrow the keys themselves: docup:keys:export --out=/path/to/keys.env');
            $this->line('  Then move that file OFF this host — a password manager, a sealed envelope,');
            $this->line('  a KMS — and delete it here. 🛑 Never store it with a backup archive: the');
            $this->line('  archive holds the ciphertext, and the two together are the whole secret.');
            $this->newLine();

            return self::SUCCESS;
        }

        $this->line('  <fg=green>Written to '.$written.'</> mode 0600.');
        $this->newLine();
        $this->line('  🛑 This file now opens every provider secret, certificate key and ACME');
        $this->line('  account key in the installation. Move it off this host and delete it here.');
        $this->newLine();

        return self::SUCCESS;
    }

    /**
     * Write the escrow file, or say why not.
     *
     * 🛑 Created at mode 0600, not chmodded afterwards: between an open() at
     * the default umask and a later chmod, any local account can open the
     * file and keep a descriptor that the chmod does not revoke. PrivateFile
     * creates it exclusively under a 0077 umask, so it is private from the
     * moment it exists and a link planted at the path is refused, not
     * followed. With --force the new file is renamed over the old one, so an
     * old file's readers never see the new keys (§15.2).
     *
     * @param  array<string, string|null>  $fingerprints
     * @return string|null the reason it was not written
     */
    private function write(string $path, array $fingerprints): ?string
    {
        $replace = $this->option('force') === true;

        if (! $replace && (file_exists($path) || is_link($path))) {
            return $path.' exists. Refusing to overwrite an escrow file; pass --force if you mean to.';
        }

        $contents = '# '.self::FORMAT.' — DocUp operator-held keys (SPEC 15.2)'.PHP_EOL
            .'# Exported '.gmdate('c').'. These keys are NOT in any backup archive, by design.'.PHP_EOL
            .'# Losing them is unrecoverable; see docs/operator/docs/keys.md.'.PHP_EOL;

        foreach (BackupItem::ofKind(BackupKind::OperatorHeld) as $item) {
            $variable = $item->variable();

            if ($variable === null) {
                continue;
            }

            $fingerprint = $fingerprints[$variable] ?? null;

            $contents .= PHP_EOL
                .'# '.$item->describes().PHP_EOL
                .'# fingerprint: '.($fingerprint ?? 'not configured').PHP_EOL
                .$variable.'='.$this->value($item).PHP_EOL;
        }

        try {
            PrivateFile::write($path, $contents, $replace);
        } catch (\RuntimeException $refused) {
            return $refused->getMessage();
        }

        return null;
    }

    /** The configured value of one operator-held key. */
    private function value(BackupItem $item): string
    {
        $configured = match ($item) {
            BackupItem::AppKey => config('app.key'),
            BackupItem::PreviousKeys => config('app.previous_keys', []),
            BackupItem::AuditKey => config('docup.audit.key'),
            default => null,
        };

        if (is_array($configured)) {
            return implode(',', array_map(
                static fn (mixed $key): string => is_scalar($key) ? (string) $key : '',
                $configured,
            ));
        }

        return is_scalar($configured) ? (string) $configured : '';
    }
}
