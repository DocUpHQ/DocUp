<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Assurance;

use Illuminate\Process\Factory;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * 🛑 The sign-off check prints what a contributor wrote, and only as text
 * (CI-17).
 *
 * The `dco` job reads each commit's subject, author and `Signed-off-by`
 * values, all of them written by whoever opened the pull request, and echoed
 * them. The Actions runner treats an output line that starts with `::`, after
 * leading spaces, as a workflow command, and it ends a line at a bare carriage
 * return as well as at a newline. A trailer value is a line of its own, so a
 * crafted one could emit a forged `::error` annotation or `::stop-commands::`.
 * The job holds no secret and `contents: read`, so the harm was spoofed
 * annotations; the fix is cheap and this keeps it.
 *
 * The step's own script is run, with a stand-in `git` that answers with hostile
 * values, so the test checks what the runner would read rather than what the
 * script looks like.
 */
final class SignOffCheckTest extends TestCase
{
    private const string WORKFLOW = __DIR__.'/../../../.github/workflows/gate.yml';

    private const string STEP = 'Check sign-off on each commit';

    private const string FORGED = 'forged-by-a-contributor';

    private string $bin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->bin = sys_get_temp_dir().'/docup-signoff-'.bin2hex(random_bytes(6));
        mkdir($this->bin);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->bin.'/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->bin);

