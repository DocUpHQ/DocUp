<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Assurance;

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
 * rather than preference: that the stack does not run per change, that
 * Scorecard never gates, and that every action is pinned to a commit SHA.
 */
final class ScannerStackTest extends TestCase
{
    private const string WORKFLOW = __DIR__.'/../../../.github/workflows/scanners.yml';

    private const string GATE = __DIR__.'/../../../.github/workflows/gate.yml';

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
     * cover what CodeQL cannot.
     *
     * The count is asserted alongside the names: a job silently dropped during
     * a tidy-up is exactly the sort of change that passes review, and the
     * release gate would then be quieter rather than failing.
     */
    public function test_every_specified_scanner_has_a_job(): void
    {
        /** @var array{jobs: array<string, mixed>} $workflow */
        $workflow = Yaml::parseFile(self::WORKFLOW);

        foreach ([
            'codeql' => 'the front end and the workflows',
            'semgrep' => 'the pattern-based PHP coverage',
            'psalm-taint' => 'the only whole-program PHP data-flow analysis',
            'trivy-repository' => 'dependencies, configuration and secrets',
            'trivy-images' => 'both shipped images',
            'scorecard' => 'the tracked supply-chain trend',
        ] as $job => $what) {
            $this->assertArrayHasKey(
                $job,
                $workflow['jobs'],
                'the `'.$job.'` job is gone, and with it '.$what.' (§9.4)',
            );
        }

        $this->assertCount(6, $workflow['jobs']);
    }

    /**
     * 🛑 The stack does NOT run on every push, and that is committed
     * configuration rather than a preference.
     *
     * §9.4 puts it in the release-gate tier and the project's working rules
     * say it outright: the scanner stack is a stage- and release-gate
     * activity, never per change. A twenty-minute whole-program taint
     * analysis on every commit is one developers learn to ignore, and an
     * ignored scanner's green tick is believed.
     */
    public function test_the_stack_does_not_run_on_every_push(): void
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

        $this->assertArrayNotHasKey(
            'pull_request',
            $triggers,
            'the scanner stack now runs on every pull request; see §9.4 and the file header',
        );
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

        /** @var array{steps: list<array<string, mixed>>, permissions?: array<string, string>} $scorecard */
        $scorecard = $workflow['jobs']['scorecard'];

        $source = (string) file_get_contents(self::WORKFLOW);

        $this->assertStringContainsString('TREND, NOT A GATE', $source);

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
     * 🛑 A CRITICAL vulnerability in shipped bytes blocks a tag.
     *
     * This is the one place in the stack where a finding fails the build, and
     * the ordering is deliberate: the SARIF upload happens FIRST, so a blocked
     * release also says what blocked it. A job that failed before uploading
     * would block the tag and hide the reason.
     */
    public function test_a_critical_in_a_shipped_image_blocks_a_tag(): void
    {
        /** @var array{jobs: array{'trivy-images': array{steps: list<array<string, mixed>>}}} $workflow */
        $workflow = Yaml::parseFile(self::WORKFLOW);

        $steps = $workflow['jobs']['trivy-images']['steps'];

        $uploadIndex = null;
        $blockIndex = null;

        foreach ($steps as $index => $step) {
            /** @var array{uses?: string, with?: array<string, mixed>, if?: string} $step */
            if (str_contains((string) ($step['uses'] ?? ''), 'upload-sarif')) {
                $uploadIndex = $index;
            }

            if (($step['with']['exit-code'] ?? null) === '1') {
                $blockIndex = $index;

                $this->assertSame('CRITICAL', $step['with']['severity'] ?? null);
                $this->assertStringContainsString('refs/tags/v', (string) ($step['if'] ?? ''));
            }
        }

        $this->assertNotNull($uploadIndex, 'the image scan no longer uploads its findings');
        $this->assertNotNull($blockIndex, 'a CRITICAL in shipped bytes no longer blocks a tag');

        $this->assertLessThan(
            $blockIndex,
            $uploadIndex,
            'the blocking step runs before the upload, so a blocked release would not say what '
            .'blocked it',
        );
    }

    /**
     * Both shipped images are scanned, not just the default one.
     *
     * 🛑 An installation on the nginx profile runs the FPM image, so a
     * vulnerability present only there would be invisible to a stack that
     * scanned one image and called it done — the same reasoning that made the
     * `expose_php` fix touch both Dockerfiles.
     */
    public function test_both_shipped_images_are_scanned(): void
    {
        /** @var array{jobs: array{'trivy-images': array{strategy: array{matrix: array{include: list<array{dockerfile: string}>}}}}} $workflow */
        $workflow = Yaml::parseFile(self::WORKFLOW);

        $images = $workflow['jobs']['trivy-images']['strategy']['matrix']['include'];

        $this->assertSame(
            ['deploy/Dockerfile', 'deploy/Dockerfile.fpm'],
            array_column($images, 'dockerfile'),
        );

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
}
