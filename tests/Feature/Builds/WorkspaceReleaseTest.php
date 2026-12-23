<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Builds;

use App\Builds\Runner\RunnerDriver;
use App\Builds\Runner\RunOutcome;
use App\Builds\Runner\Spool;
use App\Builds\Runner\Workspace;
use App\Builds\RunSpecification;
use App\Console\Commands\RunnerCommand;
use Tests\TestCase;

/**
 * 🛑 RM-564 (§8.5.18): the runner removes the workspace of every finished
 * build, and sweeps one whose worker died before it asked.
 *
 * Only the build stage removed its workspace, so a build that stopped
 * earlier, or was answered from the fragment cache, left the checkout of a
 * private repository on the host for good.
 */
final class WorkspaceReleaseTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir().'/docup-release-'.bin2hex(random_bytes(6));
        mkdir($this->root.'/workspaces', 0o755, true);
        config()->set('builds.workspace_root', $this->root.'/workspaces');
    }

    protected function tearDown(): void
    {
        exec('rm -rf '.escapeshellarg($this->root));

        parent::tearDown();
    }

    public function test_a_requested_release_removes_the_workspace_and_its_marker(): void
    {
        $build = str_repeat('a', 32);
        $other = str_repeat('b', 32);
        $spool = new Spool($this->root.'/spool');
        $driver = $this->driver();

        foreach ([$build, $other] as $id) {
            mkdir(Workspace::pathFor(Workspace::volumeFor($id)).'/source', 0o755, true);
        }

        $spool->requestRelease($build);
        $this->assertSame([$build], $spool->releasesRequested());

        RunnerCommand::releaseFinished($driver, $spool);

        $this->assertDirectoryDoesNotExist(Workspace::pathFor(Workspace::volumeFor($build)), '🛑 a finished build left its checkout');
        $this->assertDirectoryExists(Workspace::pathFor(Workspace::volumeFor($other)), 'a release removed another build');
        $this->assertSame([], $spool->releasesRequested());
    }

    public function test_only_a_workspace_older_than_any_build_is_abandoned(): void
    {
        $old = Workspace::volumeFor(str_repeat('c', 32));
        $fresh = Workspace::volumeFor(str_repeat('d', 32));

        mkdir(Workspace::pathFor($old));
        mkdir(Workspace::pathFor($fresh));
        mkdir(Workspace::root().'/scripts');
        touch(Workspace::pathFor($old), time() - 7200);
        touch(Workspace::root().'/scripts', time() - 7200);

        $this->assertSame([$old], Workspace::abandoned(3600));
    }

    public function test_a_release_names_a_build_and_nothing_else(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new Spool($this->root.'/spool'))->requestRelease('../../etc');
    }

    private function driver(): RunnerDriver
    {
        return new class implements RunnerDriver
        {
            public function createWorkspace(string $buildId): string
            {
                return Workspace::volumeFor($buildId);
            }

            public function run(RunSpecification $spec, ?string $credential = null): RunOutcome
            {
                return RunOutcome::rejected('not in this test');
            }

            public function exportDirectory(string $volume, string $containerPath, string $destinationTar): bool
            {
                return false;
            }

            public function destroyWorkspace(string $volume): void
            {
                Workspace::remove(Workspace::pathFor($volume));
            }

            public function sweep(): int
            {
                return 0;
            }
        };
    }
}