        parent::tearDown();
    }

    public function test_the_step_takes_the_commit_range_from_the_environment(): void
    {
        // CI-09's rule, applied here too: nothing is expanded into the script.
        $this->assertStringNotContainsString('${{', $this->script());
    }

    public function test_hostile_commit_metadata_cannot_emit_a_workflow_command(): void
    {
        $nl = "\n";
        $cr = "\r";

        $this->stubGit(
            author: "Mallory{$cr}::warning::".self::FORGED.' <m@example.test>',
            subject: "A fix{$cr}::notice::".self::FORGED,
            trailers: 'Somebody Else <s@example.test>'.$nl
                .'::error::'.self::FORGED.$nl
                .'::stop-commands::'.self::FORGED.$nl
                .'  ::add-mask::'.self::FORGED,
        );

        [$exit, $output] = $this->runStep();

        $this->assertSame(1, $exit, 'a commit signed off by someone else passed');

        // Lines as the runner reads them: .NET's ReadLine ends a line at \r,
        // \n or \r\n, and the command parser trims leading spaces first.
        $lines = preg_split('/\r\n|\r|\n/', $output) ?: [];
        $commands = array_values(array_filter(
            array_map('ltrim', $lines),
            static fn (string $line): bool => str_starts_with($line, '::'),
        ));

        $this->assertCount(1, $commands, 'the output holds a workflow command the check did not write: '.self::quoted($output));
        $this->assertMatchesRegularExpression(
            '/^::error::sign-off does not match the author of [0-9a-f]{40} \(/',
            $commands[0],
        );

        // The hostile values are still reported, encoded onto the check's own
        // lines, so a reviewer can see what the commit claimed.
        $this->assertStringContainsString(self::FORGED, $output);
    }

    public function test_a_missing_sign_off_is_reported_without_echoing_raw_metadata(): void
    {
        $this->stubGit(
            author: 'Mallory <m@example.test>',
            subject: "Subject\r::error::".self::FORGED,
            trailers: '',
        );

        [$exit, $output] = $this->runStep();

        $this->assertSame(1, $exit);

        $lines = preg_split('/\r\n|\r|\n/', $output) ?: [];
        $commands = array_values(array_filter(
            array_map('ltrim', $lines),
            static fn (string $line): bool => str_starts_with($line, '::'),
        ));

        $this->assertCount(1, $commands, 'the output holds a workflow command the check did not write: '.self::quoted($output));
        $this->assertStringStartsWith('::error::missing Signed-off-by: ', $commands[0]);
    }

    public function test_a_commit_signed_off_by_its_author_passes(): void
    {
        $this->stubGit(
            author: 'Ada Example <ada@example.test>',
            subject: 'Add an ordinary commit',
            trailers: 'Ada Example <ada@example.test>',
        );

        [$exit, $output] = $this->runStep();

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('all commits signed off', $output);
    }

    /**
     * 🛑 A git that cannot list the range fails the check, and so does a range
     * with nothing in it: both used to print "all commits signed off" having
     * read nothing (RM-776, B45-5).
     */
    public function test_a_range_git_cannot_list_or_that_holds_nothing_fails(): void
    {
        foreach (['fails' => 'exit 128', 'is empty' => 'true'] as $case => $revList) {
            $this->stubGit(author: 'Ada Example <ada@example.test>', subject: 'x', trailers: 'Ada Example <ada@example.test>', revList: $revList);

            [$exit, $output] = $this->runStep();

            $this->assertNotSame(0, $exit, "rev-list {$case}: ".self::quoted($output));
            $this->assertStringNotContainsString('all commits signed off', $output, "rev-list {$case}");
        }
    }

    /**
     * 🛑 A hand-started run has no pull request, so it checks the commits since
     * the merge base on the default branch, instead of being skipped under the
     * check's own name (RM-776, B45-6).
     */
    public function test_a_hand_started_run_checks_from_the_merge_base(): void
    {
        $this->stubGit(author: 'Ada Example <ada@example.test>', subject: 'x', trailers: 'Someone Else <else@example.test>');

        [$exit, $output] = $this->runStep(base: '', event: 'workflow_dispatch');

        $this->assertSame(1, $exit, 'the commit since the merge base was read, and its sign-off does not match');
        $this->assertStringContainsString('sign-off does not match', $output);
        $this->assertStringContainsString('merge-base', (string) file_get_contents($this->bin.'/calls'));
    }

    /**
     * Output as one JSON line, for a failure message. Printed raw, a failing
     * run of this test would hand the runner the very commands it is about:
     * a forged `::stop-commands::` would silence the gate's own annotations.
     */
    private static function quoted(string $output): string
    {
        return (string) json_encode($output, JSON_UNESCAPED_SLASHES);
    }

    /** The step's script, as the runner would execute it. */
    private function script(): string
    {
        /** @var array{jobs: array{dco: array{steps: list<array{name?: string, run?: string}>}}} $workflow */
        $workflow = Yaml::parseFile(self::WORKFLOW);

        foreach ($workflow['jobs']['dco']['steps'] as $step) {
            if (($step['name'] ?? null) === self::STEP) {
                return (string) ($step['run'] ?? '');
            }
        }

        $this->fail('the dco job has no "'.self::STEP.'" step');
    }

    /**
     * A stand-in `git` that knows one commit and answers the three `show`
     * formats the step asks for. The values are written to files and `cat`-ed,
     * so a carriage return reaches the script byte for byte.
     */
    private function stubGit(string $author, string $subject, string $trailers, ?string $revList = null): void
    {
        file_put_contents($this->bin.'/author', $author);
        file_put_contents($this->bin.'/subject', $subject);
        file_put_contents($this->bin.'/trailers', $trailers);

        $dir = $this->bin;
        $sha = str_repeat('a1', 20);
        $list = $revList ?? 'echo '.$sha;

        file_put_contents($this->bin.'/git', <<<SH
            #!/usr/bin/env bash
            echo "\$*" >> '{$dir}/calls'
            case "\$*" in
              'rev-list --no-merges '*) {$list} ;;
              'rev-list --merges '*)    true ;;
              'merge-base '*)           echo {$sha}0 ;;
              *'%an <%ae>'*)            cat '{$dir}/author' ;;
              *'%(trailers'*)           cat '{$dir}/trailers' ;;
              *'%s'*)                   cat '{$dir}/subject' ;;
              *) echo "unexpected git \$*" >&2; exit 2 ;;
            esac
            SH);
        chmod($this->bin.'/git', 0o755);
    }

    /** @return array{0: int, 1: string} */
    private function runStep(string $base = 'b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2', string $event = 'pull_request'): array
    {
        $result = (new Factory)
            ->env([
                'BASE' => $base,
                'HEAD' => str_repeat('c3', 20),
                'EVENT' => $event,
                'DEFAULT_BRANCH' => 'development',
                'PATH' => $this->bin.':'.(string) getenv('PATH'),
            ])
            ->run(['bash', '-c', $this->script()]);

        return [(int) $result->exitCode(), $result->output().$result->errorOutput()];
    }
}
