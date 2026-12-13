<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Builds;

use App\Builds\Runner\ArgvTemplate;
use App\Builds\Runner\BuildScript;
use App\Builds\Runner\DockerRunnerDriver;
use App\Builds\Runner\SandboxPlacement;
use App\Builds\Runner\Workspace;
use App\Builds\RunSpecification;
use App\Builds\Sandbox\EgressMode;
use App\Builds\Stage;
use Tests\Support\AbuseCorpus;
use Tests\TestCase;

/**
 * 🛑 S2-01 (CWE-59): the runner never writes, creates or changes ownership
 * through a path a build can have replaced with a symbolic link.
 *
 * The runner is root and holds the Docker socket, and every stage can write
 * to the workspace, so any path in it may be a link by the next stage. A
 * stage script written to `<workspace>/.docup/build.sh` would follow a link a
 * `post_checkout` hook left there, to `/app/routes/console.php` say, and the
 * next stage's script, which the author also writes, would land there. And
 * `createWorkspace()`, which runs before every stage, would `chown` `source`
 * and `output` through whatever they had become.
 *
 * These tests need no Docker, so they run everywhere: the application
 * container, CI's suite, and the sandbox job, which runs them as root. Root
 * is what makes the ownership assertion bite. `PlantedScriptLinkTest` is the
 * same case end to end, through a real build container.
 */
final class BuildScriptTest extends TestCase
{
    private string $base;

    private string $outside;

    protected function setUp(): void
    {
        parent::setUp();

        $this->base = sys_get_temp_dir().'/docup-s2-01-'.bin2hex(random_bytes(8));
        $this->outside = $this->base.'/outside';
        mkdir($this->base.'/workspaces', 0o755, true);
        mkdir($this->outside, 0o755, true);

        config(['builds.workspace_root' => $this->base.'/workspaces']);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->base);

