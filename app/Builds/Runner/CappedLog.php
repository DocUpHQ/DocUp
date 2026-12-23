<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Builds\Runner;

use App\Builds\Log\BuildLog;

/**
 * One stage's output as the runner keeps it: §8.5.21's head 2 MiB and tail
 * 8 MiB, with the live file streamed as far as the cap.
 *
 * 🛑 The tail is the half that matters (RM-575). The runner kept the first
 * 10 MiB and dropped the rest, so a noisy build that then failed reached the
 * worker without its error, and the worker's own head-and-tail had no tail to
 * keep. Now the live file is written as the build prints until 10 MiB, and the
 * last 8 MiB follow it, after a marker, when the stage ends; the result's log
 * is the head and the tail.
 *
 * The tail is held as strings, each prefixed with its stream, and a line counts
 * at least MIN_LINE_CHARGE, so a build printing millions of short lines cannot
 * make it hold millions of them (RM-574).
 */
final class CappedLog
{
    /** §8.5.21: "cap the log at 10 MiB", for what is streamed while the build runs. */
    private const LIVE_BYTES = 10 * 1024 * 1024;

    /** The least a line counts against a cap, however short. */
    private const MIN_LINE_CHARGE = 64;

    private int $seen = 0;

    private int $liveBytes = 0;

    private bool $liveCapped = false;

    /** How many lines had been written live when the live cap was reached. */
    private int $liveSeen = 0;

    /** @var list<string> */
    private array $head = [];

    private int $headBytes = 0;

    /** @var \SplQueue<string> stream initial (`o` or `e`) then the line */
    private \SplQueue $tail;

    private int $tailBytes = 0;

    private int $omitted = 0;

    /** @param  LiveLogWriter  $live  the file the worker tails */
    public function __construct(private readonly LiveLogWriter $live)
    {
        $this->tail = new \SplQueue;
    }

    /**
     * Take one line the build printed.
     *
     * @param  string  $line  already sanitised: no NUL, at most the runner's line limit
     * @param  'out'|'err'  $stream
     */
    public function add(string $line, string $stream): void
    {
        $this->seen++;
        $charge = self::charge($line);

        if (! $this->liveCapped) {
            $this->live->write($line, $stream);
            $this->liveSeen = $this->seen;
            $this->liveBytes += $charge;
            $this->liveCapped = $this->liveBytes > self::LIVE_BYTES;
        }

        if ($this->tail->isEmpty() && $this->headBytes + $charge <= BuildLog::HEAD_BYTES) {
            $this->head[] = $line;
            $this->headBytes += $charge;

            return;
        }

        $this->tail->enqueue(($stream === 'err' ? 'e' : 'o').$line);
        $this->tailBytes += $charge;

        while ($this->tailBytes > BuildLog::TAIL_BYTES && ! $this->tail->isEmpty()) {
            $this->tailBytes -= self::charge(substr($this->tail->dequeue(), 1));
            $this->omitted++;
        }
    }

    /**
     * Finish the live file and return the stage's log: head, marker, tail.
     *
     * @return list<string>
     */
    public function finish(): array
    {
        if ($this->liveCapped) {
            $first = $this->seen - $this->tail->count() + 1;
            $unwritten = [];

            foreach ($this->tail as $offset => $entry) {
                if ($first + $offset > $this->liveSeen) {
                    $unwritten[] = $entry;
                }
            }

            $this->live->write(self::marker($this->seen - $this->liveSeen - count($unwritten)), 'out');

            foreach ($unwritten as $entry) {
                $this->live->write(substr($entry, 1), $entry[0] === 'e' ? 'err' : 'out');
            }
        }

        $log = $this->head;

        if ($this->omitted > 0) {
            $log[] = self::marker($this->omitted);
        }

        foreach ($this->tail as $entry) {
            $log[] = substr($entry, 1);
        }

        return $log;
    }

    private static function marker(int $omitted): string
    {
        return sprintf('[log capped at 10 MiB (§8.5.21): %d lines omitted; the first 2 MiB and the last 8 MiB are kept]', $omitted);
    }

    private static function charge(string $line): int
    {
        return max(strlen($line) + 1, self::MIN_LINE_CHARGE);
    }
}
