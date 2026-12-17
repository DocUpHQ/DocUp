<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Builds;

use App\Builds\Sandbox\SandboxPolicy;
use App\Console\Doctor\Checks\BuildSandboxCheck;
use App\Console\Doctor\DoctorReport;
use Illuminate\Support\Facades\Artisan;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/**
 * 🛑 §8.1.7 (RM-303): an installation builds nothing, and nothing in it can
 * control Docker, until an operator turns building on.
 *
 * Building used to be on as shipped, and turning it off stopped builds being
 * asked for while the runner went on holding the container runtime's socket,
 * which is root on the host and was the reason to turn it off.
 *
 * The compose files are read here because they are what an operator runs. CI's
 * `install` job reads the same from the containers themselves.
 */
final class BuildingIsOffByDefaultTest extends TestCase
{
    /** The line that turns it on, which is the one switch there is. */
    private const string SWITCH = 'COMPOSE_FILE=compose.yaml:compose.builds.yaml';

    /** 🛑 No socket, no path that could hold one, no privilege and no way to take one. */
    public function test_nothing_in_the_default_stack_can_control_docker(): void
    {
        $services = $this->services('compose.yaml');
        $this->assertArrayNotHasKey('runner', $services);
        $this->assertGreaterThanOrEqual(6, count($services));

        foreach ($services as $name => $service) {
            foreach ($service['volumes'] ?? [] as $volume) {
                $this->assertIsString($volume);
                $this->assertDoesNotMatchRegularExpression('#\.sock|^/(var/)?run(/|:)|^/:#', $volume, "{$name} can reach the container runtime");
            }

            foreach (['privileged', 'pid', 'devices', 'cap_add', 'ipc'] as $power) {
                $this->assertArrayNotHasKey($power, $service, "{$name} is given {$power}");
            }

            $this->assertNotSame('host', $service['network_mode'] ?? null, $name);
            $this->assertStringNotContainsString('docup-runner', $service['image'] ?? '', "{$name} runs the image with the Docker client in it");
        }
    }

    /**
     * 🛑 The setting and the services that make it true come from one file.
     *
     * Apart, an installation could say it builds with nothing to build on, so
     * that builds queue for ever, or hold the socket while saying it does not.
     */
    public function test_one_file_turns_building_on(): void
    {
        $core = $this->services('compose.yaml');
        $builds = $this->services('compose.builds.yaml');

        foreach (['app', 'worker', 'scheduler'] as $name) {
            $this->assertSame('false', $core[$name]['environment']['DOCUP_BUILDS_ENABLED'] ?? null, "{$name}: `.env` must not decide this, because compose.yaml has no runner");
            $this->assertSame('true', $builds[$name]['environment']['DOCUP_BUILDS_ENABLED'] ?? null, $name);
        }

        $this->assertSame('true', $builds['runner']['environment']['DOCUP_BUILDS_ENABLED'] ?? null);
        $this->assertContains('/var/run/docker.sock:/var/run/docker.sock:ro', $builds['runner']['volumes'] ?? []);

        foreach (glob(base_path('compose*.yaml')) ?: [] as $file) {
            if (basename($file) !== 'compose.builds.yaml') {
                $this->assertDoesNotMatchRegularExpression('/^\s+DOCUP_BUILDS_ENABLED: "?true/m', (string) file_get_contents($file), basename($file));
                $this->assertDoesNotMatchRegularExpression('/^\s+- .*docker\.sock/m', (string) file_get_contents($file), basename($file));
            }
        }
    }

    /** A deployment that does not use Compose, and says nothing, builds nothing. */
    public function test_a_deployment_that_says_nothing_builds_nothing(): void
    {
        $source = (string) file_get_contents(config_path('builds.php'));
        $this->assertStringContainsString("env('DOCUP_BUILDS_ENABLED', false)", $source);

        foreach ([null, false, 'true', 1] as $unclear) {
            config()->set('builds.enabled', $unclear);
            $this->assertFalse(SandboxPolicy::fromConfig()->buildsEnabled, 'only an explicit yes turns building on');
        }

        config()->set('builds.enabled', true);
        $this->assertTrue(SandboxPolicy::fromConfig()->buildsEnabled);
    }

    /** 🛑 A runner started by hand does not start, so it never reaches the runtime. */
    public function test_a_runner_refuses_to_start_while_building_is_off(): void
    {
        config()->set('builds.enabled', false);

        $this->assertSame(1, Artisan::call('docup:runner', ['--once' => true]));
        $this->assertStringContainsString('building is off here', Artisan::output());
    }

    /** The doctor says which of the two an installation is, and where turning it on is explained. */
    public function test_the_doctor_says_building_is_off(): void
    {
        config()->set('builds.enabled', false);
        $report = new DoctorReport;
        (new BuildSandboxCheck)->run($report);

        $said = json_encode($report->results(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $this->assertStringContainsString('building is off', $said);
        $this->assertStringContainsString('Building from repositories', $said);
    }

    /** The manual, the shipped settings and CI turn it on in the same words. */
    public function test_the_manual_says_what_it_allows_and_how_to_turn_it_on(): void
    {
        $guide = (string) file_get_contents(base_path('docs/operator/docs/installing.md'));
        $start = strpos($guide, "\n## Building from repositories\n");
        $this->assertNotFalse($start);
        $section = substr($guide, $start, (int) strpos($guide, "\n### Turning it off again\n", $start) - $start);

        $this->assertStringContainsString('🛑 **Building gives DocUp control of the machine it runs on.**', $section);
        $this->assertStringContainsString('**give DocUp a machine of its own**', $section);

        preg_match('/^```bash\n(.*?)^```/ms', $section, $block);
        $commands = $block[1] ?? '';
        $this->assertStringContainsString(self::SWITCH, $commands);

        /** @var array{jobs: array{install: array{steps: list<array{name?: string, run?: string}>}}} $gate */
        $gate = Yaml::parseFile(base_path('.github/workflows/gate.yml'));
        $steps = array_column($gate['jobs']['install']['steps'], 'run', 'name');
        $this->assertSame("set -euo pipefail\n".$commands, $steps['Turn building on, as the operator guide says'] ?? null, 'CI does not run what the guide says');

        $this->assertStringContainsString('# '.self::SWITCH, (string) file_get_contents(base_path('.env.example')));
        $this->assertStringContainsString('installing.md#building-from-repositories', (string) file_get_contents(base_path('README.md')));
    }

    /** @return array<string, array{volumes?: list<mixed>, environment?: array<string, mixed>, image?: string, network_mode?: string}> */
    private function services(string $file): array
    {
        /** @var array{services: array<string, array{volumes?: list<mixed>, environment?: array<string, mixed>, image?: string, network_mode?: string}>} $parsed */
        $parsed = Yaml::parseFile(base_path($file));

        return $parsed['services'];
    }
}
