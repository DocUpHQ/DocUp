<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Builds;

use App\Builds\Runner\ArgvTemplate;
use App\Builds\Runner\Docker;
use App\Builds\Runner\DockerRunnerDriver;
use App\Builds\Runner\IsolationSelfTest;
use App\Builds\Runner\SelfTestResult;
use App\Builds\Runner\Warden;
use App\Builds\RunSpecification;
use App\Builds\Sandbox\EgressMode;
use App\Builds\Stage;
use Tests\TestCase;

/**
 * The argv the runner hands to Docker, recorded without Docker.
 *
 * The end-to-end sandbox tests prove these flags *work*, but only where a
 * Docker engine is available, so the mutation gate (which has none) saw the
 * lines as uncovered. Here a recording stub stands in for the `docker`
 * binary: {@see Docker} takes its binary as a constructor argument for
 * exactly this, so nothing in the classes under test changes to be tested.
 */
final class RunnerArgvRecordingTest extends TestCase
{
    private string $directory;

    private string $log;

    private string $stub;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir().'/docup-argv-'.bin2hex(random_bytes(6));
        mkdir($this->directory, 0700, true);
        $this->log = $this->directory.'/argv.log';
        $this->stub = $this->directory.'/docker';

        /*
         * One argument per line, then a separator, so an argument holding a
         * space is not split. The canned answers are the few the callers
         * read: a proxy container id, its sandbox address, and the warden's
         * readiness marker.
         */
        file_put_contents($this->stub, <<<SH
            #!/bin/sh
            for a in "\$@"; do printf '%s\\n' "\$a" >> '{$this->log}'; done
            printf '%s\\n' '--end--' >> '{$this->log}'
            prev=''
            for a in "\$@"; do
              if [ "\$prev" = '--env-file' ]; then stat -c '%a' "\$a" >> '{$this->directory}/env-mode.log'; printf '%s' "\$a" > '{$this->directory}/env-path.log'; fi
              prev="\$a"
            done
            case "\$1" in
              ps) echo proxy0123 ;;
              inspect) echo 172.30.0.2 ;;
              logs) echo 'docup-warden: ruleset installed' ;;
            esac
            exit 0
            SH);
        chmod($this->stub, 0700);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory.'/*') ?: [] as $file) {
            @unlink($file);
        }

        @rmdir($this->directory);

        parent::tearDown();
    }

    /**
     * 🛑 RM-156: the env file Docker reads is 0600 when Docker reads it.
     *
     * It carries the stage's environment. Created through PrivateFile, it
     * is private from the moment it exists; this records its mode from
     * inside the `docker run` the driver makes, and then that it is gone.
     */
    /**
     * 🛑 §8.5.14's pin keeps a registry's port. The first colon was taken as
     * the tag's, so a private registry's images could not be pinned at all
     * (RM-791, B14-16).
     */
    public function test_a_digest_replaces_the_tag_and_keeps_a_registry_port(): void
    {
        $digest = 'sha256:'.str_repeat('a', 64);

        foreach ([
            'registry.example:5000/docup/fetch:1' => 'registry.example:5000/docup/fetch',
            'registry.example:5000/docup/fetch' => 'registry.example:5000/docup/fetch',
            'ghcr.io/docuphq/fetch:1.2.3' => 'ghcr.io/docuphq/fetch',
            'fetch:latest' => 'fetch',
            'fetch' => 'fetch',
            'registry.example:5000/fetch@sha256:'.str_repeat('b', 64) => 'registry.example:5000/fetch',
        ] as $reference => $name) {
            $this->assertSame($name.'@'.$digest, DockerRunnerDriver::pinned($reference, $digest), $reference);
        }
    }

    public function test_the_env_file_is_private_while_docker_reads_it(): void
    {
        config(['builds.images.argv-test' => ['reference' => 'docup/argv-test:1', 'digest' => null]]);

        (new DockerRunnerDriver(cli: new Docker($this->stub)))->run(new RunSpecification(
            buildId: bin2hex(random_bytes(16)),
            stage: Stage::Build,
            imageKey: 'argv-test',
            command: ['true'],
            environment: ['SECRET_LOOKING' => 'value'],
            volume: 'ws-argv',
            workdir: '/workspace',
            timeoutSeconds: 30,
            egress: EgressMode::None,
        ));

        $this->assertSame("600\n", (string) @file_get_contents($this->directory.'/env-mode.log'));

        // The stage itself ran through the injected CLI as `<cli> run ...`:
        // its binary replaced the template's `docker`, nothing more, nothing less.
        $runs = array_values(array_filter(
            explode("--end--\n", (string) file_get_contents($this->log)),
            static fn (string $call): bool => str_contains($call, "--env-file\n"),
        ));
        $this->assertCount(1, $runs);
        $this->assertStringStartsWith("run\n", $runs[0]);
        $this->assertFileDoesNotExist((string) file_get_contents($this->directory.'/env-path.log'));
    }

    /**
     * 🛑 RM-576: a refused request is looked for in the proxy log's last
     * lines, not its whole log since the build started, which a build making
     * millions of refused requests made larger than the runner's memory.
     */
    public function test_the_proxy_log_is_read_from_its_tail(): void
    {
        $driver = new DockerRunnerDriver(cli: new Docker($this->stub));
        (new \ReflectionMethod($driver, 'proxyDenial'))->invoke($driver, 'warden-1', microtime(true));

        $this->assertAdjacent(['--tail', '20000'], $this->invocation('logs'), '🛑 the whole proxy log was read');
    }

    /** RM-70: the warden is never pulled; its image must already be local. */
    public function test_the_warden_runs_with_pull_never(): void
    {
        (new Warden(new Docker($this->stub)))->start('b0001', Stage::Build, '172.30.0.2');

        $this->assertAdjacent(['--pull', 'never'], $this->invocation('run'), 'the warden is started without --pull never');
    }

    /** RM-106: the output export runs the digest-pinned utility image. */
    public function test_the_output_export_runs_the_pinned_utility_image(): void
    {
        config(['builds.workspace_root' => $this->directory]);

        $driver = new DockerRunnerDriver(cli: new Docker($this->stub));
        $driver->exportDirectory('ws-export', '/workspace/output', $this->directory.'/out.tar');

        $argv = $this->invocation('run');

        $this->assertContains(ArgvTemplate::UTILITY_IMAGE, $argv, 'the export does not run the pinned utility image');
        $this->assertAdjacent([ArgvTemplate::UTILITY_IMAGE, 'tar'], $argv, 'the export runs something other than tar in the utility image');
    }

    /** RM-106: §8.5.12's self-test runs the same digest-pinned utility image. */
    public function test_the_isolation_self_test_runs_the_pinned_utility_image(): void
    {
        config(['builds.sandbox.egress' => 'open']);

        $docker = new Docker($this->stub);
        (new IsolationSelfTest($docker, new Warden($docker)))->run();

        $argv = $this->selfTestRuns()[0];

        $this->assertAdjacent([ArgvTemplate::UTILITY_IMAGE, 'sh'], $argv, 'the self-test does not run the pinned utility image');
    }

    /**
     * 🛑 RM-187: §8.5.12's self-test runs under the runtime builds get.
     *
     * It passed no `--runtime`, so a declared gVisor installation certified
     * its sandbox from a runc container, and a host without `runsc` passed.
     * The script names the runtime too, so the verdict in the spool says
     * what was tested.
     */
    public function test_the_isolation_self_test_runs_under_the_declared_runtime(): void
    {
        config(['builds.sandbox.egress' => 'open', 'builds.sandbox.isolation' => 'gvisor']);

        $docker = new Docker($this->stub);
        (new IsolationSelfTest($docker, new Warden($docker)))->run();

        $argv = $this->selfTestRuns()[0];

        $this->assertAdjacent(['--runtime', 'runsc'], $argv, 'the self-test ran under a runtime builds do not get');
        $this->assertStringContainsString('docup-selftest runtime OK started under runsc', (string) end($argv));
    }

    /** No declaration, no flag: the daemon's default is what a build would get, and the verdict says so. */
    public function test_an_undeclared_isolation_adds_no_runtime_flag(): void
    {
        config(['builds.sandbox.egress' => 'open', 'builds.sandbox.isolation' => null]);

        $docker = new Docker($this->stub);
        (new IsolationSelfTest($docker, new Warden($docker)))->run();

        $argv = $this->selfTestRuns()[0];

        $this->assertNotContains('--runtime', $argv);
        $this->assertStringContainsString('docup-selftest runtime OK the daemon default (no isolation declared)', (string) end($argv));
    }

    /** The runtime line parses as a passing check that keeps its detail whole. */
    public function test_the_runtime_verdict_reaches_the_summary(): void
    {
        $result = SelfTestResult::fromOutput("docup-selftest runtime OK started under runsc\n", 'docup-selftest');

        $this->assertSame([true, 'started under runsc'], $result->checks['runtime']);
        $this->assertStringContainsString('runtime: ok (started under runsc)', $result->summary);
    }

    /** RM-106: the pin is a digest, so a retagged `busybox:stable` cannot change what runs. */
    public function test_the_utility_image_names_a_digest(): void
    {
        $this->assertMatchesRegularExpression('/^busybox:[a-z0-9.]+@sha256:[0-9a-f]{64}$/', ArgvTemplate::UTILITY_IMAGE);
    }

    /**
     * 🛑 §8.5.12's proxied request asks for `DOCUP_SELF_TEST_URL`'s host. It
     * always asked for pypi.org, so an installation without PyPI on its
     * allowlist had a runner that would not start (RM-791, B14-14).
     */
    public function test_the_proxied_request_asks_for_the_configured_host(): void
    {
        config(['builds.sandbox.egress' => 'none', 'builds.sandbox.self_test.reachable' => 'http://mirror.internal:8080/simple/']);

        $docker = new Docker($this->stub);
        (new IsolationSelfTest($docker, new Warden($docker)))->run();

        $script = (string) end($this->selfTestRuns()[0]);
        $this->assertStringContainsString('CONNECT mirror.internal:8080 HTTP/1.1', $script);
        $this->assertStringNotContainsString('pypi.org', $script);

        // Written into a shell script, so cleaned as the forbidden targets are.
        config(['builds.sandbox.self_test.reachable' => 'https://mirror.example.com/simple/']);
        $this->assertSame('mirror.example.com:443', IsolationSelfTest::reachable());
        config(['builds.sandbox.self_test.reachable' => 'https://a$(id).example/']);
        $this->assertSame('aid.example:443', IsolationSelfTest::reachable());
        config(['builds.sandbox.self_test.reachable' => 'not a url']);
        $this->assertSame('pypi.org:443', IsolationSelfTest::reachable());
    }

    /**
     * 🛑 RM-578 (§8.5.12): under `none` the self-test still tests the
     * allowlist placement, which the fetch uses, and then the build's own
     * placement without the proxy checks it cannot pass. Required to reach
     * the proxy from a container with no network, the self-test failed and
     * the runner refused to start in two of the three documented modes.
     */
    public function test_the_self_test_checks_each_placement_for_what_it_can_be_asked(): void
    {
        foreach (['none' => 'none', 'open' => 'bridge'] as $mode => $network) {
            config(['builds.sandbox.egress' => $mode]);
            @unlink($this->log);

            $docker = new Docker($this->stub);
            (new IsolationSelfTest($docker, new Warden($docker)))->run();

            $runs = $this->selfTestRuns();
            $this->assertCount(2, $runs, $mode);

            $this->assertStringStartsWith('container:', $runs[0][array_search('--network', $runs[0], true) + 1]);
            $this->assertStringContainsString('proxy_tunnel', (string) end($runs[0]));

            $this->assertSame($network, $runs[1][array_search('--network', $runs[1], true) + 1]);
            $this->assertStringNotContainsString('proxy_tunnel', (string) end($runs[1]), '🛑 a placement with no route to the proxy is asked to use it');
            $this->assertStringContainsString('docup-selftest '.$mode.'_runtime OK', (string) end($runs[1]));
        }
    }

    /**
     * Every self-test container started, in order: the `run` calls of the
     * pinned utility image, which the warden's own `run` is not.
     *
     * @return list<list<string>>
     */
    private function selfTestRuns(): array
    {
        $runs = [];
        $current = [];

        foreach (file($this->log, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            if ($line !== '--end--') {
                $current[] = $line;

                continue;
            }

            if (($current[0] ?? null) === 'run' && in_array(ArgvTemplate::UTILITY_IMAGE, $current, true) && in_array('sh', $current, true)) {
                $runs[] = $current;
            }

            $current = [];
        }

        return $runs;
    }

    /**
     * The first recorded invocation whose first argument is $command.
     *
     * @return list<string>
     */
    private function invocation(string $command): array
    {
        $current = [];

        foreach (file($this->log, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            if ($line !== '--end--') {
                $current[] = $line;

                continue;
            }

            if (($current[0] ?? null) === $command) {
                return $current;
            }

            $current = [];
        }

        $this->fail("docker was never called with `{$command}`");
    }

    /**
     * @param  list<string>  $needle
     * @param  list<string>  $haystack
     */
    private function assertAdjacent(array $needle, array $haystack, string $message): void
    {
        $length = count($needle);

        for ($i = 0; $i + $length <= count($haystack); $i++) {
            if (array_slice($haystack, $i, $length) === $needle) {
                $this->addToAssertionCount(1);

                return;
            }
        }

        $this->fail($message.': '.implode(' ', $haystack));
    }
}
