<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Assurance;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * 🛑 §9.3.6 in every workflow, not one (CI-07).
 *
 * `ScannerStackTest` pinned `scanners.yml`'s actions to commit SHAs first,
 * and that was the only file anything checked. The 2026-12-10 review counted 28
 * tag references in `gate.yml` and `release.yml`, among them the release job,
 * which holds `contents: write` and `id-token: write`: a moved upstream tag would
 * run there with the power to re-point tags, replace release assets and sign with
 * the project's keyless identity. It also found the Semgrep container untagged,
 * because the old check read only `uses:` lines.
 *
 * So every assertion here walks every file in `.github/workflows/`. A new
 * workflow is covered the moment it exists; nobody has to remember to add it.
 */
final class WorkflowSupplyChainTest extends TestCase
{
    private const string WORKFLOWS = __DIR__.'/../../../.github/workflows';

    /**
     * 🛑 Every `uses:` names a 40-character commit SHA and keeps a comment
     * naming the release, because a tag is a pointer somebody else can move and
     * a bare SHA is unreviewable.
     */
    public function test_every_action_in_every_workflow_is_pinned_to_a_sha(): void
    {
        $checked = 0;

        foreach (self::workflows() as $name => $source) {
            preg_match_all('/^\s*(?:-\s+)?uses:\s*(\S+)(.*)$/m', $source, $matches, PREG_SET_ORDER);

            foreach ($matches as [, $uses, $rest]) {
                // A local workflow or action is this repository at the caller's
                // own commit: pinned by construction, with no upstream to move
                // it. `release.yml` calls `./.github/workflows/gate.yml` so.
                if (str_starts_with($uses, './')) {
                    continue;
                }

                $checked++;

                $this->assertMatchesRegularExpression(
                    '/@[0-9a-f]{40}$/',
                    $uses,
                    "{$name}: `{$uses}` is not pinned to a commit SHA (§9.3.6)",
                );

                $this->assertMatchesRegularExpression(
                    '/^\s+#\s*v?\d+\.\d+\.\d+\b/',
                    $rest,
                    "{$name}: `{$uses}` has no comment naming the exact release it pins, so the pin cannot be reviewed",
                );
            }
        }

        // Thirty-odd references today. A walk that found none read nothing.
        $this->assertGreaterThan(30, $checked, 'the walk found almost no actions, so it is reading the wrong files');
    }

    /**
     * 🛑 No checkout leaves the job's token in `.git/config`, where every later
     * step, and every container that mounts the workspace, can read it. No job
     * here talks to a git remote after checkout, so none needs it.
     */
    public function test_every_checkout_drops_its_credentials(): void
    {
        $checked = 0;

        foreach (self::parsed() as $name => $workflow) {
            foreach ($workflow['jobs'] as $job => $definition) {
                foreach ($definition['steps'] ?? [] as $index => $step) {
                    if (! str_starts_with((string) ($step['uses'] ?? ''), 'actions/checkout@')) {
                        continue;
                    }

                    $checked++;

                    $this->assertFalse(
                        $step['with']['persist-credentials'] ?? null,
                        "{$name}: job `{$job}` step {$index} checks out with its token persisted",
                    );
                }
            }
        }

        $this->assertGreaterThan(15, $checked, 'the walk found almost no checkouts, so it is reading the wrong files');
    }

    /**
     * 🛑 Every image a job starts is pinned by digest, as an action is pinned
     * by SHA: the job's own container runs every step, and a service container
     * shares the job's network. A tag stays beside the digest so a reader can
     * tell what it is.
     */
    public function test_every_job_image_is_pinned_by_digest(): void
    {
        $checked = 0;

        foreach (self::parsed() as $name => $workflow) {
            foreach ($workflow['jobs'] as $job => $definition) {
                $images = [];

                if (isset($definition['container'])) {
                    $images['container'] = is_array($definition['container'])
                        ? (string) ($definition['container']['image'] ?? '')
                        : (string) $definition['container'];
                }

                foreach ((array) ($definition['services'] ?? []) as $service => $spec) {
                    $images["service {$service}"] = is_array($spec) ? (string) ($spec['image'] ?? '') : (string) $spec;
                }

                foreach ($images as $role => $image) {
                    $checked++;

                    $this->assertMatchesRegularExpression(
                        '/:[\w.-]+@sha256:[0-9a-f]{64}$/',
                        $image,
                        "{$name}: job `{$job}` {$role} is `{$image}`, not a tagged image pinned by digest",
                    );
                }
            }
        }

        $this->assertGreaterThan(5, $checked, 'the walk found almost no images, so it is reading the wrong files');
    }

