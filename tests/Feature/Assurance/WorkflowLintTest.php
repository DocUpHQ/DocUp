<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Assurance;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * 🛑 §9.3.6 (CI-12): workflows, Dockerfiles and new
 * dependencies are linted on every pull request, and a finding fails it.
 *
 * Before CI-12 the workflows and Dockerfiles were looked at only by the
 * weekly scanners (CodeQL's `actions` analysis, Semgrep's rules, and Trivy's
 * misconfiguration scan, which does not fail the run), after a change had
 * merged. The lock-file audit runs on a pull request only when a lock file
 * changes, so it cannot be a required check, and nothing looked at the
 * actions a workflow adds. These assertions keep the four checks in
 * workflow-lint.yml running, blocking, and unable to be switched off from
 * inside the repository: no `paths:` filter, no exit code thrown away, no
 * configuration file or inline comment obeyed.
 */
final class WorkflowLintTest extends TestCase
{
    private const string ROOT = __DIR__.'/../../..';

    private const string WORKFLOW = self::ROOT.'/.github/workflows/workflow-lint.yml';

    private const array JOBS = ['actionlint', 'zizmor', 'hadolint', 'dependency-review'];

    /**
     * 🛑 Every pull request, with no `paths:` filter. A check from a workflow
     * that a filter skipped stays pending, so it could never be required.
     */
    public function test_it_runs_on_every_pull_request(): void
    {
        /** @var array<string, mixed> $on */
        $on = self::workflow()['on'];

        $this->assertArrayHasKey('pull_request', $on, 'pull requests are not linted');
        $this->assertArrayNotHasKey('pull_request_target', $on, 'linting untrusted code must not run with the base branch\'s token');

        /** @var array<string, mixed>|null $pullRequest */
        $pullRequest = $on['pull_request'];

        foreach (['paths', 'paths-ignore'] as $filter) {
            $this->assertArrayNotHasKey($filter, $pullRequest ?? [], "a `{$filter}:` filter means the check cannot be required");
        }
    }

    /**
     * 🛑 All four checks run on every pull request, finish quickly, and pass
     * the tool's exit status through. A finding cannot become a pass.
     */
    public function test_no_check_can_pass_with_a_finding(): void
    {
        foreach (self::JOBS as $id) {
            $job = self::job($id);

            $this->assertArrayNotHasKey('if', $job, "{$id}: a condition can skip the check");
            $this->assertArrayNotHasKey('continue-on-error', $job, "{$id}: continue-on-error turns a finding into a pass");
            $this->assertIsInt($job['timeout-minutes'] ?? null, "{$id}: has no timeout");
            $this->assertLessThanOrEqual(10, $job['timeout-minutes'], "{$id}: is meant to take seconds");

            foreach (self::steps($job) as $step) {
                $this->assertArrayNotHasKey('continue-on-error', $step, "{$id}: continue-on-error on a step turns a finding into a pass");
            }

            $script = self::script($job);

            $this->assertStringNotContainsString('|| true', $script, "{$id}: the tool's exit status is thrown away");

            if ($id !== 'dependency-review') {
                $this->assertStringContainsString('|| status=$?', $script);
                $this->assertStringContainsString('exit "$status"', $script, "{$id}: the tool's exit status is not the step's");
                $this->assertStringContainsString('echo "::stop-commands::${token}"', $script, "{$id}: the pull request's own text is printed with workflow commands on (CI-17)");
            }
        }
    }

    /** 🛑 Each linter is its release image, pinned by digest. */
    public function test_each_linter_is_its_release_image_pinned_by_digest(): void
    {
        $images = [
            'actionlint' => '#rhysd/actionlint:\d+\.\d+\.\d+@sha256:[0-9a-f]{64}#',
            'zizmor' => '#ghcr\.io/zizmorcore/zizmor:\d+\.\d+\.\d+@sha256:[0-9a-f]{64}#',
            'hadolint' => '#ghcr\.io/hadolint/hadolint:v\d+\.\d+\.\d+@sha256:[0-9a-f]{64}#',
        ];

        foreach ($images as $id => $pattern) {
            $this->assertMatchesRegularExpression($pattern, self::script(self::job($id)), "{$id}: the image is not pinned by digest, so what runs can change under the same name");
        }

        $this->assertStringContainsString('docker run --rm --network none', self::script(self::job('actionlint')), 'actionlint needs no network and gets none');
        $this->assertStringContainsString('docker run --rm --network none', self::script(self::job('hadolint')), 'hadolint needs no network and gets none');
    }

    /**
     * 🛑 zizmor reports medium and above, reads no configuration, obeys no
     * ignore comment, fails on a workflow it cannot parse, and keeps its exit
     * codes. Its online audits get the job's read-only token.
     */
    public function test_zizmor_reports_medium_and_above_and_can_suppress_nothing(): void
    {
        $job = self::job('zizmor');
        $command = self::dockerCommand(self::script($job));

        foreach (['--min-severity=medium', '--no-config', '--no-ignores', '--strict-collection', '-e GH_TOKEN'] as $flag) {
            $this->assertStringContainsString($flag, $command);
        }

        foreach (['--no-exit-codes', '--format=sarif', '--format sarif', '--min-confidence', '--offline', '--no-online-audits', '--persona', '--config'] as $flag) {
            $this->assertStringNotContainsString($flag, $command, "zizmor: `{$flag}` reports or fails on less than it should");
        }

        /** @var array{env: array<string, string>} $step */
        $step = self::stepRunning($job, 'zizmor');

        $this->assertSame('${{ github.token }}', $step['env']['GH_TOKEN'], 'zizmor needs a token for the audits that check a pinned SHA belongs to its action');
    }

