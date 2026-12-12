<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Operations\OperatorAudit;
use App\Operations\Restore;
use Illuminate\Console\Command;

/**
 * `docup:restore` — the other half, and the half nobody rehearses.
 *
 * 🛑 §15.2: "A backup nobody has restored is not a backup." The CI restore
 * drill is what makes that sentence true for this project, and it runs this
 * command rather than a test double, so the thing proven on every release is
 * the thing an operator runs.
 *
 * Default behaviour is pre-flight only: `--check` is implied by the absence of
 * `--confirm`. A restore drops and replaces tables, so it is in the same class
 * of irreversibility as `docup:erase` and takes the same shape — print what
 * will happen, then require the operator to say so.
 */
final class RestoreCommand extends Command
{
    protected $signature = 'docup:restore
        {--source= : The backup directory to restore from}
        {--confirm : Actually restore; without this the command only runs the pre-flight checks}
        {--force : Restore even when a pre-flight check fails}
        {--json : Machine-readable output}';

    protected $description = 'Restore a SPEC 15.2 backup, pre-flight checks first';

    /** Restore a §15.2 backup, pre-flight checks first. */
    public function handle(Restore $restore): int
    {
        $source = $this->option('source');

        if (! is_string($source) || $source === '') {
            $this->error('--source is required: the backup directory to restore from');

            return self::FAILURE;
        }

        $source = rtrim($source, '/');
        $findings = $restore->preflight($source);
        $blocked = Restore::blocked($findings);
        $confirmed = $this->option('confirm') === true;
        $forced = $this->option('force') === true;
        $willRestore = $confirmed && (! $blocked || $forced);

        $summary = null;

        if ($willRestore) {
            $summary = $restore->run($source);

            // §8.22.4: recorded on the restored chain, so the history carries
            // the restore that replaced the history before it.
            OperatorAudit::record('installation.restored', 'installation', ['forced' => $blocked]);
        }

        if ($this->option('json') === true) {
            $this->line((string) json_encode([
                'source' => $source,
                'findings' => $findings,
                'restored' => $summary,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

            return $this->outcome($blocked, $confirmed, $willRestore, $summary);
        }

        $this->newLine();
        $this->line('  <options=bold>Restore pre-flight</> '.$source);
        $this->newLine();

        foreach ($findings as $finding) {
            $this->line('  '.$this->badge($finding['status']).'  <options=bold>'.$finding['check'].'</>');
            $this->line('      '.$finding['detail']);
        }

        $this->newLine();

        if (! $confirmed) {
            $this->line($blocked
                ? '  <fg=red>This backup would not restore cleanly.</> Fix the failures above, or pass --force with --confirm.'
                : '  Pre-flight passed. Re-run with <options=bold>--confirm</> to restore.');
            $this->newLine();

            return $blocked ? self::FAILURE : self::SUCCESS;
        }

        if (! $willRestore) {
            $this->line('  <fg=red>Nothing was restored.</> A pre-flight check failed; --force proceeds anyway.');
            $this->newLine();

            return self::FAILURE;
        }

        $this->line('  restored '.(string) $summary['artifacts'].' artifact files, '
            .(string) $summary['theme_assets'].' theme assets, '
            .(string) $summary['statements'].' statements, '
            .(string) $summary['triggers'].' triggers');

        foreach ($summary['trigger_failures'] as $failure) {
            $this->newLine();
            $this->line('  <fg=red>the append-only control was NOT restored</>');
            $this->line('      '.$failure);
            $this->line('      Apply deploy/mysql/init/10-audit-append-only.sql as a database');
            $this->line('      administrator - it is idempotent, it is the same file the installation');
            $this->line('      used, and it also recreates the docup_maintenance principal, which no');
            $this->line('      dump carries. Until then audit_events is mutable; doctor reports it.');
        }

        $this->newLine();

        return $this->outcome($blocked, $confirmed, $willRestore, $summary);
    }

    /** @param  array{trigger_failures: list<string>}|null  $summary */
    private function outcome(bool $blocked, bool $confirmed, bool $willRestore, ?array $summary): int
    {
        if (! $confirmed) {
            return $blocked ? self::FAILURE : self::SUCCESS;
        }

        if (! $willRestore) {
            return self::FAILURE;
        }

        return ($summary['trigger_failures'] ?? []) === [] ? self::SUCCESS : self::FAILURE;
    }

    private function badge(string $status): string
    {
        return match ($status) {
            'ok' => '<fg=green>ok  </>',
            'warn' => '<fg=yellow>warn</>',
            default => '<fg=red>FAIL</>',
        };
    }
}
