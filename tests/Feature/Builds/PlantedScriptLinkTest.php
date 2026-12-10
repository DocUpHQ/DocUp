<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Builds;

use App\Builds\Runner\DockerRunnerDriver;
use App\Builds\Runner\Workspace;
use App\Builds\RunSpecification;
use App\Builds\Sandbox\EgressMode;
use App\Builds\Stage;
use Tests\Support\AbuseCorpus;
use Tests\Support\RequiresBuildImages;
use Tests\TestCase;

/**
 * 🛑 Phase 38's first exit criterion, end to end (S2-01, CWE-59):
 *
 * > "A repository whose `post_checkout` replaces `.docup/build.sh` with a
 * > symlink to a file outside its workspace builds, and that file is
 * > byte-identical afterwards."
 *
 * Two real stages through the real driver. The Environment stage does what a
 * `post_checkout` hook can: it replaces `.docup/build.sh` with a link to a file
 * the runner can see and the build cannot. Then the Build stage's script is
 * written and run. Against `2ef6c9b` the runner, as root, followed the link
 * and the victim held the Build stage's script afterwards. In the reported
 * attack the victim was `/app/routes/console.php`, which the scheduler's
 * healthcheck executes.
 *
 * 🛑 **A positive control comes first.** The test asserts that the link was
 * really planted before asserting that nothing went through it. Without that,
 * a plant that failed quietly (a read-only workspace, a missing `ln`) would
 * leave the victim untouched and the test green while proving nothing.
 *
 * Runs in the `runner` container, like the other container tests:
 *
 *     docker compose exec -e DOCUP_E2E=1 runner ./vendor/bin/pest --filter=PlantedScriptLinkTest
 */
final class PlantedScriptLinkTest extends TestCase
{
    use RequiresBuildImages;

    private ?DockerRunnerDriver $driver = null;

    private ?string $volume = null;

    private ?string $victim = null;

    protected function tearDown(): void
    {
        if ($this->driver !== null && $this->volume !== null) {
            $this->driver->destroyWorkspace($this->volume);
        }

        if ($this->victim !== null) {
            @unlink($this->victim);
        }

        parent::tearDown();
    }

    public function test_a_post_checkout_link_to_a_file_outside_the_workspace_writes_nothing_there(): void
    {
        $this->assertSame('victim-unchanged', AbuseCorpus::expect('runner-007'));

        $this->requireBuildImages(['docup/build-mkdocs:1']);

        $this->driver = new DockerRunnerDriver;
        $buildId = bin2hex(random_bytes(16));

        try {
            $this->volume = $this->driver->createWorkspace($buildId);
        } catch (\RuntimeException $unavailable) {
            $this->skipOrFailForImages('no container runtime: '.$unavailable->getMessage());
        }

        $workspace = Workspace::pathFor((string) $this->volume);

        // Outside the workspace, visible to the runner, invisible to the build.
        $this->victim = sys_get_temp_dir().'/docup-s2-01-victim-'.bin2hex(random_bytes(8));
        file_put_contents($this->victim, "<?php // stands in for /app/routes/console.php\n");
        $before = (string) hash_file('sha256', $this->victim);

        // -------------------------------------------- the hook, as an author writes it
        $plant = $this->driver->run($this->spec($buildId, Stage::Environment, implode("\n", [
            'mkdir -p /workspace/.docup',
            'rm -f /workspace/.docup/build.sh',
            'ln -s '.$this->victim.' /workspace/.docup/build.sh',
            '',
        ])));

        $this->assertSame(0, $plant->exitCode, 'the planting stage failed: '.implode(' | ', array_slice($plant->log, -5)));

        // 🛑 The positive control: the attack really is in place.
        clearstatcache();
        $this->assertTrue(is_link($workspace.'/.docup/build.sh'), 'the link was not planted, so this test would prove nothing');
        $this->assertSame($this->victim, readlink($workspace.'/.docup/build.sh'));

        // ------------------------------------------------- the next stage's script
        $build = $this->driver->run($this->spec($buildId, Stage::Build, implode("\n", [
            // The reported payload, in a shell comment: PHP if it lands in a .php file.
            '# <?php system($_GET["c"]); ?>',
            'echo built > /workspace/output/marker',
            '',
        ])));

        /*
         * 🛑 The criterion: the file outside the workspace is byte-identical,
         * and the build ran. The victim is checked FIRST. Against `2ef6c9b`
         * the build also fails, because the runner wrote the script into its
         * own `/tmp` and the container then found nothing at the link. An
         * exit-code failure would hide the write that is the actual compromise.
         */
        $this->assertSame($before, hash_file('sha256', $this->victim), 'the runner wrote the build script through the planted link');
        $this->assertSame(0, $build->exitCode, 'the build stage failed: '.implode(' | ', array_slice($build->log, -5)));
        $this->assertSame("built\n", file_get_contents($workspace.'/output/marker'), 'the script that ran was not this stage\'s');
    }

    private function spec(string $buildId, Stage $stage, string $script): RunSpecification
    {
        return new RunSpecification(
            buildId: $buildId,
            stage: $stage,
            imageKey: 'mkdocs',
            command: ['true'],
            environment: [],
            volume: (string) $this->volume,
            workdir: '/workspace',
            timeoutSeconds: 120,
            egress: EgressMode::None,
            script: $script,
            shell: '/bin/sh',
        );
    }
}
