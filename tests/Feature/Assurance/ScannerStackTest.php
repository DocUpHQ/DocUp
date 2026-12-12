<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Assurance;

use Illuminate\Process\Factory;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * The release-gate scanner stack (§9.4, §9.3.6, §18.28, §17 Phase 37).
 *
 * 🛑 **This file exists because §9.4's scanner list was wrong, and the way it
 * was wrong is the kind that produces a green tick meaning something other
 * than what a reader assumes.**
 *
 * §9.4 named CodeQL in the release-gate tier of a codebase that is almost all
 * PHP. **CodeQL does not support PHP** — GitHub's own documentation lists the
 * languages it analyses and says it does not support others, "including, but
 * not limited to, PHP, Scala". A `codeql` job in this repository that did not
 * say so would be a badge covering the front end while appearing to cover the
 * application. §18.28 records the failed assumption; this file is the tripwire
 * that stops it coming back, because the obvious "fix" — adding `php` to the
 * language matrix — is a line somebody will try, and it fails *here* rather
 * than silently producing an empty analysis.
 *
 * The rest of the assertions guard decisions that are committed configuration
 * rather than preference: that the stack runs per change only for what it
 * guards, that Scorecard never gates, and that every action is pinned to a
 * commit SHA.
 *
 * Since Phase 39 (CI-04) they also guard that the stack runs at all. Until
 * then nothing had ever started it, and the schedule GitHub disables after
 * sixty idle days would have stopped it without a word.
 */
final class ScannerStackTest extends TestCase
{
    private const string WORKFLOW = __DIR__.'/../../../.github/workflows/scanners.yml';

    private const string GATE = __DIR__.'/../../../.github/workflows/gate.yml';

    /** The repository the schedule watchdog is run against: any name will do. */
    private const string REPOSITORY = 'octo/docs';

    /**
     * 🛑 §18.28: the CodeQL matrix names no PHP, and never will.
     *
     * Asserted two ways, because the two failure modes are different. A
     * `php` entry in the matrix would produce an empty analysis that looks
     * like a pass; a missing explanatory comment would leave the next reader
     * to assume the job covers the application and add PHP in good faith.
     */
    public function test_the_codeql_matrix_names_no_php(): void
    {
        /** @var array{jobs: array<string, array<string, mixed>>} $workflow */
        $workflow = Yaml::parseFile(self::WORKFLOW);

        /** @var array{strategy: array{matrix: array{language: list<string>}}} $codeql */
        $codeql = $workflow['jobs']['codeql'];

        $languages = $codeql['strategy']['matrix']['language'];

        $this->assertSame(
            ['javascript-typescript', 'actions'],
            $languages,
            'the CodeQL language matrix changed. CodeQL does not support PHP (§18.28) - adding it '
            .'produces an empty analysis that reads as a pass, which is worse than no analysis '
            .'because it is believed',
        );

        foreach ($languages as $language) {
            $this->assertStringNotContainsStringIgnoringCase('php', $language);
        }

        // And the reason is in the file, where somebody editing the matrix reads it.
        $source = (string) file_get_contents(self::WORKFLOW);

        $this->assertStringContainsString('CodeQL DOES NOT SUPPORT PHP', $source);
        $this->assertStringContainsString('SPEC 18', $source);
    }

    /**
     * 🛑 The whole stack specified by §9.4 is present, including the two that
     * cover what CodeQL cannot, and the job that keeps its schedule alive.
     *
     * The exact set is asserted rather than a subset: a job silently dropped
     * during a tidy-up is exactly the sort of change that passes review, and
     * the release gate would then be quieter rather than failing.
     */
    public function test_every_specified_scanner_has_a_job(): void
    {
        /** @var array{jobs: array<string, mixed>} $workflow */
        $workflow = Yaml::parseFile(self::WORKFLOW);

        $expected = [
            'codeql' => 'the front end and the workflows',
            'semgrep' => 'the pattern-based PHP coverage',
            'psalm-taint' => 'the only whole-program PHP data-flow analysis',
            'trivy-repository' => 'dependencies, configuration and secrets',
            'trivy-images' => 'both shipped images',
            'scorecard' => 'the tracked supply-chain trend',
            'schedule-watch' => 'the warning before GitHub disables the schedule (CI-04)',
            'notify' => 'the issue a failure nobody is watching opens (CI-05)',
        ];

        foreach ($expected as $job => $what) {
            $this->assertArrayHasKey(
                $job,
                $workflow['jobs'],
                'the `'.$job.'` job is gone, and with it '.$what.' (§9.4)',
            );
        }

        $this->assertEqualsCanonicalizing(array_keys($expected), array_keys($workflow['jobs']));
    }

