<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Builds;

use App\Builds\Runner\CgroupSampler;
use App\Builds\Runner\Docker;
use App\Builds\Runner\DockerRunnerDriver;
use App\Builds\Runner\IsolationSelfTest;
use App\Builds\Runner\RunnerDriver;
use App\Builds\Runner\RunOutcome;
use App\Builds\Runner\Spool;
use App\Builds\Runner\Subprocess;
use App\Builds\Runner\Warden;
use App\Builds\Runner\Workspace;
use App\Builds\RunSpecification;
use App\Builds\Sandbox\EgressMode;
use App\Builds\Stage;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\AbuseCorpus;
use Tests\TestCase;

/**
 * What one build may do to the runner and to the host it shares with every other
 * (§8.5.18, §8.5.21).
 *
 * A stand-in for the `docker` command says what a build says, so these run where
 * there is no container engine. {@see SandboxRefusalsTest} runs real containers.
 */
final class RunnerLimitsTest extends TestCase
{
    private const string VOLUME = 'docup-build-limits';

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir().'/docup-limits-'.bin2hex(random_bytes(6));
        File::ensureDirectoryExists($this->root.'/workspaces/'.self::VOLUME);
        File::ensureDirectoryExists($this->root.'/tmp');

        config()->set('builds.enabled', true);
        config()->set('builds.workspace_root', $this->root.'/workspaces');
        config()->set('builds.spool', $this->root.'/spool');
        config()->set('builds.images.limits-test', ['reference' => 'docup/limits-test:1', 'digest' => null]);
        config()->set('builds.limits.disk_mb', 1);
    }

    protected function tearDown(): void
    {
        Workspace::remove($this->root);

        parent::tearDown();
    }

    // ---------------------------------------------------------------- disk

    /** 🛑 RM-459: a build whose last act is to pass the limit exits 0, and is still refused. */
    public function test_a_build_that_ends_over_the_disk_limit_fails_although_it_exits_0(): void
    {
        $outcome = $this->run_('head -c 3000000 /dev/zero > '.$this->workspace().'/late; exit 0');

        $this->assertSame(0, $outcome->exitCode, 'the premise: the command succeeded');
        $this->assertSame(AbuseCorpus::expect('runner-010'), $outcome->failureClass.'.'.$outcome->failureReason);
    }

    public function test_a_build_within_the_limit_succeeds(): void
    {
        $outcome = $this->run_('head -c 300000 /dev/zero > '.$this->workspace().'/page; echo done');

        $this->assertNull($outcome->failureClass);
        $this->assertSame(['done'], $outcome->log);
    }

    /** A file full of holes takes no disk until its output is copied, which writes it whole. */
    public function test_a_sparse_file_counts_as_long_as_it_says_it_is(): void
    {
        $file = fopen($this->workspace().'/sparse', 'wb');
        $this->assertIsResource($file);
        ftruncate($file, 50_000_000);
        fclose($file);

        $this->assertOver('runner-011', 1_000_000);
        $this->assertGreaterThanOrEqual(50_000_000, Workspace::bytesUsed($this->workspace()));
    }

    /** An empty file has no bytes and still takes one of the host's inodes. */
    public function test_empty_files_are_counted(): void
    {
        for ($i = 0; $i < 300; $i++) {
            touch($this->workspace().'/'.$i);
        }

        $this->assertOver('runner-012', 1_000_000);
    }

    /** What the runner cannot look into is not taken for empty. */
    public function test_a_directory_that_cannot_be_measured_is_over_any_limit(): void
    {
        $path = $this->workspace().'/deep';
        $half = str_repeat('/'.str_repeat('d', 200), 11);

        // Two halves, each of which can be named, moved one into the other.
        mkdir($path.$half, 0700, true);
        mkdir($this->workspace().'/half'.$half, 0700, true);
        file_put_contents($this->workspace().'/half'.$half.'/hidden', str_repeat('x', 3_000_000));
        $this->assertTrue(rename($this->workspace().'/half', $path.$half.'/half'));

        $this->assertOver('runner-013', PHP_INT_MAX - 1);

        // 🛑 And its space is given back, though no path here can name the file.
        Workspace::remove($path);
        $this->assertDirectoryDoesNotExist($path);
    }

    /**
     * 🛑 RM-576: a tree with more directories waiting to be read than the walk
     * holds is over any limit. A directory with a million subdirectories put
     * a million paths on the stack, past the runner's memory limit.
     */
    public function test_a_tree_wider_than_the_walk_holds_is_over_any_limit(): void
    {
        for ($i = 0; $i < 20; $i++) {
            mkdir($this->workspace().'/d'.$i);
        }

        $this->assertSame(PHP_INT_MAX, Workspace::bytesUsed($this->workspace(), PHP_INT_MAX, 10));
        $this->assertLessThan(PHP_INT_MAX, Workspace::bytesUsed($this->workspace(), PHP_INT_MAX, 100));
    }

    public function test_a_directory_closed_to_the_runner_is_over_any_limit(): void
    {
        $closed = $this->workspace().'/closed';
        mkdir($closed);
        chmod($closed, 0);

        if (is_readable($closed)) {
            chmod($closed, 0700);
            $this->assertSame(0, posix_geteuid(), 'only root reads a directory nobody may');

            return;
        }

        $this->assertSame(PHP_INT_MAX, Workspace::bytesUsed($this->workspace(), 1_000_000));
        chmod($closed, 0700);
    }

    /** 🛑 A file that was deleted while open has no name to measure. The disk is what gets smaller. */
    public function test_a_disk_that_shrinks_by_more_than_the_limit_is_the_builds_doing_only_when_the_kernel_says_so(): void
    {
        $this->assertSame('resource.disk_quota_exceeded', AbuseCorpus::expect('runner-014'));

        $vanishing = new \ReflectionMethod(DockerRunnerDriver::class, 'diskIsVanishing');
        $driver = new DockerRunnerDriver(cli: new Docker($this->docker('exit 0')));
        $lost = (float) disk_free_space($this->root) + 50_000_000_000.0;

        $this->assertFalse($vanishing->invoke($driver, 0.0, null), 'the disk has more room than it had');
        $this->assertTrue($vanishing->invoke($driver, $lost, null), 'and nothing says it was somebody else');
        $this->assertTrue($vanishing->invoke($driver, $lost, $this->containerThatWrote(60_000_000_000)));
        $this->assertFalse($vanishing->invoke($driver, $lost, $this->containerThatWrote(4096)), 'a backup filled it');
    }

    // -------------------------------------------------------------- output

    /**
     * 🛑 RM-456: one byte that is not UTF-8, or a character cut in half at 8 KiB,
     * made the result impossible to write, which stopped the runner.
     */
    public function test_output_that_is_not_text_is_still_a_result(): void
    {
        $outcome = $this->run_("printf 'caf\\351\\n'; printf 'x%.0s' \$(seq 1 8191); printf '\\303\\251\\n'");

        $this->assertNull($outcome->failureClass);
        $this->assertCount(2, $outcome->log);
        $this->assertTrue(mb_check_encoding(implode('', $outcome->log), 'UTF-8'));
        $this->assertStringStartsWith('caf', $outcome->log[0]);

        $spool = Spool::fromConfig();
        $spool->writeResult('job-1', $outcome->toArray());
        $this->assertSame($outcome->log, $spool->readResult('job-1')?->log);
    }

    public function test_a_result_holding_any_bytes_at_all_can_be_written(): void
    {
        $spool = Spool::fromConfig();
        $spool->writeResult('job-2', (new RunOutcome(exitCode: 0, log: ["\xff\xfe"], facts: ['name' => "caf\xe9"]))->toArray());

        $this->assertSame(0, $spool->readResult('job-2')?->exitCode);
    }

    /** Output with no line break in it is held only as far as it will be kept. */
    public function test_a_line_that_never_ends_does_not_fill_the_runners_memory(): void
    {
        // Long enough for a look at the disk, which other programs use as well.
        config()->set('builds.limits.disk_mb', 2048);
        $before = memory_get_usage();
        memory_reset_peak_usage();

        $outcome = $this->run_('head -c 60000000 /dev/zero | tr "\\0" x');

        $this->assertNull($outcome->failureClass);
        $this->assertStringStartsWith(str_repeat('x', 8192), $outcome->log[0]);
        $this->assertLessThan(20_000_000, memory_get_peak_usage() - $before, 'the runner held all of it');
    }

    /** 🛑 RM-456: a result that cannot be written costs one build, not the runner. */
    public function test_the_runner_goes_on_when_a_result_cannot_be_written(): void
    {
        $spool = Spool::fromConfig();
        $spool->ensure();
        $first = $spool->submit($this->spec(str_repeat('1', 32)));
        touch($spool->root().'/inbox/'.$first.'.json', time() - 10);
        $second = $spool->submit($this->spec(str_repeat('2', 32)));

        // A directory where the first result has to go, so that writing it fails.
        mkdir($spool->root().'/tmp/'.$first.'.result.json');

        $this->app->instance(Spool::class, $spool);
        $docker = new Docker($this->docker('echo ok'));
        $this->app->instance(RunnerDriver::class, new DockerRunnerDriver(cli: $docker));
        $this->app->instance(IsolationSelfTest::class, new IsolationSelfTest($docker, new Warden($docker)));
        config()->set('builds.sandbox.egress', 'open');

        $this->assertSame(0, Artisan::call('docup:runner', ['--max-jobs' => 2]), Artisan::output());

        $this->assertNull($spool->readResult($first));
        $this->assertSame(['ok'], $spool->readResult($second)?->log, '🛑 the runner stopped at the first');
    }

    // ---------------------------------------------------------- the daemon

    /** 🛑 RM-458: the daemon keeps every byte a container prints, on the host's disk, unless told not to. */
    public function test_the_daemon_keeps_no_log_of_a_build(): void
    {
        $this->run_('echo x');
        (new DockerRunnerDriver(cli: new Docker($this->docker('exit 0'))))->exportDirectory(self::VOLUME, '/workspace/output', $this->root.'/out.tar');
        (new Warden(new Docker($this->docker('exit 0'))))->start('b0001', Stage::Build, '172.30.0.2');

        $runs = array_values(array_filter(explode("\n", (string) file_get_contents($this->root.'/calls')), static fn (string $call): bool => str_starts_with($call, 'run ')));

        $this->assertCount(3, $runs);
        $this->assertStringContainsString(' --log-driver none ', $runs[0]);
        $this->assertStringContainsString(' --log-driver none ', $runs[1]);
        $this->assertStringContainsString(' --log-driver json-file --log-opt max-size=1m ', $runs[2], 'its log is read, so it is kept and bounded');
    }

    /** 🛑 RM-457: more on standard error than a pipe holds, before anything on standard output. */
    public function test_a_command_that_fills_standard_error_is_read_to_its_end(): void
    {
        $done = Subprocess::run(['sh', '-c', 'head -c 400000 /dev/zero | tr "\\0" e >&2; echo out; exit 3'], 20.0);

        $this->assertSame(3, $done->status);
        $this->assertSame("out\n", $done->output);
        $this->assertSame(65_536, strlen($done->error), 'read whole, kept in part');
        $this->assertNull($done->stopped);
    }

    #[Group('timing')]
    public function test_a_command_that_never_ends_is_stopped(): void
    {
        $started = microtime(true);
        $done = Subprocess::run(['sleep', '60'], 0.5);

        $this->assertSame('timeout', $done->stopped);
        $this->assertSame(-1, $done->status);
        $this->assertLessThan(10.0, microtime(true) - $started);
    }

    public function test_an_output_larger_than_the_limit_is_not_collected(): void
    {
        $tar = $this->root.'/out.tar';
        $driver = fn (string $says): DockerRunnerDriver => new DockerRunnerDriver(cli: new Docker($this->docker($says)));

        $this->assertTrue($driver('head -c 1000000 /dev/zero')->exportDirectory(self::VOLUME, '/workspace/output', $tar));
        $this->assertSame(1_000_000, filesize($tar));

        $this->assertFalse($driver('head -c 9000000 /dev/zero')->exportDirectory(self::VOLUME, '/workspace/output', $tar));
        $this->assertFileDoesNotExist($tar, 'nor is part of it left behind');
        $this->assertMatchesRegularExpression('/^rm --force docup-export-[0-9a-f]{32}$/m', (string) file_get_contents($this->root.'/calls'));

        $this->assertFalse($driver('head -c 400000 /dev/zero >&2; exit 2')->exportDirectory(self::VOLUME, '/workspace/output', $tar));
    }

    // --------------------------------------------------------------- spool

    /** 🛑 RM-454: an answer already lying under a job's name is not that job's answer. */
    public function test_a_new_job_does_not_read_an_old_answer(): void
    {
        $spool = Spool::fromConfig();
        $spec = $this->spec(str_repeat('3', 32));
        $job = $spool->submit($spec);
        $spool->claimNext();
        $spool->writeResult($job, (new RunOutcome(exitCode: 0, log: ['old'], facts: []))->toArray());
        file_put_contents($spool->output($job), 'old');

        $this->assertSame($job, $spool->submit($spec));
        $this->assertNull($spool->readResult($job));
        $this->assertFileDoesNotExist($spool->output($job));
    }

    public function test_a_finished_build_and_an_abandoned_one_leave_nothing_behind(): void
    {
        $spool = Spool::fromConfig();
        $spool->ensure();
        [$mine, $other, $old] = [str_repeat('4', 32), str_repeat('5', 32), str_repeat('6', 32)];

        foreach ([$mine.'-fetch-probe_1', $mine.'-build', $other.'-build', $old.'-build'] as $job) {
            $spool->writeResult($job, (new RunOutcome(exitCode: 0, log: [], facts: []))->toArray());
            file_put_contents($spool->output($job), 'site');
        }

        $spool->discardBuild($mine);
        $this->assertSame([], glob($spool->root().'/*/'.$mine.'*'));
        $this->assertFileExists($spool->output($other.'-build'));

        foreach (glob($spool->root().'/*/'.$old.'*') ?: [] as $path) {
            touch($path, time() - 7200);
        }

        $this->assertSame(2, $spool->sweep(3600));
        $this->assertFileExists($spool->output($other.'-build'), 'a build in progress is not touched');
        $this->assertSame([], glob($spool->root().'/*/'.$old.'*'));
    }

    // ------------------------------------------------------------- helpers

    private function assertOver(string $case, int $ceiling): void
    {
        $this->assertSame('resource.disk_quota_exceeded', AbuseCorpus::expect($case));
        $this->assertGreaterThan($ceiling, Workspace::bytesUsed($this->workspace(), $ceiling));
    }

    private function workspace(): string
    {
        return $this->root.'/workspaces/'.self::VOLUME;
    }

    /** A build container that runs this, and exits as it does. */
    private function run_(string $script): RunOutcome
    {
        return (new DockerRunnerDriver(cli: new Docker($this->docker($script))))->run($this->spec(bin2hex(random_bytes(16))));
    }

    private function spec(string $buildId): RunSpecification
    {
        return new RunSpecification(
            buildId: $buildId,
            stage: Stage::Build,
            imageKey: 'limits-test',
            command: ['true'],
            environment: [],
            volume: self::VOLUME,
            workdir: '/workspace',
            timeoutSeconds: 60,
            egress: EgressMode::None,
        );
    }

    /** A `docker` that writes down how it was called, and for `run` does what the script says. */
    private function docker(string $script): string
    {
        $path = $this->root.'/docker-'.bin2hex(random_bytes(4));
        $calls = $this->root.'/calls';
        $exit = $path.'.exit';

        file_put_contents($path, <<<SH
            #!/bin/sh
            printf '%s\\n' "\$*" >> '{$calls}'
            case "\$1" in
              run)
                case "\$*" in *docup-selftest*) echo 'docup-selftest runtime OK stand-in'; exit 0 ;; esac
                ( {$script}
                )
                code=\$?
                echo \$code > '{$exit}'
                exit \$code ;;
              inspect)
                case "\$*" in
                  *ExitCode*|*OOMKilled*) printf '%s false\\n' "\$(cat '{$exit}' 2>/dev/null || echo 0)" ;;
                  *) echo 172.30.0.2 ;;
                esac ;;
              ps) echo proxy0123 ;;
              logs) echo 'docup-warden: ruleset installed' ;;
            esac
            exit 0
            SH);
        chmod($path, 0700);

        return $path;
    }

    private function containerThatWrote(int $bytes): CgroupSampler
    {
        $id = bin2hex(random_bytes(32));
        $group = $this->root.'/cgroup/docker/'.$id;
        File::ensureDirectoryExists($group);
        file_put_contents($group.'/memory.events', "low 0\noom_kill 0\n");
        file_put_contents($group.'/io.stat', "8:0 rbytes=1 wbytes=1024 rios=1 wios=1\n8:16 rbytes=1 wbytes=".($bytes - 1024)." rios=1 wios=1\n");
        config()->set('builds.sandbox.cgroup_root', $this->root.'/cgroup');

        $sampler = CgroupSampler::forContainer($id);
        $this->assertInstanceOf(CgroupSampler::class, $sampler);
        $this->assertSame($bytes, $sampler->bytesWritten());

        return $sampler;
    }
}
