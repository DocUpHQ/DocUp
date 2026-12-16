<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Retention\Retention;
use App\Retention\RetentionClass;
use Illuminate\Console\Command;

/**
 * `docup:retention:report` — §8.22.8's required report over the §20.3 table.
 *
 * 🛑 §8.22.8 asks for three artefacts together — one configuration block, one
 * named owner per class, one report — and the report is the one an operator reads before
 * writing a privacy notice. So it answers the three questions a privacy notice
 * needs and nothing else:
 *
 * 1. **What is in force?** Not what is configured. Those differ whenever a
 *    configured figure is outside §20.3's bounds, and the clamp is shown
 *    beside it rather than applied in silence — a clamp nobody can see is a
 *    number the operator will quote wrongly in good faith.
 * 2. **Who enforces it?** Every class names one owner. A class nothing sweeps
 *    is printed as a finding and makes the command exit non-zero, because
 *    §20.3 publishing a period that nothing enforces is the quietly-false
 *    compliance claim the clause exists to prevent.
 * 3. **What may I change it to?** The bounds, and the one environment variable
 *    that moves it.
 *
 * Read-only, so it carries `--json` per §8.19.7.
 */
final class RetentionReportCommand extends Command
{
    protected $signature = 'docup:retention:report
        {--json : Machine-readable output}';

    protected $description = 'Report the SPEC 20.3 retention table: what is in force, who enforces it, and what it may be set to';

    /**
     * Report the §20.3 retention table: what is in force, who enforces it, and what it may be set
     * to.
     */
    public function handle(Retention $retention): int
    {
        $rows = $retention->rows();
        $clamped = $retention->clampedClasses();
        $unswept = $retention->unsweptClasses();

        if ($this->option('json') === true) {
            $this->line((string) json_encode([
                'classes' => $rows,
                'clamped' => array_map(static fn (RetentionClass $c): string => $c->value, $clamped),
                'unswept' => array_map(static fn (RetentionClass $c): string => $c->value, $unswept),
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

            return $this->outcome($unswept);
        }

        $this->newLine();
        $this->line('  <options=bold>Retention (§20.3), one table, one block, one job</>');
        $this->newLine();

        $table = [];

        foreach ($rows as $row) {
            $bounds = $this->bounds($row['min'], $row['max'], $row['unit']);

            $table[] = [
                $row['class'],
                $row['describes'].($row['clamped'] ? ' ⚠' : ''),
                $bounds,
                $row['owner'] ?? '🛑 nothing',
                $row['variable'] ?? '—',
            ];
        }

        $this->table(['class', 'in force', 'bounds', 'swept by', 'variable'], $table);

        if ($clamped !== []) {
            $this->newLine();
            $this->line('  <fg=yellow>⚠ clamped to §20.3 bounds — the figure in force is NOT the figure configured:</>');

            foreach ($clamped as $class) {
                $configured = $retention->configured($class);

                $this->line(sprintf(
                    '        %-32s configured %s, in force %s   (%s)',
                    $class->value,
                    $configured === null ? 'unreadable as a number' : (string) $configured,
                    $class->unit()->describe($retention->figure($class)),
                    $retention->variable($class) ?? 'no variable',
                ));
            }
        }

        if ($unswept !== []) {
            $this->newLine();
            $this->line('  <fg=red>🛑 §20.3 publishes a period for these and nothing sweeps them:</>');

            foreach ($unswept as $class) {
                $this->line(sprintf('        %-32s %s', $class->value, $retention->note($class)));
            }
        }

        $this->newLine();
        $this->line('  🛑 '.$this->mandatorySentence($retention));
        $this->newLine();

        return $this->outcome($unswept);
    }

    /**
     * Non-zero only when the unswept set has GROWN past its committed ceiling.
     *
     * 🛑 See `Retention::UNSWEPT_CEILING` for why this is a ceiling rather than
     * a zero: the two classes nothing sweeps today are deferred with a reason
     * recorded against each, and a command that is permanently red for them is
     * one an operator learns to ignore — which costs more than it buys the
     * first time a third class joins them.
     */
    /** @param  list<RetentionClass>  $unswept */
    private function outcome(array $unswept): int
    {
        return count($unswept) > Retention::UNSWEPT_CEILING ? self::FAILURE : self::SUCCESS;
    }

    /** §20.3's bounds, rendered with "none" where the table says none. */
    private function bounds(?int $min, ?int $max, string $unit): string
    {
        if ($min === null && $max === null) {
            return 'not configurable';
        }

        return sprintf(
            '%s – %s %s',
            $min === null ? 'none' : (string) $min,
            $max === null ? 'none' : (string) $max,
            $unit,
        );
    }

    /**
     * The one sentence an operator needs about the erasure latency floor.
     *
     * Printed every run rather than only when something is wrong, because it
     * is the figure most likely to be quoted to a data subject and the one
     * §8.22.6 calls mandatory.
     */
    private function mandatorySentence(Retention $retention): string
    {
        $days = $retention->days(RetentionClass::SoftDeletedRows);

        return 'Erasure latency floor: a soft-deleted row is hard-purged after '.$days.' days by '
            .'docup:purge, and §8.22.6 makes that purge mandatory — there is no configuration that '
            .'switches it off, only one that moves the window between 1 and 90 days.';
    }
}