    /**
     * 🛑 The stack runs per change only for what it guards (§9.4; Phase 39,
     * CI-04).
     *
     * §9.4 keeps it off the per-change path, and the reason stands: a
     * twenty-minute whole-program taint analysis on every commit is one
     * developers learn to ignore, and an ignored scanner's green tick is
     * believed. But until Phase 39 that meant no pull request ran it at all,
     * so none of its jobs had ever executed and a broken scanner, a stale
     * baseline or a vulnerable base image reached `main` unproven.
     *
     * So a pull request runs it when it changes the stack's own configuration
     * or a supply-chain input only this stack reads, and no other pull request
     * does. Application code stays off the list. The file also says that a
     * path-filtered workflow can never be a required check, because the next
     * person to want one would otherwise find out from a merge that waits
     * forever.
     */
    public function test_the_stack_runs_per_change_only_for_what_it_guards(): void
    {
        /** @var array{on: array<string, mixed>} $workflow */
        $workflow = Yaml::parseFile(self::WORKFLOW);

        /*
         * `on` stays the string key here. YAML 1.1 would read a bare `on` as
         * the boolean true, and some parsers do, but Symfony's does not apply
         * that coercion to keys - checked against this file rather than
         * assumed, because a defensive fallback for a case that cannot happen
         * is dead code that hides a real miss.
         */
        $triggers = $workflow['on'];

        $this->assertNotSame([], $triggers, 'the workflow has no triggers at all');

        $this->assertArrayHasKey('schedule', $triggers);
        $this->assertArrayHasKey('workflow_dispatch', $triggers);

        /*
         * A `push` trigger is permitted for TAGS only. A branch push trigger
         * would make this the per-change stack §9.4 says it must not be.
         */
        if (array_key_exists('push', $triggers)) {
            /** @var array{tags?: list<string>, branches?: list<string>} $push */
            $push = $triggers['push'];

            $this->assertArrayNotHasKey(
                'branches',
                $push,
                'the scanner stack now runs on a branch push, which makes it the per-change '
                .'stack §9.4 says it must not be',
            );

            $this->assertSame(['v*'], $push['tags'] ?? null);
        }

        $this->assertArrayHasKey(
            'pull_request',
            $triggers,
            'no pull request runs the scanner stack, so a change to a scanner, a baseline or a base '
            .'image reaches main without the stack ever having run on it (CI-04)',
        );

        /** @var array{paths?: list<string>, paths-ignore?: list<string>} $pullRequest */
        $pullRequest = (array) $triggers['pull_request'];

        $paths = $pullRequest['paths'] ?? [];

        $this->assertNotSame([], $paths, 'the pull request trigger has no path filter, so every pull request runs the whole stack (§9.4)');
        $this->assertArrayNotHasKey('paths-ignore', $pullRequest, 'a paths-ignore list admits every path nobody thought to exclude');

        foreach ([
            '.github/workflows/**',
            '.trivyignore.yaml',
            'composer.lock',
            'deploy/**',
            'package-lock.json',
            'psalm-baseline.xml',
            'psalm.xml',
        ] as $guarded) {
            $this->assertContains($guarded, $paths, '`'.$guarded.'` is read by the stack and nothing else, and a change to it no longer runs the stack');
        }

        foreach ($paths as $path) {
            $this->assertDoesNotMatchRegularExpression(
                '#^(\*|app/|bootstrap/|config/|database/|lang/|public/|resources/|routes/|tests/)#',
                $path,
                '`'.$path.'` puts application code on the per-change path, which §9.4 keeps the '
                .'whole-program analyses off',
            );
        }

        $source = (string) file_get_contents(self::WORKFLOW);

        $this->assertStringContainsString(
            'A path-filtered workflow can never be a REQUIRED status check',
            $source,
            'the trigger no longer says why none of these jobs can be made a required check',
        );
    }