        parent::tearDown();
    }

    /**
     * §9.4's `runner-007`, without a container: a build has replaced
     * `.docup/build.sh` with a link to a file outside its workspace, and the
     * next stage's script is written.
     */
    public function test_a_planted_build_script_link_is_never_written_through(): void
    {
        $this->assertSame('victim-unchanged', AbuseCorpus::expect('runner-007'));

        $volume = (new DockerRunnerDriver)->createWorkspace(str_repeat('b', 32));
        $workspace = Workspace::pathFor($volume);

        $victim = $this->outside.'/console.php';
        file_put_contents($victim, "<?php // stands in for /app/routes/console.php\n");
        $before = (string) hash_file('sha256', $victim);

        mkdir($workspace.'/.docup', 0o755);
        symlink($victim, $workspace.'/.docup/build.sh');

        $directory = BuildScript::write($this->spec($volume, "<?php system(\$_GET['c']); ?>\n"));

        $this->assertSame($before, hash_file('sha256', $victim), 'the runner wrote through the planted link');
        $this->assertTrue(is_link($workspace.'/.docup/build.sh'), 'the planted link should be left alone, not replaced');
        $this->assertStringStartsNotWith($workspace.'/', $directory.'/', 'the script must not be inside the workspace');
        $this->assertSame("<?php system(\$_GET['c']); ?>\n", file_get_contents($directory.'/build.sh'));
    }

    public function test_a_planted_dot_docup_directory_link_is_never_written_through(): void
    {
        $volume = (new DockerRunnerDriver)->createWorkspace(str_repeat('c', 32));
        $workspace = Workspace::pathFor($volume);

        symlink($this->outside, $workspace.'/.docup');

        BuildScript::write($this->spec($volume));

        $this->assertSame([], array_values(array_diff((array) scandir($this->outside), ['.', '..'])));
    }

    /**
     * Mode 0444 in a 0755 directory: readable by the container's uid 10001
     * through the "other" bits, writable by nobody.
     */
    public function test_the_script_is_read_only_in_a_fresh_directory_of_its_own(): void
    {
        $volume = (new DockerRunnerDriver)->createWorkspace(str_repeat('d', 32));

        $first = BuildScript::write($this->spec($volume));
        $second = BuildScript::write($this->spec($volume));

        $this->assertNotSame($first, $second, 'a retried stage must not reuse the previous directory');
        $this->assertSame(0o444, fileperms($first.'/build.sh') & 0o777);
        $this->assertSame(0o755, fileperms($first) & 0o777);
        $this->assertStringStartsWith(BuildScript::volumeDirectory($volume).'/build-', $first);
    }

    /**
     * No container mounts the script tree, so a link inside it means
     * something other than a build has gone wrong. Refused, not followed.
     */
    public function test_a_link_in_the_script_tree_is_refused(): void
    {
        $volume = (new DockerRunnerDriver)->createWorkspace(str_repeat('e', 32));

        mkdir(dirname(BuildScript::volumeDirectory($volume)), 0o755, true);
        symlink($this->outside, BuildScript::volumeDirectory($volume));

        try {
            BuildScript::write($this->spec($volume));
            $this->fail('a linked script directory was accepted');
        } catch (\RuntimeException $refused) {
            $this->assertStringContainsString('not a plain directory', $refused->getMessage());
        }

        $this->assertSame([], array_values(array_diff((array) scandir($this->outside), ['.', '..'])));
    }

    public function test_discarding_removes_one_stage_directory_and_nothing_outside_the_tree(): void
    {
        $driver = new DockerRunnerDriver;
        $volume = $driver->createWorkspace(str_repeat('f', 32));

        $kept = BuildScript::write($this->spec($volume));
        $discarded = BuildScript::write($this->spec($volume));

        BuildScript::discard($discarded);
        BuildScript::discard($this->outside);

        $this->assertDirectoryDoesNotExist($discarded);
        $this->assertFileExists($kept.'/build.sh');
        $this->assertDirectoryExists($this->outside);

        // A workspace's scripts live outside it, so destroying it removes both.
        $driver->destroyWorkspace($volume);

        $this->assertDirectoryDoesNotExist(Workspace::pathFor($volume));
        $this->assertDirectoryDoesNotExist(BuildScript::volumeDirectory($volume));
    }

    /**
     * `createWorkspace()` runs before every stage, so from the second call on
     * it is looking at a tree a build has had. A link there is left alone:
     * nothing is created through it, and ownership is never changed through it.
     */
    public function test_creating_a_workspace_never_acts_through_a_planted_link(): void
    {
        $driver = new DockerRunnerDriver;
        $volume = $driver->createWorkspace(str_repeat('0', 32));
        $workspace = Workspace::pathFor($volume);

        // `output` now names a directory outside the workspace...
        $target = $this->outside.'/target';
        mkdir($target, 0o700);
        $this->removeTree($workspace.'/output');
        symlink($target, $workspace.'/output');

        // ...and `source` names one that does not exist yet.
        $this->removeTree($workspace.'/source');
        symlink($this->outside.'/created-through-a-link', $workspace.'/source');

        $owner = fileowner($target);

        $driver->createWorkspace(str_repeat('0', 32));

        clearstatcache();
        $this->assertTrue(is_link($workspace.'/output') && is_link($workspace.'/source'));
        $this->assertDirectoryDoesNotExist($this->outside.'/created-through-a-link');

        /*
         * Root is what makes this assertion bite: as anyone else the old
         * `chown` failed quietly too. CI's sandbox job runs this file as root,
         * and so does the application container.
         */
        $this->assertSame($owner, fileowner($target), 'ownership was changed through a planted link');
    }

    /**
     * The template half: the script directory is mounted read-only, outside
     * `/workspace`, and is the only path the container's argv names.
     */
    public function test_the_template_mounts_the_script_read_only_outside_the_workspace(): void
    {
        $spec = $this->spec('docup-build-test');
        $argv = (new ArgvTemplate)->render($spec, 'img', '/tmp/env', SandboxPlacement::isolated(), '/srv/scripts/x');

        $this->assertContains('type=bind,source=/srv/scripts/x,target=/docup,readonly', $argv);
        $this->assertSame([$spec->shell, '/docup/build.sh'], array_slice($argv, -2));
        $this->assertSame([], preg_grep('#/workspace/\.docup#', $argv));
    }

    /**
     * 🛑 §8.5.20: "A dependency or package cache MUST NOT be shared
     * *writably* between builds" (RM-115).
     *
     * Read from the argv that every build container is started with. Each
     * writable mount must be this build's own workspace, and two builds must
     * never share one. A tmpfs belongs to the container that mounts it, so it
     * cannot be shared. A named volume, or a writable bind to anywhere else,
     * would be the shared cache this requirement forbids.
     */
    public function test_no_build_container_mounts_anything_writable_another_build_could_share(): void
    {
        $writable = [];

        foreach (['docup-build-one', 'docup-build-two'] as $volume) {
            foreach ([[null, null], ["echo built\n", '/srv/scripts/'.$volume]] as [$script, $directory]) {
                $argv = (new ArgvTemplate)->render($this->spec($volume, $script), 'img', '/tmp/env', SandboxPlacement::isolated(), $directory);

                $this->assertSame([], array_values(array_intersect($argv, ['-v', '--volume', '--volumes-from'])), 'a volume flag can share a cache');

                foreach ($argv as $index => $argument) {
                    if ($argument !== '--mount') {
                        continue;
                    }

                    $mount = (string) ($argv[$index + 1] ?? '');

                    $this->assertStringStartsWith('type=bind,', $mount, 'a named volume outlives the build that wrote it');

                    if (str_ends_with($mount, ',readonly')) {
                        continue;
                    }

                    $this->assertSame(
                        'type=bind,source='.Workspace::pathFor($volume).',target=/workspace',
                        $mount,
                        '🛑 §8.5.20: the only writable mount is this build\'s own workspace',
                    );

                    $writable[$volume] = $mount;
                }
            }
        }

        $this->assertCount(2, array_unique($writable), '🛑 §8.5.20: two builds share a writable mount');
    }

    public function test_a_script_and_its_directory_come_together_or_not_at_all(): void
    {
        $template = new ArgvTemplate;

        foreach ([[$this->spec('docup-build-test'), null], [$this->spec('docup-build-test', null), '/srv/scripts/x']] as [$spec, $directory]) {
            try {
                $template->render($spec, 'img', '/tmp/env', SandboxPlacement::isolated(), $directory);
                $this->fail('a script without its mount, or a mount without a script, was rendered');
            } catch (\InvalidArgumentException $refused) {
                $this->assertStringContainsString('script directory', $refused->getMessage());
            }
        }
    }

    private function spec(string $volume, ?string $script = "echo built\n"): RunSpecification
    {
        return new RunSpecification(
            buildId: str_repeat('a', 32),
            stage: Stage::Build,
            imageKey: 'mkdocs',
            command: ['mkdocs', 'build'],
            environment: ['DOCUP_OUTPUT' => '/workspace/output'],
            volume: $volume,
            workdir: '/workspace/source',
            timeoutSeconds: 600,
            egress: EgressMode::None,
            script: $script,
            shell: '/bin/sh',
        );
    }

    /** Removes a tree without following a link out of it. */
    private function removeTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);

            return;
        }

        if (! is_dir($path)) {
            return;
        }

        foreach (array_diff((array) scandir($path), ['.', '..']) as $entry) {
            $this->removeTree($path.'/'.$entry);
        }

        @rmdir($path);
    }
}
