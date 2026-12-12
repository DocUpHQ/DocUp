<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Operations\KeyRotation;
use App\Operations\OperatorAudit;
use Illuminate\Console\Command;

/**
 * `docup:keys:rotate` — re-wrap every sealed data key under a new `APP_KEY`.
 *
 * §15.2 asks for this command AND for a documented answer to whether it
 * re-wraps data keys online. It does: the installation keeps serving, because
 * {@see KeyRotation} rewrites 60 bytes per record and never the payload.
 *
 * 🛑 Dry run by default, like `docup:restore` and `docup:import:rtd`. The
 * reason is specific to this command: the operator runs it immediately after
 * editing `APP_KEY` and `APP_PREVIOUS_KEYS`, which is exactly when a typo in
 * either is most likely. A dry run reports every record as stranded in that
 * case, costs nothing, and is read as "stop, check the keys" — whereas a
 * command that wrote first would have moved nothing and told them so only
 * after the fact.
 *
 * 🛑 Exits non-zero while anything is stranded, even when every other record
 * rotated. A rotation that reports success with stranded records is how an
 * operator comes to retire the one key that could still open them.
 */
final class KeysRotateCommand extends Command
{
    protected $signature = 'docup:keys:rotate
        {--confirm : Actually re-wrap; without this the command reports what would change}
        {--json : Machine-readable output}';

    protected $description = 'Re-wrap every sealed data key under the current APP_KEY (SPEC 15.2)';

    /** Re-wrap every sealed data key under the current APP_KEY (§15.2). */
    public function handle(): int
    {
        $commit = $this->option('confirm') === true;

        try {
            $rotation = KeyRotation::fromConfig();
        } catch (\RuntimeException $failure) {
            $this->error($failure->getMessage());

            return self::FAILURE;
        }

        $report = $rotation->run($commit);

        // §8.22.4: once the rows are re-wrapped. A dry run changes nothing.
        if ($commit && $report['rewrapped'] > 0) {
            OperatorAudit::record('installation.keys.rewrapped', 'installation', [
                'rewrapped' => $report['rewrapped'],
                'stranded' => $report['stranded'],
                'kek' => $report['fingerprint'],
            ]);
        }

        if ($this->option('json') === true) {
            $this->line((string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

            return $report['stranded'] === 0 ? self::SUCCESS : self::FAILURE;
        }

        $this->newLine();
        $this->line('  <options=bold>Key rotation</> '.($commit ? 're-wrapping' : 'dry run'));
        $this->line('  current KEK '.$report['fingerprint']);
        $this->newLine();

        $rows = [];

        foreach ($report['families'] as $family) {
            $rows[] = [
                $family['table'],
                $family['holds'],
                (string) $family['rows'],
                (string) $family['current'],
                (string) $family['rewrapped'],
                $family['stranded'] === 0 ? '-' : '<fg=red>'.$family['stranded'].'</>',
            ];
        }

        $this->table(['table', 'holds', 'envelopes', 'already current', $commit ? 're-wrapped' : 'would re-wrap', 'stranded'], $rows);

        if ($report['contended'] > 0) {
            $this->newLine();
            $this->line('  '.$report['contended'].' record(s) were re-sealed by the application while this ran');
            $this->line('  and were left alone. Run this again; they are current by now.');
        }

        if ($report['stranded'] === 0) {
            $this->newLine();
            $this->line($commit
                ? '  <fg=green>Every sealed record is now wrapped under the current KEK.</>'
                : '  Nothing is stranded. Re-run with --confirm to re-wrap.');
            $this->newLine();

            return self::SUCCESS;
        }

        $this->newLine();
        $this->line('  <fg=red>'.$report['stranded'].' envelope(s) are opened by no configured key.</>');
        $this->newLine();
        $this->line('  🛑 Do NOT discard any copy of any old APP_KEY. Put the previous key at the');
        $this->line('  front of APP_PREVIOUS_KEYS and run this again. Only if the key is genuinely');
        $this->line('  gone is the following the way back, and each line REPLACES a secret rather');
        $this->line('  than recovering it (§15.2, §9.1.7):');
        $this->newLine();

        foreach ($report['families'] as $family) {
            if ($family['stranded'] === 0) {
                continue;
            }

            $this->line('  <options=bold>'.$family['holds'].'</> ('.$family['stranded'].', §'.$family['section'].')');
            $this->line('      '.$family['reentry']);
        }

        $this->newLine();

        return self::FAILURE;
    }
}