    /**
     * A newer push to a pull request cancels that pull request's older run,
     * and nothing else is ever cancelled.
     *
     * Until Phase 39 every run cancelled its predecessor on the same ref, so a
     * manual run on `main` would have cancelled the scheduled run beside it,
     * and a cancelled scan fails nothing and reports nothing.
     */
    public function test_only_a_superseded_pull_request_run_is_cancelled(): void
    {
        /** @var array{concurrency: array{cancel-in-progress?: mixed}} $workflow */
        $workflow = Yaml::parseFile(self::WORKFLOW);

        $this->assertSame(
            "\${{ github.event_name == 'pull_request' }}",
            $workflow['concurrency']['cancel-in-progress'] ?? null,
            'a scheduled, tagged or manual scan can be cancelled by another run on its ref',
        );
    }

    /**
     * The Semgrep job runs JavaScript actions inside an Alpine container,
     * which the Actions runner supports on x64 only.
     *
     * The runner switches to its musl build of Node for an Alpine job
     * container on x64 and refuses outright on arm64. The workflow comment
     * says so; this holds the label it depends on, because "move the scanners
     * to the cheaper arm runners" is a plausible tidy-up that would break the
     * job before it scanned anything.
     */
    public function test_the_semgrep_container_runs_on_an_x64_runner(): void
    {
        /** @var array{jobs: array{semgrep: array{runs-on: string, container?: array{image?: string}}}} $workflow */
        $workflow = Yaml::parseFile(self::WORKFLOW);

        $semgrep = $workflow['jobs']['semgrep'];

        $this->assertArrayHasKey('container', $semgrep);
        $this->assertSame(
            'ubuntu-latest',
            $semgrep['runs-on'],
            'the Semgrep job left the x64 runner; JavaScript actions do not run in an Alpine container on arm64',
        );
    }

    /**
     * Every SARIF scan reports the severities it names, and no others.
     *
     * trivy-action unsets `TRIVY_SEVERITY` for SARIF output unless
     * `limit-severities-for-sarif` is true (its `entrypoint.sh`, v0.36.0), so
     * before Phase 39 the `severity:` lines on the SARIF steps did nothing and
     * every LOW and UNKNOWN reached the security tab.
     */
    public function test_every_sarif_scan_reports_the_severities_it_names(): void
    {
        $checked = 0;

        foreach (self::steps() as $where => $step) {
            if (! str_starts_with((string) ($step['uses'] ?? ''), 'aquasecurity/trivy-action@')) {
                continue;
            }

            /** @var array<string, mixed> $with */
            $with = (array) ($step['with'] ?? []);

            if (($with['format'] ?? null) !== 'sarif' || ! isset($with['severity'])) {
                continue;
            }

            $checked++;

            $this->assertTrue(
                $with['limit-severities-for-sarif'] ?? false,
                $where.' names a severity the action ignores for SARIF output',
            );
        }

        $this->assertGreaterThanOrEqual(2, $checked, 'the walk found no SARIF scans, so it is reading the wrong steps');
    }

    /**
     * 🛑 No `${{ }}` expression is expanded into a script.
     *
     * The rule `release.yml` follows since Phase 39 (CI-09): a value reaches
     * a shell through `env:`, where it is data, never by expansion into the
     * script, where it is code. The values in this file are its own today;
     * the rule exists so that stays harmless when one of them is not.
     */
    public function test_no_expression_is_expanded_into_a_script(): void
    {
        $scripts = 0;

        foreach (self::steps() as $where => $step) {
            if (! isset($step['run'])) {
                continue;
            }

            $scripts++;

            $this->assertStringNotContainsString(
                '${{',
                (string) $step['run'],
                $where.' expands an expression into its script; pass it through `env:`',
            );
        }

        $this->assertGreaterThan(3, $scripts, 'the walk found almost no scripts, so it is reading the wrong steps');
    }

