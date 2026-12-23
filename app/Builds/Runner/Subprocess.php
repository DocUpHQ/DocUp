<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Builds\Runner;

/**
 * Run one command to its end, without letting it decide when that is.
 *
 * 🛑 Both of its pipes are read as they fill. Reading standard output to its end
 * and standard error afterwards works until a command writes more to standard
 * error than a pipe holds: it then waits for a reader, the reader waits for
 * standard output to close, and neither moves again. The runner takes one job at
 * a time, so that stopped every build on the installation (RM-457).
 *
 * So does a command that never ends, which is why there is always a deadline.
 *
 * An argv, never a shell string, for {@see Docker}'s reason.
 */
final readonly class Subprocess
{
    /** How much standard error is kept. The rest is read and dropped. */
    private const int KEPT_ERROR_BYTES = 65_536;

    /**
     * @param  int  $status  the exit status, or -1 when it was stopped or never started
     * @param  string  $output  standard output; empty when it went to a sink
     * @param  string  $error  the first 64 KiB of standard error
     * @param  'timeout'|'too_large'|'sink_full'|null  $stopped  why it was killed, if it was
     */
    private function __construct(
        public int $status,
        public string $output,
        public string $error,
        public ?string $stopped,
    ) {}

    /**
     * @param  list<string>  $argv
     * @param  float  $seconds  how long it may take
     * @param  resource|null  $sink  where standard output goes; null keeps it in memory
     * @param  int|null  $maxBytes  the most standard output it may write
     */
    public static function run(array $argv, float $seconds, mixed $sink = null, ?int $maxBytes = null): self
    {
        $process = proc_open($argv, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

        if (! is_resource($process)) {
            return new self(-1, '', '', null);
        }

        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $deadline = microtime(true) + $seconds;
        $kept = ['', ''];
        $written = 0;
        $stopped = null;
        $open = [1 => $pipes[1], 2 => $pipes[2]];

        while ($open !== [] && $stopped === null) {
            $read = array_values($open);
            $write = $except = [];

            if (stream_select($read, $write, $except, 0, 200_000) === false) {
                break;
            }

            foreach ($open as $descriptor => $pipe) {
                $chunk = (string) fread($pipe, 65_536);

                if ($chunk === '') {
                    if (feof($pipe)) {
                        unset($open[$descriptor]);
                    }

                    continue;
                }

                if ($descriptor === 2) {
                    $kept[1] = substr($kept[1].$chunk, 0, self::KEPT_ERROR_BYTES);

                    continue;
                }

                $written += strlen($chunk);

                if ($maxBytes !== null && $written > $maxBytes) {
                    $stopped = 'too_large';
                } elseif (! is_resource($sink)) {
                    $kept[0] .= $chunk;
                } elseif (@fwrite($sink, $chunk) !== strlen($chunk)) {
                    $stopped = 'sink_full';
                }
            }

            if ($stopped === null && microtime(true) > $deadline) {
                $stopped = 'timeout';
            }
        }

        if ($stopped !== null) {
            proc_terminate($process, 9);
        }

        foreach ([$pipes[1], $pipes[2]] as $pipe) {
            fclose($pipe);
        }

        $status = proc_close($process);

        return new self($stopped === null ? $status : -1, $kept[0], $kept[1], $stopped);
    }
}
