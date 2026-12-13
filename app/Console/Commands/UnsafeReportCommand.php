<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Unsafe\UnsafeMode;
use App\Unsafe\UnsafeModes;
use Illuminate\Console\Command;

/**
 * `docup:unsafe:report` — §20.4's registry, and the thing that audits a flip.
 *
 * 🛑 §8.22.11 requires each escape hatch to declare five things. Four of them
 * are static text an operator can read in the documentation; the fifth, the
 * audit event, needs something to run. This command is that something: it
 * prints the registry and calls {@see UnsafeModes::announce()}, which records
 * an event for any mode whose state differs from the last state the audit log
 * holds. The scheduler runs it hourly, and an operator runs it at a deploy to
 * see the posture they just shipped.
 *
 * It is NOT a gate. A set flag is a decision the operator has already made and
 * `doctor` is where the pass/fail lives, so this exits 0 with hatches open.
 * The one exception is an unreadable value — `DOCUP_ALLOW_RAW_HTML_BRANDING=no`
 * is read as CLOSED, and `=maybe` is read as closed too, which is safe and is
 * also not what the operator asked for. That is a misconfiguration rather than
 * a posture, so it fails.
 *
 * Read-mostly: it reports, and the only write is the audit event §20.4 demands.
 * It carries `--json` per §8.19.7 either way.
 */
final class UnsafeReportCommand extends Command
{
    protected $signature = 'docup:unsafe:report
        {--json : Machine-readable output}';

    protected $description = 'Report the SPEC 20.4 unsafe-modes registry and audit any change of posture';

    /** Report the §20.4 unsafe-modes registry and audit any change of posture. */
    public function handle(UnsafeModes $modes): int
    {
        $rows = $modes->rows();
        $unreadable = $modes->unreadable();
        $recorded = $modes->announce();

        if ($this->option('json') === true) {
            $this->line((string) json_encode([
                'modes' => $rows,
                'open' => array_map(
                    static fn (UnsafeMode $mode): string => $mode->variable(),
                    $modes->enabled(),
                ),
                'unreadable' => array_map(
                    static fn (UnsafeMode $mode): string => $mode->variable(),
                    $unreadable,
                ),
                'audited' => $recorded,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

            return $unreadable === [] ? self::SUCCESS : self::FAILURE;
        }

        $this->newLine();
        $this->line('  <options=bold>Unsafe modes (§20.4)</>');
        $this->newLine();

        $table = [];

        foreach ($rows as $row) {
            $state = $row['state'] === 'open'
                ? '<fg=yellow>open</>'
                : '<fg=green>closed</>';

            if (! $row['readable']) {
                $state = '<fg=red>unreadable</>';
            }

            $table[] = [
                $row['variable'],
                $state,
                implode('; ', $row['disables']),
                $row['last_recorded'] ?? '—',
            ];
        }

        $this->table(['Flag', 'State', 'Disables / degrades', 'Last audited'], $table);

        foreach ($modes->enabled() as $mode) {
            $this->newLine();
            $this->line('  <fg=yellow>banner</>  '.$mode->banner());
        }

        foreach ($recorded as $event) {
            $this->newLine();
            $this->line('  <fg=cyan>audited</> '.$event['event'].' ('.$event['variable'].')');
        }

        if ($unreadable !== []) {
            $this->newLine();

            foreach ($unreadable as $mode) {
                $this->line(
                    '  <fg=red>error</>  '.$mode->variable().' is set to a value that is neither a yes '
                    .'nor a no, so it was read as CLOSED. Set it to true or unset it.'
                );
            }

            $this->newLine();

            return self::FAILURE;
        }

        $this->newLine();
        $this->line('  '.count($modes->enabled()).' of '.count($rows).' open. A closed mode that has never '
            .'been open carries no audit event, by design.');
        $this->newLine();

        return self::SUCCESS;
    }
}