    /**
     * The taint analysis has what it needs to finish (CI-04).
     *
     * Its install step carries Composer's token, for the rate limit that
     * failed four consecutive gate runs in Phase 26a. And nothing caps its
     * memory: Psalm lifts `memory_limit` to unlimited unless told
     * `--use-ini-defaults`, and measured on this codebase it peaks near 1 GB
     * on a 16 GB runner, so a cap could only fail a run that would finish.
     */
    public function test_the_taint_analysis_has_what_it_needs_to_finish(): void
    {
        $install = [];
        $analyse = '';

        foreach (self::steps('psalm-taint') as $step) {
            $run = (string) ($step['run'] ?? '');

            if (str_contains($run, 'composer install')) {
                $install = $step;
            }

            if (str_contains($run, '--taint-analysis')) {
                $analyse = $run;
            }
        }

        $this->assertNotSame([], $install, 'the taint job installs no dependencies');
        $this->assertNotSame('', $analyse, 'the taint job runs no taint analysis');

        $this->assertArrayHasKey(
            'COMPOSER_AUTH',
            (array) ($install['env'] ?? []),
            "the taint job installs without Composer's token, which is how Phase 26a's runs failed",
        );

        $this->assertStringNotContainsString('--use-ini-defaults', $analyse, "Psalm is held to php.ini's memory limit");
        $this->assertStringNotContainsString('--memory-limit', $analyse, "Psalm's memory is capped below what the runner has");
    }

    /**
     * 🛑 The schedule cannot lapse unseen (CI-04).
     *
     * GitHub disables a public repository's scheduled workflows after sixty
     * days without activity, and a disabled schedule fails nothing. The
     * watchdog runs inside that schedule, holds `issues: write` and nothing
     * more, and runs no third-party code: it is a script and the `gh` already
     * on the runner.
     */
    public function test_the_schedule_watchdog_is_scheduled_and_least_privilege(): void
    {
        /** @var array{jobs: array{schedule-watch: array{if?: string, permissions?: array<string, string>, steps: list<array<string, mixed>>}}} $workflow */
        $workflow = Yaml::parseFile(self::WORKFLOW);

        $watch = $workflow['jobs']['schedule-watch'];

        $this->assertSame(
            "github.event_name == 'schedule' || github.event_name == 'workflow_dispatch'",
            $watch['if'] ?? null,
            'the watchdog runs where nobody is relying on the schedule, or does not run on it',
        );

        $this->assertSame(['contents' => 'read', 'issues' => 'write'], $watch['permissions'] ?? null);

        foreach ($watch['steps'] as $step) {
            $this->assertArrayNotHasKey('uses', $step, 'the watchdog runs an action; it needs only a script');
        }
    }

    /** A default branch with recent commits raises nothing. */
    public function test_an_active_default_branch_raises_nothing(): void
    {
        [$exit, $output, $calls] = $this->runScheduleWatch(days: 10, openIssue: '');

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('is 10 days old', $output);
        $this->assertStringNotContainsString('issue', $calls, 'an active repository was warned about');
    }

    /**
     * 🛑 Forty-five quiet days open an issue, two weekly runs before the
     * sixty-day cutoff.
     */
    public function test_a_quiet_default_branch_opens_an_issue_before_the_cutoff(): void
    {
        [$exit, $output, $calls] = $this->runScheduleWatch(days: 45, openIssue: '');

        $this->assertSame(0, $exit, $output);
        $this->assertMatchesRegularExpression(
            '#^issue create --repo '.preg_quote(self::REPOSITORY, '#').' .*--label scanners-schedule .*for 45 days#m',
            $calls,
            'forty-five quiet days opened no labelled issue',
        );
    }

    /** A later warning comments on the open issue rather than opening another. */
    public function test_a_second_warning_comments_on_the_open_issue(): void
    {
        [$exit, $output, $calls] = $this->runScheduleWatch(days: 52, openIssue: '7');

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('issue comment 7 --repo '.self::REPOSITORY, $calls);
        $this->assertStringNotContainsString('issue create', $calls);
    }