    /**
     * 🛑 hadolint lints every tracked Dockerfile, found rather than listed, at
     * its default threshold, obeys no `# hadolint ignore=` comment, and
     * switches off only the three rules SPEC §19 accepts (decision 47), plus
     * one exception: one named rule, for one file, until a date no more than
     * 90 days ahead (decision 48).
     */
    public function test_hadolint_lints_every_dockerfile_and_obeys_no_pragma(): void
    {
        $script = self::script(self::job('hadolint'));
        $commands = self::dockerCommands($script);

        $this->assertStringContainsString("git ls-files -z -- '*Dockerfile' '*Dockerfile.*' '*.dockerfile'", $script, 'a Dockerfile not in the list is never linted');
        $this->assertStringContainsString('if [ "${#files[@]}" -eq 0 ]; then', $script, 'a lint of no files passes');
        $this->assertCount(2, $commands, 'hadolint runs other than the main lint and the one exception');
        [$main, $exception] = $commands;

        // Every file found is linted by the main run, except the one the
        // exception names, and that one only while the exception is live.
        $this->assertStringContainsString('"${lint[@]/#//repo/}"', $main, 'the Dockerfiles found are not the ones linted');
        $this->assertStringContainsString('for file in "${files[@]}"; do'."\n".'[ "$file" = "$excepted" ] || lint+=("$file")', self::unindented($script), 'the main lint drops a file other than the excepted one');
        $this->assertStringContainsString('if [ -n "$excepted" ]; then', $script, 'the excepted file is not linted at all');
        $this->assertStringContainsString('"/repo/${excepted}"', $exception, 'the exception lints a file other than the one it names');

        // 🛑 SPEC §19: three rules are accepted everywhere, and
        // only these. Accepting a fourth is a change to the gate, so it fails
        // here until the decision and this list change with it.
        $this->assertSame(['DL3008', 'DL3018', 'DL3059'], self::ignored($main), 'hadolint: the rules switched off are not the three SPEC §19 accepts');

        // 🛑 Decision 48: the runner's root user, DL3002, and nothing else.
        $this->assertSame(1, preg_match('/^\s*excepted=(\S+)$/m', $script, $file), 'the exception names no file');
        $this->assertSame('deploy/Dockerfile', $file[1] ?? null, 'the exception names a file decision 48 does not');
        $this->assertSame(['DL3002', 'DL3008', 'DL3018', 'DL3059'], self::ignored($exception), 'hadolint: the exception switches off more than DL3002');

        // 🛑 It is the runner's alone. hadolint takes an exception for a file
        // and not for a stage, so the rule is held here for the other stages.
        $rooted = [];

        foreach (preg_split('/^(?=FROM )/m', (string) file_get_contents(self::ROOT.'/deploy/Dockerfile')) ?: [] as $stage) {
            if (preg_match('/^FROM \S+ AS (\S+)$/m', $stage, $name) === 1 && preg_match('/^USER\s+(0|root)\b/mi', $stage) === 1) {
                $rooted[] = $name[1];
            }
        }

        $this->assertSame(['runner'], $rooted, 'deploy/Dockerfile: a stage other than the runner names root, or the exception has nothing left to except');

        // The date it lapses: at most 90 days ahead, like an acceptance in
        // .trivyignore.yaml, so keeping it means writing a new date.
        $this->assertSame(1, preg_match('/if \[ "\$\(date -u \+%Y%m%d\)" -ge (\d{8}) \]; then\n\s*excepted=\n\s*fi/', $script, $until), 'the exception has no date on which it lapses');
        $lapses = \DateTimeImmutable::createFromFormat('!Ymd', $until[1] ?? '', new \DateTimeZone('UTC'));
        $this->assertNotFalse($lapses);
        $this->assertLessThanOrEqual(90, (new \DateTimeImmutable('today', new \DateTimeZone('UTC')))->diff($lapses)->days, 'the exception lapses more than 90 days from now');

        // `--style RULE` demotes a rule below the `info` threshold, which
        // passes it as surely as `--ignore`, and hadolint reads its whole
        // configuration from HADOLINT_* variables too.
        foreach ($commands as $command) {
            $this->assertStringContainsString('--disable-ignore-pragma', $command);

            foreach (['--no-fail', '--failure-threshold', ' -t ', '--config', ' -c ', '-w ', '--style', 'HADOLINT_'] as $flag) {
                $this->assertStringNotContainsString($flag, $command, "hadolint: `{$flag}` lets a finding pass, or reads a configuration from the pull request");
            }
        }
    }

