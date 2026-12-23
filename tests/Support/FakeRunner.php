<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Support;

use App\Builds\Runner\Spool;

/**
 * A runner stand-in on a private spool, so a test can drive
 * BuildPipeline::run() through every stage without Docker.
 *
 * The real runner is exercised by EndToEndBuildTest, which skips without
 * one. This one exists so the pipeline's own decisions after the fetch
 * (collect, publish, finalise, the fragment cache) run in every suite,
 * including the mutation job, which has no runner (§9.4).
 */
final class FakeRunner
{
    /** @var resource|null */
    private $process;

    private readonly string $directory;

    /**
     * @var array{commit_sha: string|null, commits: array<string, string>, takes_ms: int, files: list<string>, pages: array<string, string>, export: string, build_exit: int, config?: array{string, string}}
     */
    private array $scenario;

    public function __construct(public readonly Spool $spool, string $commitSha)
    {
        $this->directory = $spool->root().'-runner';

        if (! is_dir($this->directory) && ! mkdir($this->directory, 0o700, true)) {
            throw new \RuntimeException('could not create '.$this->directory);
        }

        $this->scenario = [
            'commit_sha' => $commitSha,
            'commits' => [],
            'takes_ms' => 0,
            'files' => ['mkdocs.yml', 'docs/index.md'],
            'pages' => ['html/index.html' => '<!doctype html><title>Built</title><p>FAKE-RUNNER-PAGE</p>'],
            'export' => 'tar',
            'build_exit' => 0,
        ];

        $this->write();
    }

    /**
     * Say which files the repository holds, which is what the generator is inferred from.
     *
     * @param  list<string>  $files
     */
    public function has(array $files): self
    {
        $this->scenario['files'] = $files;
        $this->write();

        return $this;
    }

    /**
     * What the build writes, by its path in the output.
     *
     * @param  array<string, string>  $pages
     */
    public function pages(array $pages): self
    {
        $this->scenario['pages'] = $pages;
        $this->write();

        return $this;
    }

    /** The runtime refuses the first this many fetch containers (RM-571). */
    public function refusesFetches(int $times): self
    {
        $this->scenario['refuse_fetches'] = $times;
        $this->write();

        return $this;
    }

    /** The fetch leaves a record with no commit in it. */
    public function reportsNoCommit(): self
    {
        $this->scenario['commit_sha'] = null;
        $this->write();

        return $this;
    }

    /** This repository's checkout is at a commit of its own. */
    public function hasCommit(string $cloneUrl, string $commitSha): self
    {
        $this->scenario['commits'][$cloneUrl] = $commitSha;
        $this->write();

        return $this;
    }

    /** The build stage takes this long. */
    public function takes(int $milliseconds): self
    {
        $this->scenario['takes_ms'] = $milliseconds;
        $this->write();

        return $this;
    }

    /**
     * Say how the build stage's output directory comes back.
     *
     * @param  'tar'|'empty'|'missing'  $how
     */
    /** The checkout carries this configuration file, as the real fetch reports it (§8.4.1). */
    public function configures(string $filename, string $contents): self
    {
        $this->scenario['config'] = [$filename, $contents];
        $this->write();

        return $this;
    }

    /** The build step exits with this code. */
    public function buildExits(int $code): self
    {
        $this->scenario['build_exit'] = $code;
        $this->write();

        return $this;
    }

    public function exports(string $how): self
    {
        $this->scenario['export'] = $how;
        $this->write();

        return $this;
    }

    /**
     * Start the child process and wait until it has booted. Idempotent.
     *
     * @throws \RuntimeException when it cannot be started or does not boot
     */
    public function start(): self
    {
        if ($this->process !== null) {
            return $this;
        }

        @unlink($this->directory.'/stop');
        @unlink($this->directory.'/ready');

        $process = proc_open(
            [PHP_BINARY, __DIR__.'/fake-runner.php', $this->spool->root(), $this->scenarioPath()],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $this->directory.'/stdout', 'a'], 2 => ['file', $this->directory.'/stderr', 'a']],
            $pipes,
        );

        if (! is_resource($process)) {
            throw new \RuntimeException('could not start the fake runner');
        }

        $this->process = $process;

        $deadline = microtime(true) + 30;

        while (! is_file($this->directory.'/ready')) {
            if (microtime(true) > $deadline || ! proc_get_status($process)['running']) {
                $this->stop();

                throw new \RuntimeException('the fake runner did not start: '.$this->errors());
            }

            usleep(20_000);
        }

        return $this;
    }

    /** Stop the child process and wait for it. */
    public function stop(): void
    {
        if ($this->process === null) {
            return;
        }

        touch($this->directory.'/stop');

        $deadline = microtime(true) + 5;

        while (microtime(true) < $deadline && proc_get_status($this->process)['running']) {
            usleep(20_000);
        }

        proc_terminate($this->process);
        proc_close($this->process);
        $this->process = null;
    }

    /**
     * The stages that reached the runner, in order.
     *
     * @return list<array{stage: string, git_username: string|null, export: bool, environment: list<string>, edit_url: string|null, base_path: string|null}>
     */
    public function jobs(): array
    {
        $path = $this->directory.'/jobs.jsonl';

        if (! is_file($path)) {
            return [];
        }

        $jobs = [];

        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            /** @var array{stage: string, git_username: string|null, export: bool, environment: list<string>, edit_url: string|null, base_path: string|null} $job */
            $job = json_decode($line, true, 8, JSON_THROW_ON_ERROR);
            $jobs[] = $job;
        }

        return $jobs;
    }

    /** What the child wrote to stderr, for a failure message. */
    public function errors(): string
    {
        return (string) @file_get_contents($this->directory.'/stderr');
    }

    private function scenarioPath(): string
    {
        return $this->directory.'/scenario.json';
    }

    private function write(): void
    {
        file_put_contents($this->scenarioPath(), json_encode($this->scenario, JSON_THROW_ON_ERROR));
    }
}