    /**
     * 🛑 Scorecard is tracked, never gating (§9.3.6).
     *
     * The spec gives the reason: "a repository with no history cannot score".
     * Making it a gate would fail builds over a metric no single commit can
     * move, and the remedy somebody would reach for is deleting the job.
     */
    public function test_scorecard_is_tracked_and_never_gating(): void
    {
        /** @var array{jobs: array{scorecard: array<string, mixed>}} $workflow */
        $workflow = Yaml::parseFile(self::WORKFLOW);

        /** @var array{steps: list<array<string, mixed>>, permissions?: array<string, string>, if?: string} $scorecard */
        $scorecard = $workflow['jobs']['scorecard'];

        $source = (string) file_get_contents(self::WORKFLOW);

        $this->assertStringContainsString('TREND, NOT A GATE', $source);

        // It scores the repository's settings and history, which no pull
        // request changes, so a pull request does not run it (CI-04).
        $this->assertSame(
            "github.event_name != 'pull_request'",
            $scorecard['if'] ?? null,
            'Scorecard runs on pull requests, adding a check that says nothing about the change',
        );

        /*
         * 🛑 No signing identity while nothing is published (Phase 39, CI-16).
         * Scorecard needs `id-token: write` only to publish its result to the
         * OpenSSF API, and `publish_results` is false, so the permission was a
         * credential the job could mint and never used.
         */
        $this->assertArrayNotHasKey('id-token', $scorecard['permissions'] ?? [], 'Scorecard can mint an identity token it does not use');

        foreach ($scorecard['steps'] as $step) {
            /** @var array{with?: array<string, mixed>, run?: string} $step */
            $this->assertArrayNotHasKey(
                'continue-on-error',
                $step,
                'a Scorecard step carries `continue-on-error`, which implies it could otherwise '
                .'fail the job - it must not be able to',
            );

            if (isset($step['with']['publish_results'])) {
                $this->assertFalse(
                    $step['with']['publish_results'],
                    'Scorecard now publishes to the public OpenSSF API, which is a decision about '
                    ."the project's public posture and belongs to whoever runs the repository",
                );
            }
        }
    }

    /**
     * 🛑 §9.3.6: every action is pinned to a commit SHA.
     *
     * A tag is a moving pointer that whoever controls the action repository
     * can move, so `@v5` on an action with write access to the security
     * events of this repository is a supply-chain dependency on somebody
     * else's release discipline. Phase 37 asserted it here, on the scanner
     * workflow only; since Phase 39 WorkflowSupplyChainTest asserts it for
     * every workflow, and this stays as the scanner stack's own record.
     */
    public function test_every_action_in_the_scanner_stack_is_pinned_to_a_sha(): void
    {
        $source = (string) file_get_contents(self::WORKFLOW);

        preg_match_all('/uses:\s*(\S+)/', $source, $matches);

        $this->assertNotEmpty($matches[1], 'the workflow uses no actions, which cannot be right');

        foreach ($matches[1] as $uses) {
            $this->assertMatchesRegularExpression(
                '/@[0-9a-f]{40}$/',
                $uses,
                '`'.$uses.'` is not pinned to a 40-character commit SHA (§9.3.6). A tag is a '
                .'pointer somebody else can move, and these jobs hold `security-events: write`',
            );
        }

        // 🛑 And the comment naming the human-readable version is kept, because
        // a bare SHA is unreviewable: nobody can tell v3 from v2 by eye.
        $this->assertSame(
            count($matches[1]),
            preg_match_all('/uses:\s*\S+@[0-9a-f]{40}\s+#\s*\S+/', $source),
            'a pinned action has no trailing version comment, so the pin cannot be reviewed',
        );
    }

    /**
     * 🛑 Least privilege, and `security-events: write` only where it is used.
     *
     * §9.3.6 requires a least-privilege `GITHUB_TOKEN`. The workflow-level
     * default must be read-only, so a job added later without its own block
     * inherits nothing dangerous.
     */
    public function test_the_token_is_least_privilege_by_default(): void
    {
        /** @var array{permissions: array<string, string>, jobs: array<string, array<string, mixed>>} $workflow */
        $workflow = Yaml::parseFile(self::WORKFLOW);

        $this->assertSame(
            ['contents' => 'read'],
            $workflow['permissions'],
            'the workflow-level permissions are no longer read-only, so a job added without its '
            .'own block would inherit more than it needs (§9.3.6)',
        );

        foreach ($workflow['jobs'] as $name => $job) {
            /** @var array{permissions?: array<string, string>} $job */
            $this->assertArrayHasKey(
                'permissions',
                $job,
                'the `'.$name.'` job declares no permissions, so it inherits the workflow default '
                .'rather than stating what it needs',
            );

            $this->assertArrayNotHasKey(
                'write-all',
                $job['permissions'] ?? [],
            );

            $this->assertNotSame(
                'write',
                ($job['permissions'] ?? [])['contents'] ?? null,
                'the `'.$name.'` job can write repository contents; no scanner needs to',
            );
        }
    }

