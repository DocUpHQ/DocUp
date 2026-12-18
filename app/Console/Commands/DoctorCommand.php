<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Doctor\Doctor;
use App\Console\Doctor\DoctorCheck;
use Illuminate\Console\Command;

/**
 * `docup:doctor` - the pre-flight and misconfiguration check (SPEC 8.1.9).
 *
 * The specification's reasoning is that an enterprise self-host product is
 * judged in its first ten minutes, and that the failures which lose an
 * evaluator are configuration failures the application could have detected and
 * explained. So every check here reports what is wrong, why it matters, and the
 * section that says so - never just a red cross.
 *
 * SPEC 8.1.9 lists the full set of checks. One listed there and not yet
 * implemented is reported as PENDING rather than silently absent, so the gap
 * is visible instead of assumed covered.
 *
 * Each check is its own class in App\Console\Doctor\Checks, behind
 * {@see DoctorCheck}, and this command runs them in {@see Doctor::CHECKS}'s
 * order and prints what they found. A class per check (Q-08), so that no check
 * has to be read or tested together with the other thirty-four.
 */
final class DoctorCommand extends Command
{
    protected $signature = 'docup:doctor {--json : Machine-readable output}';

    protected $description = 'Check this installation for misconfiguration (SPEC 8.1.9)';

    /**
     * Runs every check, then prints the findings as a table or as JSON.
     *
     * @return int `self::FAILURE` when any check failed, `self::SUCCESS` otherwise
     */
    public function handle(): int
    {
        /*
         * A report per run, not a property. Artisan constructs a command once
         * per process and reuses the object, so findings kept on it would carry
         * the first run's failures into the second, which a test that runs doctor
         * before and after hardening the database account catches.
         */
        $report = $this->laravel->make(Doctor::class)->run();

        $this->notePending();

        if ($this->option('json')) {
            $this->line((string) json_encode($report->results(), JSON_PRETTY_PRINT));
        } else {
            $this->render($report->results());
        }

        return $report->hasFailures() ? self::FAILURE : self::SUCCESS;
    }

    private function notePending(): void
    {
        /*
         * 🛑 §8.1.9's DNS wildcard is not pending: `DnsWildcardCheck` above
         * resolves a random label under each
         * wildcard zone — a name only a wildcard record can answer for.
         * Kept off this list rather than left beside the real check, for
         * the reason the two notes below give: a "pending" line next to a
         * working check is how an operator concludes the working one is about
         * something else.
         *
         * §8.1.9's list is now complete. This method is kept because the next
         * phase to defer a check needs somewhere honest to say so, and
         * deleting it would make the next deferral invisible.
         */
        /*
         * 🛑 The §8.12.22 containment probe is not pending: it is
         * `deploy/containment-self-test.sh`, and `ContainmentCheck` above reports its
         * verdict. Kept off this list rather than left
         * beside the real check, because an entry that says "arrives with the
         * authorisation kernel" next to a check from the authorisation kernel is
         * how an operator concludes the real one is something else.
         */
        /*
         * 🛑 §8.16.1's threshold is not pending: `SearchCheck` above reports the
         * measured section count against it. Kept off this list rather than left
         * beside the real
         * check, for the reason the §8.12.22 note gives one entry up — a
         * "pending" line next to a working check is how an operator concludes
         * the working one is about something else.
         */
    }

    /**
     * The findings as the operator reads them: one row per check, and the
     * detail beneath every row that did not pass.
     *
     * @param  list<array{status: string, check: string, detail: string, ref: string}>  $results
     */
    private function render(array $results): void
    {
        $icons = ['pass' => '<fg=green>  ok  </>', 'warn' => '<fg=yellow> warn </>', 'fail' => '<fg=red> FAIL </>', 'pending' => '<fg=gray>  --  </>'];

        $this->newLine();
        $this->line('  <options=bold>DocUp doctor</>');
        $this->newLine();

        foreach ($results as $result) {
            $this->line(sprintf(
                '  %s  %-34s %s',
                $icons[$result['status']],
                $result['check'],
                "<fg=gray>{$result['ref']}</>",
            ));

            if ($result['status'] !== 'pass') {
                $this->line('          <fg=gray>'.wordwrap($result['detail'], 96, "\n          ").'</>');
            }
        }

        $this->newLine();

        $counts = array_count_values(array_column($results, 'status'));

        $this->line(sprintf(
            '  %d ok, %d warnings, %d failures, %d pending',
            $counts['pass'] ?? 0,
            $counts['warn'] ?? 0,
            $counts['fail'] ?? 0,
            $counts['pending'] ?? 0,
        ));
        $this->newLine();
    }
}
