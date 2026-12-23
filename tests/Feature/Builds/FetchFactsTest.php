<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Builds;

use App\Builds\BuildEnvironment;
use App\Builds\BuildFailure;
use App\Builds\BuildPipeline;
use App\Builds\FailureCatalogue;
use App\Builds\FailureClass;
use App\Builds\Runner\DockerRunnerDriver;
use App\Builds\Runner\RunOutcome;
use App\Builds\Runner\Spool;
use App\Builds\Runner\Workspace;
use App\Builds\RunSpecification;
use App\Builds\Sandbox\EgressMode;
use App\Builds\Stage;
use App\Models\Build;
use App\Models\ComponentSource;
use App\Models\Repository;
use Illuminate\Support\Facades\File;
use Tests\Support\AbuseCorpus;
use Tests\Support\FakeRunner;
use Tests\TestCase;

/**
 * 🛑 RM-97 (S2-07): a fetch whose result cannot be read stops the build.
 *
 * The runner reads `fetch-result.json` into a build's facts, and reads a
 * missing, oversized or invalid one as no facts. Until RM-97 the pipeline
 * accepted that. A missing commit skipped §8.5.1's pin check, and a missing
 * `config_b64` read as a repository with no `.docup.yaml`. So one hostile
 * filename, or one valid configuration file over 48 KiB, silently disabled
 * both.
 *
 * None of this needs a container, and so it runs where the mutation gate
 * runs. The runner's half is a static read of a file. The pipeline's half is
 * reached through the spool, the one seam between the two processes: the
 * runner's answer is written to the outbox before the pipeline asks, which is
 * where the real runner would have put it.
 */
final class FetchFactsTest extends TestCase
{
    private string $root;

    private ?FakeRunner $runner = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir().'/docup-facts-'.bin2hex(random_bytes(6));
        File::ensureDirectoryExists($this->root.'/workspaces/docup-build-facts');
        config()->set('builds.workspace_root', $this->root.'/workspaces');
        config()->set('builds.spool', $this->root.'/spool');

