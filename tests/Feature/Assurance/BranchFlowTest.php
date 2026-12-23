<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Assurance;

use Illuminate\Process\Factory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * 🛑 Gitflow, held by a check every pull request passes (RM-374; SPEC 15.6,
 * as amended).
 *
 * A ruleset protects a branch but cannot say where a pull request into it
 * may come from. `branch-flow.yml` does, and this runs its step as the runner
 * runs it, over each way in and a sample of the ways that must be refused.
 * The release gate runs only on pull requests into `main`, so a feature aimed
 * at `main` must fail here rather than reach a gate built for a release.
 */
final class BranchFlowTest extends TestCase
{
    private const string WORKFLOW = __DIR__.'/../../../.github/workflows/branch-flow.yml';

    private const string STEP = 'The pull request goes where Gitflow sends it';

    /** @return array<string, array{0: string, 1: string}> */
    public static function allowed(): array
    {
        return [
            'a release into main' => ['main', 'release/1.4.0'],
            'a feature into development' => ['development', 'feature/gitflow-ci'],
            'a project into development' => ['development', 'project/search-v2'],
            'a bugfix into development' => ['development', 'bugfix/RM-343.dns_records'],
            'a finished release back into development' => ['development', 'release/1.4.0'],
            'main back into development' => ['development', 'main'],
            'Dependabot into development' => ['development', 'dependabot/npm_and_yarn/jsdom-31.2.0'],
            'a bugfix into a release' => ['release/1.4.0', 'bugfix/restore-drill'],
            'a feature into a project' => ['project/search-v2', 'feature/index-schema'],
            'development into a project, to keep it up to date' => ['project/search-v2', 'development'],
        ];
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function refused(): array
    {
        return [
            'development straight into main' => ['main', 'development'],
            'a feature straight into main' => ['main', 'feature/gitflow-ci'],
            'a bugfix straight into main' => ['main', 'bugfix/restore-drill'],
            'Dependabot straight into main' => ['main', 'dependabot/composer/xmlseclibs-5.0.0'],
            'a release with no version into main' => ['main', 'release/next'],
            'a release with a short version into main' => ['main', 'release/1.4'],
            'a pre-release into main' => ['main', 'release/1.4.0-rc.1'],
            'an unnamed branch into development' => ['development', 'demo/red-gate'],
            'a hotfix branch into development' => ['development', 'hotfix/1.4.1'],
            'an empty feature name' => ['development', 'feature/'],
            'a nested feature name' => ['development', 'feature/a/b'],
            'a release with no version into development' => ['development', 'release/next'],
            'a feature into a release' => ['release/1.4.0', 'feature/late-idea'],
            'development into a release' => ['release/1.4.0', 'development'],
            'a bugfix into a release with no version' => ['release/next', 'bugfix/restore-drill'],
            'a bugfix into a project' => ['project/search-v2', 'bugfix/restore-drill'],
            'main into a project' => ['project/search-v2', 'main'],
            'anything into a feature branch' => ['feature/gitflow-ci', 'feature/stacked'],
            'anything into a bugfix branch' => ['bugfix/restore-drill', 'feature/gitflow-ci'],
            'anything into an unknown branch' => ['stable', 'feature/gitflow-ci'],
        ];
    }

    #[DataProvider('allowed')]
    public function test_each_way_in_is_allowed(string $base, string $head): void
    {
        [$exit, $output] = self::check($base, $head);

        $this->assertSame(0, $exit, "{$head} into {$base} was refused: {$output}");
        $this->assertStringNotContainsString('::error::', $output);
    }

    #[DataProvider('refused')]
    public function test_every_other_way_in_is_refused_and_says_why(string $base, string $head): void
    {
        [$exit, $output] = self::check($base, $head);

        $this->assertSame(1, $exit, "{$head} into {$base} was allowed: {$output}");
        $this->assertStringStartsWith('::error::', $output, 'a refusal is not an annotation, so nobody reading the pull request sees why');
        $this->assertStringContainsString('CONTRIBUTING.md', $output, 'a refusal does not say where the rules are');
    }

    /**
     * 🛑 From a fork, a branch's name proves nothing: only work branches
     * count, into what takes them, and a dependabot/ branch must be
     * Dependabot's (RM-776, B45-7).
     */
    public function test_a_forks_branch_is_judged_as_a_fork_and_dependabot_must_be_dependabot(): void
    {
        $fork = 'someone/DocUp';

        $this->assertSame(0, self::check('development', 'feature/idea', $fork)[0], 'a fork\'s feature into development');
        $this->assertSame(0, self::check('development', 'bugfix/typo', $fork)[0], 'a fork\'s bugfix into development');
        $this->assertSame(0, self::check('release/1.4.0', 'bugfix/typo', $fork)[0], 'a fork\'s bugfix into a release');

        foreach ([
            'a fork\'s release into main' => ['main', 'release/9.9.9'],
            'a fork\'s main into development' => ['development', 'main'],
            'a fork\'s release into development' => ['development', 'release/9.9.9'],
            'a fork\'s dependabot branch' => ['development', 'dependabot/npm_and_yarn/x-1.0.0'],
            'a fork\'s development into a project' => ['project/search-v2', 'development'],
        ] as $case => [$base, $head]) {
            $this->assertSame(1, self::check($base, $head, $fork)[0], $case);
        }

        [$exit, $output] = self::check('development', 'dependabot/npm_and_yarn/x-1.0.0', author: 'someone');
        $this->assertSame(1, $exit, 'a dependabot/ branch opened by a person');
        $this->assertStringContainsString('only Dependabot', $output);
    }

    /**
     * A name is the pull request's own text, so it is escaped before it is
     * printed: `%` first, as the sign-off check does. A git ref name cannot
     * hold `:`, so a name cannot start a workflow command of its own.
     */
    public function test_a_name_is_printed_escaped(): void
    {
        [$exit, $output] = self::check('development', 'feature/50%0Afree');

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('feature/50%250Afree', $output);
    }

    /**
     * 🛑 On every pull request, with no filter, so every ruleset can require
     * it, holding read access only and running no code from the pull request
     * but this step: there is no checkout. The names reach the script through
     * the environment and are never expanded into it (CI-09).
     */
    public function test_it_runs_on_every_pull_request_and_reads_nothing_it_is_given(): void
    {
        /** @var array<string, mixed> $workflow */
        $workflow = Yaml::parseFile(self::WORKFLOW);

        // `edited` is how a base change arrives (RM-776, B45-1).
        $this->assertSame(['pull_request' => ['types' => ['opened', 'synchronize', 'reopened', 'edited']]], $workflow['on'] ?? null);
        $this->assertSame(['contents' => 'read'], $workflow['permissions'] ?? null);

        /** @var array<string, array<string, mixed>> $jobs */
        $jobs = $workflow['jobs'] ?? [];
        $this->assertSame(['flow'], array_keys($jobs));
        $this->assertSame('branch flow', $jobs['flow']['name'] ?? null);

        foreach (['if', 'needs', 'continue-on-error', 'permissions'] as $key) {
            $this->assertArrayNotHasKey($key, $jobs['flow']);
        }

        /** @var list<array<string, mixed>> $steps */
        $steps = $jobs['flow']['steps'] ?? [];
        $this->assertCount(1, $steps, 'the check runs something besides its rule, such as the pull request\'s own code');

        $step = $steps[0];
        $this->assertSame(self::STEP, $step['name'] ?? null);
        $this->assertSame([
            'BASE' => '${{ github.base_ref }}',
            'HEAD' => '${{ github.head_ref }}',
            'HEAD_REPO' => '${{ github.event.pull_request.head.repo.full_name }}',
            'REPO' => '${{ github.repository }}',
            'AUTHOR' => '${{ github.event.pull_request.user.login }}',
        ], $step['env'] ?? null);
        $this->assertStringNotContainsString('${{', (string) ($step['run'] ?? ''));
        $this->assertStringStartsWith('set -euo pipefail', (string) ($step['run'] ?? ''));
    }

    /**
     * The step, run by bash as the runner runs it.
     *
     * @return array{0: int, 1: string} the exit code, and what it printed
     */
    private static function check(string $base, string $head, string $headRepo = 'DocUpHQ/DocUp', string $author = 'dependabot[bot]'): array
    {
        /** @var array{jobs: array{flow: array{steps: list<array{run: string}>}}} $workflow */
        $workflow = Yaml::parseFile(self::WORKFLOW);

        $result = (new Factory)
            ->env(['BASE' => $base, 'HEAD' => $head, 'HEAD_REPO' => $headRepo, 'REPO' => 'DocUpHQ/DocUp', 'AUTHOR' => $author])
            ->run(['bash', '-c', $workflow['jobs']['flow']['steps'][0]['run']]);

        return [(int) $result->exitCode(), trim($result->output().$result->errorOutput())];
    }
}
