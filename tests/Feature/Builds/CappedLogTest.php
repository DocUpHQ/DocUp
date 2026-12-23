<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Builds;

use App\Builds\Log\BuildLog;
use App\Builds\Log\LogLine;
use App\Builds\Runner\CappedLog;
use App\Builds\Runner\LiveLogWriter;
use Tests\TestCase;

/**
 * 🛑 RM-575 (§8.5.21): the runner keeps the head and the tail of a stage's
 * output, not the first 10 MiB.
 *
 * Cut at 10 MiB, a noisy build that then failed reached the worker without
 * its error, and the worker's own head-and-tail had no tail to keep.
 */
final class CappedLogTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        parent::setUp();

        $this->path = sys_get_temp_dir().'/docup-capped-'.bin2hex(random_bytes(6)).'/live.jsonl';
    }

    protected function tearDown(): void
    {
        @unlink($this->path);
        @rmdir(dirname($this->path));

        parent::tearDown();
    }

    public function test_a_noisy_stage_keeps_its_head_and_its_last_line(): void
    {
        $live = new LiveLogWriter($this->path);
        $capture = new CappedLog($live);
        $line = str_repeat('x', 1023);

        $capture->add('FIRST-LINE', 'out');

        for ($i = 0; $i < 13000; $i++) {
            $capture->add($i.' '.$line, 'out');
        }

        $capture->add('THE-ERROR', 'err');

        $log = $capture->finish();
        $live->close();

        $this->assertSame('FIRST-LINE', $log[0]);
        $this->assertSame('THE-ERROR', $log[count($log) - 1], '🛑 the end of a capped log was lost');
        $this->assertStringContainsString('lines omitted', implode("\n", $log));
        $this->assertLessThan(BuildLog::HEAD_BYTES + BuildLog::TAIL_BYTES + 64 * 1024, strlen(implode("\n", $log)));

        // The live file, which is what the worker stores, ends with the error too.
        $lines = file($this->path, FILE_IGNORE_NEW_LINES) ?: [];
        $last = LogLine::decode((string) end($lines));
        $this->assertInstanceOf(LogLine::class, $last);
        $this->assertSame('THE-ERROR', $last->text);
        $this->assertSame('err', $last->stream);
    }

    public function test_a_quiet_stage_is_kept_whole_and_unmarked(): void
    {
        $live = new LiveLogWriter($this->path);
        $capture = new CappedLog($live);

        foreach (['one', 'two', 'three'] as $text) {
            $capture->add($text, 'out');
        }

        $this->assertSame(['one', 'two', 'three'], $capture->finish());
        $live->close();
        $this->assertCount(3, file($this->path) ?: []);
    }
}
