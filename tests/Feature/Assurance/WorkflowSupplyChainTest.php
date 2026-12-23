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