    /**
     * 🛑 A CRITICAL vulnerability in shipped bytes blocks a tag, whatever the
     * committed baseline accepts.
     *
     * Until Phase 39 this was the one place in the stack where a finding
     * failed the build. Since CI-05 every scanner gates against a baseline,
     * and this step is the one no acceptance can quiet: it passes no ignore
     * file and points Trivy's default one at /dev/null (ScannerGateTest holds
     * the rest of that). The ordering is deliberate too: the SARIF upload
     * happens FIRST, so a blocked release also says what blocked it. A job
     * that failed before uploading would block the tag and hide the reason.
     */
    public function test_a_critical_in_a_shipped_image_blocks_a_tag(): void
    {
        /** @var array{jobs: array{'trivy-images': array{steps: list<array<string, mixed>>}}} $workflow */
        $workflow = Yaml::parseFile(self::WORKFLOW);

        $steps = $workflow['jobs']['trivy-images']['steps'];

        $uploadIndex = null;
        $blockers = [];

        foreach ($steps as $index => $step) {
            /** @var array{uses?: string, with?: array<string, mixed>, env?: array<string, string>, if?: string} $step */
            if (str_contains((string) ($step['uses'] ?? ''), 'upload-sarif')) {
                $uploadIndex = $index;
            }

            if (str_contains((string) ($step['if'] ?? ''), 'refs/tags/v')) {
                $blockers[$index] = $step;
            }
        }

        $this->assertNotNull($uploadIndex, 'the image scan no longer uploads its findings');
        $this->assertCount(1, $blockers, 'a CRITICAL in shipped bytes no longer blocks a tag');

        $blockIndex = (int) array_key_first($blockers);
        $with = (array) ($blockers[$blockIndex]['with'] ?? []);
        $env = (array) ($blockers[$blockIndex]['env'] ?? []);

        $this->assertSame('1', $with['exit-code'] ?? null, 'the tag blocker reports and lets the tag through');
        $this->assertSame('CRITICAL', $with['severity'] ?? null);
        $this->assertArrayNotHasKey('trivyignores', $with, 'an acceptance can now quiet the tag blocker');
        $this->assertSame('/dev/null', $env['TRIVY_IGNOREFILE'] ?? null, "the tag blocker reads Trivy's default ignore file");

        $this->assertLessThan(
            $blockIndex,
            $uploadIndex,
            'the blocking step runs before the upload, so a blocked release would not say what '
            .'blocked it',
        );
    }

    /**
     * Both application images are scanned, not just the default one.
     *
     * 🛑 An installation on the nginx profile runs the FPM image, so a
     * vulnerability present only there would be invisible to a stack that
     * scanned one image and called it done — the same reasoning that made the
     * `expose_php` fix touch both Dockerfiles. Every other image an
     * installation runs is scanned too since CI-10, and ImageSupplyChainTest
     * holds the whole list to the Dockerfiles in `deploy/`.
     */
    public function test_both_application_images_are_scanned(): void
    {
        /** @var array{jobs: array{'trivy-images': array{strategy: array{matrix: array{include: list<array{dockerfile: string}>}}}}} $workflow */
        $workflow = Yaml::parseFile(self::WORKFLOW);

        $images = $workflow['jobs']['trivy-images']['strategy']['matrix']['include'];
        $scanned = array_column($images, 'dockerfile');

        foreach (['deploy/Dockerfile', 'deploy/Dockerfile.fpm'] as $application) {
            $this->assertContains($application, $scanned, "{$application} is not scanned");
        }

        foreach ($images as $image) {
            $this->assertFileExists(__DIR__.'/../../../'.$image['dockerfile']);
        }
    }