    /** 🛑 actionlint ignores nothing. */
    public function test_actionlint_ignores_nothing(): void
    {
        $command = self::dockerCommand(self::script(self::job('actionlint')));

        $this->assertDoesNotMatchRegularExpression('/\s-(?:ignore|config-file)[\s=]/', $command, 'actionlint: a finding is ignored, or a configuration is read from the pull request');
    }

    /**
     * 🛑 No linter configuration exists in the repository. actionlint would
     * obey one, and zizmor and hadolint are run so that they would not.
     * Accepting a finding is a change to workflow-lint.yml.
     */
    public function test_no_linter_configuration_exists(): void
    {
        foreach (['.github/actionlint.yaml', '.github/actionlint.yml', 'zizmor.yml', 'zizmor.yaml', '.github/zizmor.yml', '.github/zizmor.yaml', '.hadolint.yaml', '.hadolint.yml'] as $path) {
            $this->assertFileDoesNotExist(self::ROOT.'/'.$path, "{$path} can switch a finding off without touching the workflow");
        }
    }

    /**
     * 🛑 Dependency review fails on an advisory of any severity, in every
     * scope. Development dependencies build what ships and run in CI.
     */
    public function test_dependency_review_fails_on_any_advisory_in_any_scope(): void
    {
        $step = self::stepUsing(self::job('dependency-review'), 'actions/dependency-review-action@');

        /** @var array<string, mixed> $with */
        $with = $step['with'] ?? [];

        $this->assertSame('low', $with['fail-on-severity'] ?? null, 'an advisory below the threshold merges');

        $scopes = array_map(trim(...), explode(',', is_string($with['fail-on-scopes'] ?? null) ? $with['fail-on-scopes'] : ''));

        foreach (['runtime', 'development', 'unknown'] as $scope) {
            $this->assertContains($scope, $scopes, "a vulnerable {$scope} dependency merges");
        }

        foreach (['warn-only', 'allow-ghsas', 'vulnerability-check'] as $escape) {
            $this->assertArrayNotHasKey($escape, $with, "`{$escape}` lets an advisory through");
        }
    }

    /** @return array<string, mixed> */
    private static function workflow(): array
    {
        /** @var array<string, mixed> $workflow */
        $workflow = Yaml::parseFile(self::WORKFLOW);

        return $workflow;
    }

    /** @return array<string, mixed> */
    private static function job(string $id): array
    {
        /** @var array{jobs: array<string, array<string, mixed>>} $workflow */
        $workflow = self::workflow();

        self::assertArrayHasKey($id, $workflow['jobs'], "workflow-lint.yml has no `{$id}` job");

        return $workflow['jobs'][$id];
    }

    /**
     * @param  array<string, mixed>  $job
     * @return list<array<string, mixed>>
     */
    private static function steps(array $job): array
    {
        /** @var list<array<string, mixed>> $steps */
        $steps = $job['steps'] ?? [];

        return $steps;
    }

    /** @param  array<string, mixed>  $job */
    private static function script(array $job): string
    {
        return implode("\n", array_map(
            static fn (array $step): string => is_string($step['run'] ?? null) ? $step['run'] : '',
            self::steps($job),
        ));
    }

    /** The `docker run` command line in a script, up to where its status is taken. */
    /**
     * Every `docker run … || status=$?` in a script, in order.
     *
     * @return list<string>
     */
    private static function dockerCommands(string $script): array
    {
        preg_match_all('/docker run.*?\|\| status=\$\?/s', $script, $matches);

        return $matches[0];
    }

    /**
     * The rules a hadolint command switches off, sorted.
     *
     * @return list<string>
     */
    private static function ignored(string $command): array
    {
        preg_match_all('/--ignore[\s=]+(\S+)/', $command, $ignored);
        $rules = $ignored[1];
        sort($rules);

        return $rules;
    }

    /** A script with each line's indentation removed, to match lines whatever their nesting. */
    private static function unindented(string $script): string
    {
        return (string) preg_replace('/^[ \t]+/m', '', $script);
    }

    private static function dockerCommand(string $script): string
    {
        $start = strpos($script, 'docker run');
        self::assertNotFalse($start, 'no linter is run');

        $end = strpos($script, '|| status=$?', $start);
        self::assertNotFalse($end, "the linter's exit status is not kept");

        return substr($script, $start, $end - $start);
    }

    /**
     * @param  array<string, mixed>  $job
     * @return array<string, mixed> the step whose script mentions $tool
     */
    private static function stepRunning(array $job, string $tool): array
    {
        foreach (self::steps($job) as $step) {
            if (is_string($step['run'] ?? null) && str_contains($step['run'], $tool)) {
                return $step;
            }
        }

        self::fail("no step runs {$tool}");
    }

    /**
     * @param  array<string, mixed>  $job
     * @return array<string, mixed> the step that uses an action starting with $prefix
     */
    private static function stepUsing(array $job, string $prefix): array
    {
        foreach (self::steps($job) as $step) {
            if (is_string($step['uses'] ?? null) && str_starts_with($step['uses'], $prefix)) {
                return $step;
            }
        }

        self::fail("no step uses {$prefix}");
    }
}