    /**
     * 🛑 CI-16: Composer's token is in the environment of the steps that
     * install, and nowhere else. Set workflow-wide, it reached every step of
     * every gate job, `npm ci`'s lifecycle scripts and the pull request's own
     * test code among them.
     *
     * The other direction keeps the reason it exists: on `gate.yml`, every
     * `composer install` on the runner has it, because unauthenticated
     * downloads from `api.github.com` failed four consecutive gate runs.
     * Keeping that list complete is this test's job.
     */
    public function test_the_composer_token_reaches_only_the_install_steps(): void
    {
        $carriers = 0;

        foreach (self::parsed() as $name => $workflow) {
            $this->assertArrayNotHasKey('COMPOSER_AUTH', $workflow['env'] ?? [], "{$name} gives Composer's token to every step");

            foreach ($workflow['jobs'] as $job => $definition) {
                $this->assertArrayNotHasKey('COMPOSER_AUTH', (array) ($definition['env'] ?? []), "{$name}: job `{$job}` gives Composer's token to every step");

                foreach ((array) ($definition['steps'] ?? []) as $index => $step) {
                    /** @var array{run?: string, env?: array<string, string>} $step */
                    $run = $step['run'] ?? '';
                    $carries = array_key_exists('COMPOSER_AUTH', $step['env'] ?? []);

                    if ($carries) {
                        $carriers++;
                        $this->assertStringContainsString('composer install', $run, "{$name}: job `{$job}` step {$index} holds Composer's token and installs nothing");
                    }

                    if ($name === 'gate.yml' && str_starts_with(ltrim($run), 'composer install')) {
                        $this->assertTrue($carries, "{$name}: job `{$job}` step {$index} installs without Composer's token, which is how the gate's runs failed on the rate limit");
                    }
                }
            }
        }

        $this->assertGreaterThan(5, $carriers, 'the walk found almost no install steps, so it is reading the wrong files');
    }

    /**
     * 🛑 Every `docker compose run` that installs Composer packages passes the
     * token and the download limit into the container, and every workflow
     * that installs sets the limit: `docker compose run` takes nothing from
     * the host, and four gate jobs installed with neither (RM-776, B45-8).
     */
    public function test_every_containerised_install_gets_the_token_and_the_limit(): void
    {
        $found = 0;

        foreach (self::parsed() as $name => $workflow) {
            $installs = false;

            foreach ($workflow['jobs'] as $job => $definition) {
                foreach ((array) ($definition['steps'] ?? []) as $index => $step) {
                    /** @var array{run?: string, env?: array<string, string>} $step */
                    $run = (string) preg_replace('/\\\\\n\s*/', ' ', $step['run'] ?? '');

                    if (! str_contains($run, 'composer install')) {
                        continue;
                    }

                    $installs = true;

                    if (preg_match('/docker compose\b.*\brun\b/', $run) !== 1) {
                        continue;
                    }

                    $found++;
                    $this->assertStringContainsString('-e COMPOSER_AUTH', $run, "{$name}: job `{$job}` step {$index}");
                    $this->assertStringContainsString('-e COMPOSER_MAX_PARALLEL_HTTP', $run, "{$name}: job `{$job}` step {$index}");
                    $this->assertArrayHasKey('COMPOSER_AUTH', $step['env'] ?? [], "{$name}: job `{$job}` step {$index}");
                }
            }

            if ($installs) {
                $this->assertSame('6', (string) ($workflow['env']['COMPOSER_MAX_PARALLEL_HTTP'] ?? ''), "{$name} installs with no download limit");
            }
        }

        $this->assertGreaterThan(5, $found, 'the walk found almost no containerised installs');
    }

    /**
     * 🛑 Composer is one exact version in every job, the one the images carry:
     * `composer:v2` ran whatever Composer was newest that day, with no diff to
     * read (RM-776, B45-9).
     */
    public function test_every_job_runs_the_composer_the_images_carry(): void
    {
        $dockerfile = (string) file_get_contents(self::WORKFLOWS.'/../../deploy/Dockerfile');
        if (preg_match('/This digest is Composer (\d+\.\d+\.\d+)/', $dockerfile, $image) !== 1) {
            $this->fail('the Dockerfile does not say which Composer its digest is');
        }

        $named = 0;

        foreach (self::workflows() as $name => $source) {
            preg_match_all('/tools:\s*composer:(\S+)/', $source, $tools);

            foreach ($tools[1] as $version) {
                $named++;
                $this->assertSame($image[1], $version, "{$name} runs Composer {$version}, the images {$image[1]}");
            }
        }

        $this->assertGreaterThan(5, $named);
    }

    /** @return array<string, string> */
    private static function workflows(): array
    {
        // `.yaml` too: GitHub runs both, and a `.yaml` workflow escaped every check here (RM-761, B52-5).
        $files = [...glob(self::WORKFLOWS.'/*.yml') ?: [], ...glob(self::WORKFLOWS.'/*.yaml') ?: []];
        $sources = [];

        foreach ($files as $file) {
            $sources[basename($file)] = (string) file_get_contents($file);
        }

        return $sources;
    }

    /** @return array<string, array{jobs: array<string, array<string, mixed>>, env?: array<string, mixed>}> */
    private static function parsed(): array
    {
        $parsed = [];

        foreach (self::workflows() as $name => $source) {
            /** @var array{jobs: array<string, array<string, mixed>>, env?: array<string, mixed>} $workflow */
            $workflow = Yaml::parse($source);
            $parsed[$name] = $workflow;
        }

        return $parsed;
    }
}