        /*
         * CI runs tests/Feature/Builds in the runner container, which holds no
         * APP_KEY by design (§11.2). The pipeline's credential vault refuses
         * to exist without one. A random key, made here and gone with the
         * test, seals nothing: the repository has no credential.
         */
        config()->set('app.key', 'base64:'.base64_encode(random_bytes(32)));
        $this->app->forgetInstance(Spool::class);
        $this->app->forgetInstance(BuildPipeline::class);
    }

    protected function tearDown(): void
    {
        $this->runner?->stop();
        File::deleteDirectory($this->root);

        parent::tearDown();
    }

    public function test_a_result_up_to_the_bound_is_read_and_one_byte_more_is_not(): void
    {
        // Pinned as a number: §8.4.9's largest configuration file is
        // 349,528 bytes of base64, and the bound has to admit it.
        $this->assertSame(1_048_576, DockerRunnerDriver::MAX_FACTS_BYTES);

        $body = '{"commit_sha":"'.str_repeat('a', 40).'"}';
        $this->writeResult(str_pad($body, 1_048_576));
        $this->assertSame(str_repeat('a', 40), DockerRunnerDriver::readFacts($this->spec())['commit_sha'] ?? null);

        $this->writeResult(str_pad($body, 1_048_577));
        $this->assertSame([], DockerRunnerDriver::readFacts($this->spec()));
    }

    public function test_an_unreadable_result_reads_as_no_facts(): void
    {
        $this->assertSame([], DockerRunnerDriver::readFacts($this->spec()), 'missing');

        $this->writeResult('{"files": ["docs/caf\303\251.md"]}');
        $this->assertSame([], DockerRunnerDriver::readFacts($this->spec()), 'invalid JSON');

        file_put_contents($this->root.'/elsewhere.json', '{"commit_sha":"'.str_repeat('b', 40).'"}');
        unlink($this->resultPath());
        symlink($this->root.'/elsewhere.json', $this->resultPath());
        $this->assertSame([], DockerRunnerDriver::readFacts($this->spec()), 'a link is not followed');
    }

    public function test_only_the_fetch_stage_has_a_result(): void
    {
        $this->writeResult('{"commit_sha":"'.str_repeat('a', 40).'"}');

        $this->assertSame([], DockerRunnerDriver::readFacts($this->spec(Stage::Build)));
        $this->assertNotSame([], DockerRunnerDriver::readFacts($this->spec()));
    }

    /** 🛑 The pipeline's half: no commit, no build. */
    public function test_a_fetch_that_reports_no_commit_fails_the_build(): void
    {
        // §9.4's `runner-008`: the pin check still runs, or the build stops.
        $this->assertSame('pin-check-still-runs', AbuseCorpus::expect('runner-008'));

        $this->runner()->reportsNoCommit()->start();

        try {
            $this->fetchPass();
            $refused = null;
        } catch (BuildFailure $failure) {
            $refused = $failure;
        }

        $this->assertInstanceOf(BuildFailure::class, $refused, 'a fetch with no readable result was accepted');
        $this->assertSame(FailureClass::Infra, $refused->class);
        $this->assertSame('fetch_result_unreadable', $refused->reason);
        $this->assertSame(Stage::Fetch, $refused->stage);
        $this->assertStringNotContainsString('No description is recorded', FailureCatalogue::message('infra.fetch_result_unreadable'));
    }

    public function test_a_fetch_that_reports_its_commit_goes_on(): void
    {
        $this->runner()->start();

        $this->assertSame(str_repeat('c', 40), $this->fetchPass()->facts['commit_sha']);
    }

    /**
     * 🛑 RM-454: a site built from two repositories fetches twice, and the second
     * fetch read the first one's answer as its own. Its commit was then checked
     * against the other repository's, so the build failed, or passed unchecked.
     */
    public function test_each_repository_of_one_build_has_an_answer_of_its_own(): void
    {
        [$first, $second] = ['https://docup.invalid/fixture.git', 'https://docup.invalid/other.git'];
        $this->runner()->hasCommit($second, str_repeat('d', 40))->start();

        $this->assertSame(str_repeat('c', 40), $this->fetchPass($first, '_0')->facts['commit_sha']);
        $this->assertSame(str_repeat('d', 40), $this->fetchPass($second, '_1')->facts['commit_sha']);
    }

    /** The stand-in runner, whose checkouts are at one commit. */
    private function runner(): FakeRunner
    {
        return $this->runner = new FakeRunner(app(Spool::class), str_repeat('c', 40));
    }

    /**
     * The pipeline's fetch pass, which is private because nothing outside a
     * build should start one. Unsaved models are enough: the pass reads
     * their attributes, and a repository with no credential sends none.
     */
    private function fetchPass(string $url = 'https://docup.invalid/fixture.git', string $slot = ''): RunOutcome
    {
        $build = (new Build)->forceFill(['id' => hex2bin($this->buildIdHex())]);
        $repository = (new Repository)->forceFill(['clone_url' => $url]);
        $source = (new ComponentSource)->forceFill(['source_path' => '']);

        $pass = new \ReflectionMethod(BuildPipeline::class, 'fetchPass');

        /** @var RunOutcome */
        return $pass->invoke(app(BuildPipeline::class), $build, $repository, $source, 'main', 'checkout', [], 20, BuildEnvironment::REPOSITORY_PATH, $slot);
    }

    private function buildIdHex(): string
    {
        return str_repeat('f', 32);
    }

    private function spec(Stage $stage = Stage::Fetch): RunSpecification
    {
        return new RunSpecification(
            buildId: str_repeat('a', 32),
            stage: $stage,
            imageKey: $stage === Stage::Fetch ? 'fetch' : 'mkdocs',
            command: ['https://docup.invalid/fixture.git', 'main'],
            environment: [],
            volume: 'docup-build-facts',
            workdir: '/workspace',
            timeoutSeconds: 60,
            egress: EgressMode::None,
        );
    }

    private function resultPath(): string
    {
        return Workspace::pathFor('docup-build-facts').'/fetch-result.json';
    }

    private function writeResult(string $body): void
    {
        @unlink($this->resultPath());
        file_put_contents($this->resultPath(), $body);
    }
}
