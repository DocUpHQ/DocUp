<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Builds;

use App\Config\ShellSemantics;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * 🛑 §8.4.10: "Build commands MUST run under `set -euo pipefail`" (Phase 45,
 * RM-115).
 *
 * Until Phase 45 no test mentioned `pipefail`. These tests run the prologue
 * under the interpreter that `ShellSemantics::shell()` names, because a test
 * of the string alone would also pass with a prologue the shell never
 * applied. The case §8.4.10 exists for is a failing command piped into one
 * that succeeds, which `/bin/sh -c` with no flags reports as success.
 */
final class ShellSemanticsTest extends TestCase
{
    public function test_strict_fails_a_script_whose_pipeline_fails_before_its_last_stage(): void
    {
        $outcome = $this->runUnder(ShellSemantics::Strict, "false | cat\necho reached\n");

        $this->assertNotSame(0, $outcome->getExitCode(), '🛑 §8.4.10: a failing pipeline stage passed under strict semantics');
        $this->assertStringNotContainsString('reached', $outcome->getOutput(), 'the script ran on past the failure');
    }

    public function test_strict_fails_a_script_that_reads_an_unset_variable(): void
    {
        $outcome = $this->runUnder(ShellSemantics::Strict, "echo \"\$DOCUP_UNSET_8_4_10\"\necho reached\n");

        $this->assertNotSame(0, $outcome->getExitCode(), '🛑 §8.4.10: -u is missing, so an unset variable read as empty');
        $this->assertStringNotContainsString('reached', $outcome->getOutput());
    }

    /**
     * The documented opt-out behaves as Read the Docs does, and it is the
     * one mode that §20.4's list of weakening settings has to name.
     */
    public function test_legacy_runs_on_past_a_failing_pipeline_and_is_listed_as_weakening(): void
    {
        $outcome = $this->runUnder(ShellSemantics::Legacy, "false | cat\necho reached\n");

        $this->assertSame(0, $outcome->getExitCode());
        $this->assertStringContainsString('reached', $outcome->getOutput());

        $this->assertTrue(ShellSemantics::Legacy->isWeakening());
        $this->assertFalse(ShellSemantics::Strict->isWeakening());
    }

    private function runUnder(ShellSemantics $semantics, string $commands): Process
    {
        $process = new Process([$semantics->shell(), '-c', $semantics->prologue().$commands]);
        $process->run();

        return $process;
    }
}