    /**
     * 🛑 Psalm runs taint analysis and nothing else.
     *
     * Its ordinary issue set overlaps Larastan's and disagrees at the edges,
     * so two baselines would contradict each other and the first disagreement
     * would be resolved by silencing whichever tool was easier. The committed
     * type-checking gate is Larastan (§9.4); Psalm is here for the one thing
     * Larastan cannot do at any level.
     */
    public function test_psalm_runs_taint_analysis_only(): void
    {
        $source = (string) file_get_contents(self::WORKFLOW);

        $this->assertStringContainsString('--taint-analysis', $source);

        $config = (string) file_get_contents(__DIR__.'/../../../psalm.xml');

        $this->assertStringContainsString('errorLevel="8"', $config);
        $this->assertStringContainsString('<directory name="app" />', $config);

        /*
         * `tests/` is deliberately outside the project files: the fixtures'
         * own hostile inputs would read as taint sources reaching assertions,
         * which is noise of exactly the kind that teaches people to stop
         * reading a report.
         */
        $this->assertStringNotContainsString('<directory name="tests"', $config);

        // Enough suppressions to mean the type-checking half really is off.
        $this->assertGreaterThan(
            20,
            preg_match_all('/errorLevel="suppress"/', $config),
            'the Psalm suppressions have been thinned, which turns it back into a second type '
            .'checker contradicting Larastan',
        );
    }

    /**
     * 🛑 `psalm.xml` parses, and every issue it suppresses still exists.
     *
     * This test was earned twice in one sitting. A `--` inside an XML comment
     * (XML forbids it) and then one issue name Psalm 7 had removed each made
     * the config unparseable - and **Psalm reported the failure and exited 0
     * both times**, printing "Missing psalm node" and analysing nothing.
     *
     * In CI that is the worst shape a gate can have: the step would succeed,
     * the job would be green, and the taint analysis would have examined no
     * code at all. The workflow's `test -s` on the SARIF is the backstop, and
     * this is the tripwire that fires first and says why.
     *
     * The suppression check is the decay path that matters going forward: a
     * Psalm major upgrade retires issue names, and one retired name takes the
     * whole config down. Comparing against the installed schema means the
     * upgrade fails here rather than silently.
     */
    public function test_the_psalm_config_parses_and_suppresses_only_real_issues(): void
    {
        $config = __DIR__.'/../../../psalm.xml';

        $document = new \DOMDocument;

        libxml_use_internal_errors(true);

        $this->assertTrue(
            $document->load($config),
            'psalm.xml is not valid XML, so Psalm analyses nothing and still exits 0: '
            .implode('; ', array_map(
                static fn (\LibXMLError $error): string => trim($error->message),
                libxml_get_errors(),
            )),
        );

        libxml_clear_errors();

        $schema = __DIR__.'/../../../vendor/vimeo/psalm/config.xsd';

        if (! file_exists($schema)) {
            $this->markTestSkipped('vimeo/psalm is not installed in this environment');
        }

        $xsd = new \DOMDocument;
        $xsd->load($schema);

        $xpath = new \DOMXPath($xsd);
        $xpath->registerNamespace('xs', 'http://www.w3.org/2001/XMLSchema');

        $known = [];

        /** @var \DOMNodeList<\DOMElement> $elements */
        $elements = $xpath->query('//xs:complexType[@name="IssueHandlersType"]//xs:element[@name]');

        foreach ($elements as $element) {
            $known[] = $element->getAttribute('name');
        }

        $this->assertNotEmpty($known, 'no issue handlers found in the schema; the query is wrong');

        preg_match_all(
            '/<([A-Za-z]+)\s+errorLevel="suppress"/',
            (string) file_get_contents($config),
            $matches,
        );

        $this->assertGreaterThan(
            20,
            count($matches[1]),
            'the suppressions have been thinned, which turns Psalm back into a second type '
            .'checker contradicting Larastan',
        );

        foreach ($matches[1] as $issue) {
            $this->assertContains(
                $issue,
                $known,
                '`'.$issue.'` is not an issue this version of Psalm knows, which makes the whole '
                .'config unparseable - and Psalm exits 0 when that happens',
            );
        }
    }

