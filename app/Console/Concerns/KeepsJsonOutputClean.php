<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Console\Concerns;

use Illuminate\Console\Command;
use Symfony\Component\Console\Output\ConsoleOutputInterface;

/**
 * 🛑 A warning never shares standard output with `--json` (§8.19.7).
 *
 * A command run with `--json` is read by a script, which decodes the whole
 * of standard output. A warning printed there first broke the parse: a
 * deployment that switched maintenance mode on while the database was down
 * stopped, although the switch worked and the command exited 0 (RM-801,
 * B25-14). Under `--json` a warning goes to standard error, where a person
 * still sees it and a parser does not; without it, it is printed as before.
 *
 * @mixin Command
 */
trait KeepsJsonOutputClean
{
    /** A warning, in the components style, kept off standard output under `--json`. */
    protected function warnAside(string $message): void
    {
        if (! $this->writesToErrorUnderJson($message)) {
            $this->components->warn($message);
        }
    }

    /** A plain warning line, kept off standard output under `--json`. */
    protected function warnAsidePlain(string $message): void
    {
        if (! $this->writesToErrorUnderJson($message)) {
            $this->warn($message);
        }
    }

    /** Write the warning to standard error when `--json` is on, and say whether it did. */
    private function writesToErrorUnderJson(string $message): bool
    {
        if (! $this->input->hasOption('json') || $this->option('json') !== true) {
            return false;
        }

        $output = $this->output->getOutput();

        // Under Artisan::call() there is no error stream to write to, and the
        // JSON is still kept clean: the warning is not on standard output.
        if ($output instanceof ConsoleOutputInterface) {
            $output->getErrorOutput()->writeln('warning: '.$message);
        }

        return true;
    }
}