    /**
     * 🛑 The per-change gate still carries the fast checks, and the scanner
     * stack has not quietly absorbed them.
     *
     * The division is the point: the catastrophic class is guarded on every
     * push by the architecture tests, the abuse corpus, the sandbox suite and
     * the ASVS matrix; the slow whole-program analyses run weekly. Moving one
     * of the fast checks into this workflow would mean it ran weekly.
     */
    public function test_the_per_change_gate_still_holds_the_fast_checks(): void
    {
        $gate = (string) file_get_contents(self::GATE);

        foreach ([
            'docup:asvs --check',
            'docup:classify --check',
            'composer audit',
            '--testsuite=Arch',
        ] as $check) {
            $this->assertStringContainsString(
                $check,
                $gate,
                '`'.$check.'` is no longer in the per-change gate; if it moved into the scanner '
                .'stack it now runs weekly instead of on every push',
            );
        }
    }

    /**
     * Every step of the workflow, or of one job, keyed by where it is.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function steps(?string $only = null): array
    {
        /** @var array{jobs: array<string, array{steps?: list<array<string, mixed>>}>} $workflow */
        $workflow = Yaml::parseFile(self::WORKFLOW);

        $steps = [];

        foreach ($workflow['jobs'] as $job => $definition) {
            if ($only !== null && $job !== $only) {
                continue;
            }

            foreach ($definition['steps'] ?? [] as $index => $step) {
                $steps["job `{$job}` step {$index}"] = $step;
            }
        }

        return $steps;
    }

    /**
     * Runs the watchdog's own script against a stand-in `gh` whose default
     * branch was last committed to `$days` days ago.
     *
     * The script is the one in the workflow, so the test checks what the
     * runner would execute rather than what the script looks like.
     *
     * @return array{0: int, 1: string, 2: string} the exit code, the output, and every `gh` call
     */
    private function runScheduleWatch(int $days, string $openIssue): array
    {
        /** @var array{jobs: array{schedule-watch: array{steps: list<array{run?: string, env?: array<string, string>}>}}} $workflow */
        $workflow = Yaml::parseFile(self::WORKFLOW);

        $step = $workflow['jobs']['schedule-watch']['steps'][0];

        $dir = sys_get_temp_dir().'/docup-schedule-watch-'.bin2hex(random_bytes(6));
        mkdir($dir);

        try {
            // An hour past the whole days, so the age rounds down to exactly
            // $days however long the run takes.
            file_put_contents($dir.'/last', gmdate('Y-m-d\TH:i:s\Z', time() - $days * 86400 - 3600));
            file_put_contents($dir.'/open', $openIssue);
            file_put_contents($dir.'/calls', '');

            $repository = self::REPOSITORY;

            file_put_contents($dir.'/gh', <<<SH
                #!/usr/bin/env bash
                printf '%s\\n' "\$*" >> '{$dir}/calls'
                case "\$*" in
                  'api repos/{$repository} --jq .default_branch')                     echo main ;;
                  'api repos/{$repository}/commits/main --jq .commit.committer.date') cat '{$dir}/last' ;;
                  'label create '*|'issue comment '*|'issue create '*)                 ;;
                  'issue list '*)                                                      cat '{$dir}/open' ;;
                  *) echo "unexpected gh \$*" >&2; exit 2 ;;
                esac
                SH);
            chmod($dir.'/gh', 0o755);

            $result = (new Factory)
                ->env([
                    'GITHUB_REPOSITORY' => $repository,
                    'GH_TOKEN' => 'not-a-token',
                    'WARN_AFTER_DAYS' => (string) ($step['env']['WARN_AFTER_DAYS'] ?? ''),
                    'PATH' => $dir.':'.(string) getenv('PATH'),
                ])
                ->run(['bash', '-c', (string) ($step['run'] ?? '')]);

            return [
                (int) $result->exitCode(),
                $result->output().$result->errorOutput(),
                (string) file_get_contents($dir.'/calls'),
            ];
        } finally {
            foreach (glob($dir.'/*') ?: [] as $file) {
                unlink($file);
            }

            rmdir($dir);
        }
    }
}
