<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Assurance;

use Illuminate\Process\Factory;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * 🛑 Every scanner fails on a finding its committed baseline does not accept,
 * and a failure nobody is watching reaches a person (§9.4;
 * CI-05).
 *
 * Until CI-05 every exit status in `scanners.yml` was discarded. Semgrep
 * and Psalm ended in `|| true`, the Trivy scans set `exit-code: 0`, and the
 * results went only to the security tab, which nobody was asked to read. That
 * stack was a report, not a gate, and its green tick meant only that the
 * scanners had started.
 *
 * Where it can, this runs the workflow's own scripts against stand-ins for the
 * scanners and for `gh`. The assertions are then about what the runner would
 * do, not about how the YAML looks.
 */
final class ScannerGateTest extends TestCase
{
    private const string ROOT = __DIR__.'/../../..';

    private const string WORKFLOW = self::ROOT.'/.github/workflows/scanners.yml';

    private const string RELEASE = self::ROOT.'/.github/workflows/release.yml';

    private const string PSALM_BASELINE = self::ROOT.'/psalm-baseline.xml';

    private const string TRIVY_BASELINE = self::ROOT.'/.trivyignore.yaml';

    /** Why each flow the taint baseline accepts is accepted. */
    private const string TAINT_TRIAGE = self::ROOT.'/resources/assurance/taint-triage.md';

    /** The repository the notify job is run against: any name will do. */
    private const string REPOSITORY = 'octo/docs';

    /** The longest a Trivy acceptance may run before it is decided again. */
    private const int LONGEST_ACCEPTANCE_DAYS = 90;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir().'/docup-scanner-gate-'.bin2hex(random_bytes(6));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.'/*') ?: [] as $file) {
            unlink($file);
        }

        rmdir($this->dir);

        parent::tearDown();
    }

    /**
     * 🛑 What the Go advisories accepted until FrankenPHP 1.14.2 rested on
     * (RM-290): the edge has no admin API and proxies to nobody, so a visitor
     * has no way to the code they were in. Kept with none accepted, because
     * the next advisory in Caddy's proxy or admin code is judged the same way,
     * and a Caddyfile that grew either would leave that judgement wrong.
     */
    public function test_the_edge_keeps_what_its_accepted_advisories_rely_on(): void
    {
        $caddyfile = (string) file_get_contents(self::ROOT.'/deploy/Caddyfile');
        $directives = (string) preg_replace('/^\s*#.*$/m', '', $caddyfile);

        $this->assertMatchesRegularExpression('/^\s*admin off$/m', $directives, 'the admin API decodes JSON from whoever reaches it');
        $this->assertDoesNotMatchRegularExpression('/^\s*(reverse_proxy|forward_auth|php_fastcgi)\b/m', $directives, 'the accepted advisories include four in code a proxy uses');
    }

    /**
     * 🛑 Semgrep's exit status reaches a gate, and the gate comes after the
     * upload.
     *
     * `--error` makes a finding exit 1, where `semgrep scan` otherwise exits
     * 0 whatever it finds. The status is recorded, not discarded, and the
     * step that fails on it runs after the upload, so a failing run still
     * says what it found. Comparing a pull request with its base commit needs
     * the whole history. A pull request's report is not uploaded: it holds
     * only what is new, and code scanning would read the rest as fixed.
     */
    public function test_semgrep_records_its_status_for_a_gate_after_the_upload(): void
    {
        $steps = self::steps('semgrep');

        $checkout = $steps[$this->indexUsing($steps, 'actions/checkout@')];
        $this->assertSame(
            0,
            ((array) ($checkout['with'] ?? []))['fetch-depth'] ?? null,
            'a shallow clone has no base commit to compare a pull request with',
        );

        $scan = $this->stepNamed($steps, 'Scan');
        $run = (string) ($scan['run'] ?? '');

        $this->assertStringContainsString('--error', $run, 'Semgrep exits 0 on a finding without --error');
        $this->assertStringNotContainsString('|| true', $run, 'the scan discards its exit status again');
        $this->assertSame('${{ github.event.pull_request.base.sha }}', ((array) ($scan['env'] ?? []))['BASELINE'] ?? null);

        $upload = $this->indexUsing($steps, 'github/codeql-action/upload-sarif@');
        $gate = $this->indexNamed($steps, 'A finding not in the baseline fails the run');

        $this->assertSame("github.event_name != 'pull_request'", $steps[$upload]['if'] ?? null, "a pull request's partial report is uploaded");
        $this->assertGreaterThan($upload, $gate, 'the gate fails the job before the findings are uploaded');
        $this->assertSame('${{ steps.scan.outputs.status }}', ((array) ($steps[$gate]['env'] ?? []))['STATUS'] ?? null);
    }

    /**
     * 🛑 A pull request is compared with its base commit, and nothing else is.
     *
     * Run with a stand-in `semgrep` that records its arguments and exits as
     * told, the step passes `--baseline-commit` when there is a base commit,
     * and not otherwise. It records the scanner's status for the gate instead
     * of failing on it, and fails itself only when no report was written.
     */
    public function test_a_pull_request_is_compared_with_its_base_commit(): void
    {
        $base = str_repeat('ab', 20);

        [$exit, $output, $arguments] = $this->runSemgrepScan(baseline: $base, status: 1);

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString("--baseline-commit {$base} .", $arguments);
        $this->assertSame("status=1\n", (string) file_get_contents($this->dir.'/output'));

        // Git, run as root in the container, trusts the runner's checkout.
        $this->assertSame(
            "config --global --add safe.directory /__w/docs/docs\n",
            (string) file_get_contents($this->dir.'/git-calls'),
            'git refuses the checkout as dubious ownership, and Semgrep compares nothing',
        );

        [$exit, $output, $arguments] = $this->runSemgrepScan(baseline: '', status: 0);

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('--error', $arguments);
        $this->assertStringNotContainsString('--baseline-commit', $arguments, 'a scheduled scan was compared with an empty commit');
        $this->assertSame("status=0\n", (string) file_get_contents($this->dir.'/output'));

        [$exit] = $this->runSemgrepScan(baseline: '', status: 2, writesReport: false);

        $this->assertNotSame(0, $exit, 'a scan that wrote no report passed as one that found nothing');
    }

    /** The Semgrep gate fails on a finding and on a scan that did not finish. */
    public function test_the_semgrep_gate_fails_on_a_finding_and_on_a_scan_that_did_not_finish(): void
    {
        $script = (string) ($this->stepNamed(self::steps('semgrep'), 'A finding not in the baseline fails the run')['run'] ?? '');

        [$exit, $output] = $this->runScript($script, ['STATUS' => '0'], 'sh');
        $this->assertSame(0, $exit, $output);

        [$exit, $output] = $this->runScript($script, ['STATUS' => '1'], 'sh');
        $this->assertSame(1, $exit, $output);
        $this->assertStringContainsString('::error::Semgrep found something the baseline does not accept', $output);

        [$exit, $output] = $this->runScript($script, ['STATUS' => '2'], 'sh');
        $this->assertSame(1, $exit, $output);
        $this->assertStringContainsString('exit status 2, so this run checked nothing', $output);
    }

    /**
     * 🛑 Psalm runs against the committed baseline, and never rewrites it.
     *
     * `--set-baseline` or `--update-baseline` in CI would accept whatever
     * the run found, and `--ignore-baseline` would fail on all 61 triaged
     * flows. The status is recorded for the gate, which runs after the upload.
     */
    public function test_psalm_runs_against_the_committed_baseline(): void
    {
        $steps = self::steps('psalm-taint');

        $run = (string) ($this->stepNamed($steps, 'Analyse taint flows')['run'] ?? '');

        $this->assertStringContainsString('--use-baseline=psalm-baseline.xml', $run);
        $this->assertFileExists(self::PSALM_BASELINE);

        foreach (['|| true', '--set-baseline', '--update-baseline', '--ignore-baseline'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $run, "the taint analysis runs with `{$forbidden}`");
        }

        $upload = $this->indexUsing($steps, 'github/codeql-action/upload-sarif@');
        $gate = $this->indexNamed($steps, 'A taint flow not in the baseline fails the run');

        $this->assertGreaterThan($upload, $gate, 'the gate fails the job before the findings are uploaded');
        $this->assertSame('${{ steps.psalm.outputs.status }}', ((array) ($steps[$gate]['env'] ?? []))['STATUS'] ?? null);
    }

    /**
     * 🛑 The taint gate counts the report, not Psalm's exit status.
     *
     * Psalm 7 exits 0 under GitHub Actions after a taint analysis that writes
     * a report, whatever it found. Measured on 2026-12-10 with a planted
     * flow: two errors in the report, and exit status 0. So the gate reads
     * the report. A baselined flow is a note and passes. Anything else fails,
     * including a result with no level, which SARIF reads as a warning. An
     * analysis that did not finish fails whatever its report says.
     */
    public function test_the_taint_gate_counts_the_report_not_the_exit_status(): void
    {
        $script = (string) ($this->stepNamed(self::steps('psalm-taint'), 'A taint flow not in the baseline fails the run')['run'] ?? '');

        // Today's report: every flow is in the baseline, so every result is a note.
        $this->writeTaintReport([['ruleId' => 'TaintedHeader', 'level' => 'note'], ['ruleId' => 'TaintedFile', 'level' => 'note']]);
        [$exit, $output] = $this->runScript($script, ['STATUS' => '0']);
        $this->assertSame(0, $exit, $output);

        // What the planted flow produced: an error in the report, and status 0.
        $this->writeTaintReport([['ruleId' => 'TaintedHeader', 'level' => 'note'], ['ruleId' => 'TaintedHtml', 'level' => 'error']]);
        [$exit, $output] = $this->runScript($script, ['STATUS' => '0']);
        $this->assertSame(1, $exit, $output);
        $this->assertStringContainsString('::error::1 taint flow(s) not in psalm-baseline.xml', $output);

        $this->writeTaintReport([['ruleId' => 'TaintedShell']]);
        [$exit, $output] = $this->runScript($script, ['STATUS' => '0']);
        $this->assertSame(1, $exit, 'a result with no level passed the gate: '.$output);

        $this->writeTaintReport([]);
        [$exit, $output] = $this->runScript($script, ['STATUS' => '1']);
        $this->assertSame(1, $exit, $output);
        $this->assertStringContainsString('exit status 1, so this run checked nothing', $output);

        // 🛑 A valid, empty report with status 0 is a blind run, not a clean one (RM-777, B46-5).
        $this->writeTaintReport([]);
        [$exit, $output] = $this->runScript($script, ['STATUS' => '0']);
        $this->assertSame(1, $exit, 'an analysis that reported nothing at all passed the gate: '.$output);
        $this->assertStringContainsString('saw no taint source', $output);

        file_put_contents($this->dir.'/psalm-taint.sarif', '{');
        [$exit] = $this->runScript($script, ['STATUS' => '0']);
        $this->assertNotSame(0, $exit, 'a report that is not JSON passed the gate');
    }

    /**
     * 🛑 The taint baseline holds taint flows only, names only files that
     * exist, and does not grow.
     *
     * Psalm runs `--taint-analysis` and nothing else (ScannerStackTest), so
     * any other issue type in the baseline was put there by hand. An entry
     * whose file is gone accepts nothing, so delete it. Its size is a gate
     * ceiling, `psalm_taint_baseline` in config/docup.php, which
     * GateCeilingsTest holds and the `thresholds` job refuses to raise:
     * `--set-baseline` accepts every new flow at once, in an XML diff nobody
     * reads, so that diff fails until somebody says why the baseline grew.
     */
    public function test_the_taint_baseline_holds_only_taint_flows(): void
    {
        $document = new \DOMDocument;

        $this->assertTrue($document->load(self::PSALM_BASELINE), 'psalm-baseline.xml is not valid XML');

        $flows = 0;

        foreach ($document->getElementsByTagName('file') as $file) {
            $source = $file->getAttribute('src');

            $this->assertFileExists(self::ROOT.'/'.$source, "the baseline accepts flows in {$source}, which no longer exists; delete the entry");

            foreach ($file->childNodes as $issue) {
                if (! $issue instanceof \DOMElement) {
                    continue;
                }

                $this->assertStringStartsWith('Tainted', $issue->tagName, "the baseline accepts {$issue->tagName} in {$source}, which is not a taint flow");

                $flows += $issue->getElementsByTagName('code')->length;
            }
        }

        $this->assertGreaterThan(0, $flows, 'the baseline accepts nothing, so the walk is reading the wrong file');
    }

    /**
     * 🛑 Every flow the taint baseline accepts is triaged (§9.4, CI-05). The
     * baseline records THAT a flow is accepted; the triage says WHY: a control
     * a test enforces, or no attacker-controlled value at the sink. For each
     * rule, the triage's compensated and not-a-finding counts sum to the
     * baseline's entries for it, and every file the baseline names is named
     * in the triage. So a regenerated baseline that accepts a new flow, or the
     * same number in a new file, fails here until somebody writes down why.
     * The ceiling in GateCeilingsTest stops the baseline growing unseen; this
     * stops it changing unexplained.
     */
    public function test_the_triage_accounts_for_every_accepted_flow(): void
    {
        $document = new \DOMDocument;

        $this->assertTrue($document->load(self::PSALM_BASELINE), 'psalm-baseline.xml is not valid XML');

        $accepted = [];
        $sources = [];

        foreach ($document->getElementsByTagName('file') as $file) {
            $sources[] = $file->getAttribute('src');

            foreach ($file->childNodes as $issue) {
                if ($issue instanceof \DOMElement) {
                    $accepted[$issue->tagName] = ($accepted[$issue->tagName] ?? 0) + $issue->getElementsByTagName('code')->length;
                }
            }
        }

        $triage = (string) file_get_contents(self::TAINT_TRIAGE);
        [$rows, $total] = self::triageSummary($triage);

        $this->assertNotSame([], $rows, "the triage's Summary table has no rows, so the parse is reading the wrong table");

        $sums = [0, 0, 0, 0];

        foreach ($rows as $rule => $row) {
            $this->assertSame($row[0], $row[1] + $row[2] + $row[3], "the triage's {$rule} findings are not its fixed, compensated and not-a-finding counts added up");

            foreach ($row as $column => $count) {
                $sums[$column] += $count;
            }
        }

        $this->assertSame($sums, $total, "the triage's total row is not its rows added up");

        $triaged = array_filter(array_map(static fn (array $row): int => $row[2] + $row[3], $rows));
        ksort($accepted);
        ksort($triaged);

        $this->assertSame($accepted, $triaged, 'the triage does not account for exactly the flows psalm-baseline.xml accepts, rule by rule');

        foreach (array_unique($sources) as $source) {
            $class = preg_quote(basename($source, '.php'), '/');

            $this->assertMatchesRegularExpression("/\\b{$class}(\\.php)?:\\d/", $triage, "the baseline accepts flows in {$source}, which the triage never names at a line");
        }
    }

    /**
     * 🛑 Every Trivy scan that reports also gates, against the committed
     * baseline, after its upload, and on what it reports.
     */
    public function test_every_trivy_report_has_a_gate_reading_the_committed_baseline(): void
    {
        foreach (['trivy-repository', 'trivy-images'] as $job) {
            $steps = self::steps($job);

            $report = [];
            $gates = [];

            foreach ($steps as $index => $step) {
                if (! str_starts_with((string) ($step['uses'] ?? ''), 'aquasecurity/trivy-action@')) {
                    continue;
                }

                /** @var array<string, mixed> $with */
                $with = (array) ($step['with'] ?? []);

                if (($with['format'] ?? null) === 'sarif') {
                    $report = $with;
                }

                if (($with['trivyignores'] ?? null) === '.trivyignore.yaml') {
                    $gates[$index] = $step;
                }
            }

            $this->assertNotSame([], $report, "`{$job}` uploads no report");
            $this->assertCount(1, $gates, "`{$job}` has no gate reading .trivyignore.yaml");

            $gateIndex = (int) array_key_first($gates);

            /** @var array<string, mixed> $gate */
            $gate = (array) ($gates[$gateIndex]['with'] ?? []);

            $this->assertSame('1', $gate['exit-code'] ?? null, "`{$job}`'s gate reports and lets everything through");
            $this->assertArrayNotHasKey('if', $gates[$gateIndex], "`{$job}`'s gate does not run on every event");
            $this->assertGreaterThan($this->indexUsing($steps, 'github/codeql-action/upload-sarif@'), $gateIndex, "`{$job}`'s gate fails the job before the upload");

            foreach (['scan-type', 'scanners', 'severity'] as $setting) {
                $this->assertSame($report[$setting] ?? null, $gate[$setting] ?? null, "`{$job}`'s gate and report disagree on `{$setting}`, so it fails on something other than what it reports");
            }
        }
    }

    /**
     * 🛑 No acceptance can quiet a scan that blocks a release.
     *
     * The tag blocker in `scanners.yml` and the release's own image scan pass
     * no ignore file, and point Trivy's default one at /dev/null. Trivy reads
     * `.trivyignore` unasked, and its documentation says it will read
     * `.trivyignore.yaml` unasked once that format is stable. And there is no
     * plain `.trivyignore` for it to read in the meantime.
     */
    public function test_no_acceptance_can_quiet_a_scan_that_blocks_a_release(): void
    {
        $blockers = [];

        foreach ([[self::WORKFLOW, 'trivy-images'], [self::RELEASE, 'images']] as [$file, $job]) {
            foreach (self::steps($job, $file) as $index => $step) {
                /** @var array<string, mixed> $with */
                $with = (array) ($step['with'] ?? []);

                if (str_starts_with((string) ($step['uses'] ?? ''), 'aquasecurity/trivy-action@')
                    && ($with['exit-code'] ?? null) === '1'
                    && ($with['severity'] ?? null) === 'CRITICAL') {
                    $blockers[basename($file)." `{$job}` step {$index}"] = [$with, (array) ($step['env'] ?? [])];
                }
            }
        }

        $this->assertCount(2, $blockers, 'the tag blocker and the release scan are not both where they were');

        foreach ($blockers as $where => [$with, $env]) {
            $this->assertArrayNotHasKey('trivyignores', $with, "{$where} reads an ignore file");
            $this->assertSame('/dev/null', $env['TRIVY_IGNOREFILE'] ?? null, "{$where} reads Trivy's default ignore file");
        }

        $this->assertFileDoesNotExist(self::ROOT.'/.trivyignore', 'a plain .trivyignore is read by every Trivy scan, the release blockers included');
    }

    /** 🛑 Every Trivy acceptance says what, why and until when. */
    public function test_every_trivy_acceptance_says_why_and_expires(): void
    {
        $baseline = Yaml::parseFile(self::TRIVY_BASELINE);

        $this->assertIsArray($baseline, '.trivyignore.yaml holds no sections');
        $this->assertSame([], self::acceptanceProblems($baseline, new \DateTimeImmutable('today', new \DateTimeZone('UTC'))));
    }

    /**
     * The check above catches what it is for: an acceptance with no reason,
     * no end, or an end too far away, and a section Trivy does not read.
     */
    public function test_an_acceptance_without_a_reason_or_an_end_is_refused(): void
    {
        $problems = self::acceptanceProblems([
            'vulnerabilities' => [
                ['id' => 'CVE-2026-0001', 'statement' => 'No fix upstream, and no request reaches the package.', 'expired_at' => strtotime('2027-03-01 UTC')],
                ['id' => 'CVE-2026-0002', 'expired_at' => '2027-01-01'],
                ['id' => 'CVE-2026-0003', 'statement' => 'Accepted.'],
                ['id' => 'CVE-2026-0004', 'statement' => 'Accepted for a year.', 'expired_at' => '2027-12-10'],
                ['statement' => 'Accepted, whatever it is.', 'expired_at' => '2027-01-01'],
            ],
            'misconfiguration' => [],
        ], new \DateTimeImmutable('2026-12-10', new \DateTimeZone('UTC')));

        $this->assertSame([
            'vulnerabilities[1] (CVE-2026-0002) gives no statement',
            'vulnerabilities[2] (CVE-2026-0003) has no expired_at',
            'vulnerabilities[3] (CVE-2026-0004) runs until 2027-12-10, more than 90 days ahead',
            'vulnerabilities[4] names no id',
            '`misconfiguration` is not a section Trivy reads',
        ], $problems);
    }

    /**
     * 🛑 A failure nobody is watching opens an issue, or comments on the open
     * one (CI-05).
     *
     * The job waits for every scanner but Scorecard, which never gates. It
     * runs when one failed or did not finish, but not for a pull request,
     * which shows its own red check. It holds `issues: write` and nothing
     * more. Then its script is run against a stand-in `gh`.
     */
    public function test_a_failure_nobody_is_watching_reaches_a_person(): void
    {
        /** @var array{jobs: array<string, array<string, mixed>>} $workflow */
        $workflow = Yaml::parseFile(self::WORKFLOW);

        $notify = $workflow['jobs']['notify'];

        $this->assertEqualsCanonicalizing(
            array_values(array_diff(array_keys($workflow['jobs']), ['scorecard', 'schedule-watch', 'notify'])),
            (array) ($notify['needs'] ?? []),
            'a scanner can fail without anyone being told',
        );

        $condition = (string) ($notify['if'] ?? '');

        foreach (['!cancelled()', "github.event_name != 'pull_request'", "contains(needs.*.result, 'failure')", "contains(needs.*.result, 'cancelled')"] as $clause) {
            $this->assertStringContainsString($clause, $condition);
        }

        $this->assertSame(['issues' => 'write'], $notify['permissions'] ?? null);

        [$exit, $output, $calls] = $this->runNotify(openIssue: '');

        $this->assertSame(0, $exit, $output);
        $this->assertMatchesRegularExpression(
            '#^issue create --repo '.preg_quote(self::REPOSITORY, '#').' --title Security scanners are failing --label scanners --body .*/actions/runs/42#m',
            $calls,
        );

        [$exit, $output, $calls] = $this->runNotify(openIssue: '9');

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('issue comment 9 --repo '.self::REPOSITORY.' --body', $calls);
        $this->assertStringNotContainsString('issue create', $calls, 'a second failure opened a second issue');
    }

    /**
     * The triage cadence covers every kind of alert the stack and GitHub
     * raise, and says that a dismissal in the security tab is not triage.
     */
    public function test_the_triage_cadence_covers_every_kind_of_alert(): void
    {
        $page = (string) file_get_contents(self::ROOT.'/GOVERNANCE.md');

        $start = (int) strpos($page, "\n## Triage\n");
        $end = strpos($page, "\n## ", $start + 1);
        $triage = substr($page, $start, $end === false ? null : $end - $start);

        foreach (['Scanner finding', 'Dependabot', 'Secret-scanning', 'triaged weekly', 'Weekly is a choice', 'psalm-baseline.xml', '.trivyignore.yaml', 'nosemgrep'] as $needed) {
            $this->assertStringContainsString($needed, $triage, "GOVERNANCE.md's Triage section no longer mentions {$needed}");
        }
    }

    /**
     * The triage's Summary table: per rule, its findings, fixed, compensated
     * and not-a-finding counts, and the total row.
     *
     * @return array{0: array<string, array{int, int, int, int}>, 1: array{int, int, int, int}|null}
     */
    private static function triageSummary(string $triage): array
    {
        $rows = [];

        preg_match_all('/^\| `(Tainted\w+)` \| (\d+) \| (\d+) \| (\d+) \| (\d+) \|$/m', $triage, $matches, PREG_SET_ORDER);

        foreach ($matches as $match) {
            $rows[$match[1]] = [(int) $match[2], (int) $match[3], (int) $match[4], (int) $match[5]];
        }

        $total = preg_match('/^\| \*\*total\*\* \| \*\*(\d+)\*\* \| \*\*(\d+)\*\* \| \*\*(\d+)\*\* \| \*\*(\d+)\*\* \|$/m', $triage, $totals) === 1
            ? [(int) $totals[1], (int) $totals[2], (int) $totals[3], (int) $totals[4]]
            : null;

        return [$rows, $total];
    }

    /**
     * What is wrong with a Trivy ignore file, as a list a reviewer can act on.
     *
     * @param  array<mixed>  $baseline  the parsed `.trivyignore.yaml`
     * @return list<string>
     */
    private static function acceptanceProblems(array $baseline, \DateTimeImmutable $today): array
    {
        $latest = $today->modify('+'.self::LONGEST_ACCEPTANCE_DAYS.' days');
        $problems = [];

        foreach ($baseline as $section => $entries) {
            if (! in_array($section, ['vulnerabilities', 'misconfigurations', 'secrets', 'licenses', 'crypto'], true)) {
                $problems[] = "`{$section}` is not a section Trivy reads";

                continue;
            }

            foreach ((array) $entries as $index => $entry) {
                $entry = (array) $entry;
                $id = is_string($entry['id'] ?? null) ? $entry['id'] : '';

                if ($id === '') {
                    $problems[] = "{$section}[{$index}] names no id";

                    continue;
                }

                $where = "{$section}[{$index}] ({$id})";
                $statement = $entry['statement'] ?? null;

                if (! is_string($statement) || trim($statement) === '') {
                    $problems[] = "{$where} gives no statement";
                }

                $expiry = self::date($entry['expired_at'] ?? null);

                if ($expiry === null) {
                    $problems[] = "{$where} has no expired_at";
                } elseif ($expiry > $latest) {
                    $problems[] = "{$where} runs until {$expiry->format('Y-m-d')}, more than ".self::LONGEST_ACCEPTANCE_DAYS.' days ahead';
                }
            }
        }

        return $problems;
    }

    /**
     * A YAML date as Symfony reads it: a timestamp when unquoted, a string
     * when quoted. Anything else is no date at all.
     */
    private static function date(mixed $value): ?\DateTimeImmutable
    {
        $utc = new \DateTimeZone('UTC');

        if (is_int($value)) {
            return (new \DateTimeImmutable('@'.$value))->setTimezone($utc);
        }

        if (is_string($value)) {
            $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, $utc);

            return $date === false ? null : $date;
        }

        return null;
    }

    /**
     * The steps of one job, in order.
     *
     * @return list<array<string, mixed>>
     */
    private static function steps(string $job, string $file = self::WORKFLOW): array
    {
        /** @var array{jobs: array<string, array{steps?: list<array<string, mixed>>}>} $workflow */
        $workflow = Yaml::parseFile($file);

        return $workflow['jobs'][$job]['steps'] ?? [];
    }

    /**
     * @param  list<array<string, mixed>>  $steps
     * @return array<string, mixed>
     */
    private function stepNamed(array $steps, string $name): array
    {
        return $steps[$this->indexNamed($steps, $name)];
    }

    /** @param  list<array<string, mixed>>  $steps */
    private function indexNamed(array $steps, string $name): int
    {
        foreach ($steps as $index => $step) {
            if (($step['name'] ?? null) === $name) {
                return $index;
            }
        }

        $this->fail("no step is named \"{$name}\"");
    }

    /** @param  list<array<string, mixed>>  $steps */
    private function indexUsing(array $steps, string $prefix): int
    {
        foreach ($steps as $index => $step) {
            if (str_starts_with((string) ($step['uses'] ?? ''), $prefix)) {
                return $index;
            }
        }

        $this->fail("no step uses {$prefix}");
    }

    /**
     * Runs a step's script the way the runner would, in the scratch directory.
     *
     * `bash` as the runner starts it for a step with no `shell:`; `sh` for a
     * script that must also run where bash may not be the default.
     *
     * @param  array<string, string>  $env
     * @return array{0: int, 1: string}
     */
    private function runScript(string $script, array $env, string $shell = 'bash'): array
    {
        $command = $shell === 'sh'
            ? ['sh', '-e', '-c', $script]
            : ['bash', '--noprofile', '--norc', '-eo', 'pipefail', '-c', $script];

        $result = (new Factory)
            ->path($this->dir)
            ->env($env + [
                'GITHUB_OUTPUT' => $this->dir.'/output',
                'PATH' => $this->dir.':'.(string) getenv('PATH'),
            ])
            ->run($command);

        return [(int) $result->exitCode(), $result->output().$result->errorOutput()];
    }

    /**
     * Runs the Semgrep step's own script against a stand-in `semgrep` that
     * records its arguments, writes a report unless told not to, and exits
     * with `$status`.
     *
     * @return array{0: int, 1: string, 2: string} the exit code, the output, and the arguments
     */
    private function runSemgrepScan(string $baseline, int $status, bool $writesReport = true): array
    {
        if (file_exists($this->dir.'/semgrep.sarif')) {
            unlink($this->dir.'/semgrep.sarif');
        }

        file_put_contents($this->dir.'/output', '');
        file_put_contents($this->dir.'/arguments', '');
        file_put_contents($this->dir.'/git-calls', '');

        $report = $writesReport ? "printf '{}' > semgrep.sarif" : ':';

        file_put_contents($this->dir.'/semgrep', <<<SH
            #!/usr/bin/env bash
            printf '%s\\n' "\$*" >> '{$this->dir}/arguments'
            {$report}
            exit {$status}
            SH);
        chmod($this->dir.'/semgrep', 0o755);

        // A stand-in, so the step's `git config --global` cannot reach the
        // real configuration of whoever runs this test.
        file_put_contents($this->dir.'/git', <<<SH
            #!/usr/bin/env bash
            printf '%s\\n' "\$*" >> '{$this->dir}/git-calls'
            SH);
        chmod($this->dir.'/git', 0o755);

        $scan = $this->stepNamed(self::steps('semgrep'), 'Scan');

        [$exit, $output] = $this->runScript((string) ($scan['run'] ?? ''), [
            'BASELINE' => $baseline,
            'GITHUB_WORKSPACE' => '/__w/docs/docs',
            'HOME' => $this->dir,
        ]);

        return [$exit, $output, (string) file_get_contents($this->dir.'/arguments')];
    }

    /** @param  list<array<string, string>>  $results */
    private function writeTaintReport(array $results): void
    {
        file_put_contents($this->dir.'/psalm-taint.sarif', (string) json_encode([
            'version' => '2.1.0',
            'runs' => [['tool' => ['driver' => ['name' => 'Psalm']], 'results' => $results]],
        ]));
    }

    /**
     * Runs the notify job's own script against a stand-in `gh`.
     *
     * @return array{0: int, 1: string, 2: string} the exit code, the output, and every `gh` call
     */
    private function runNotify(string $openIssue): array
    {
        $script = (string) (self::steps('notify')[0]['run'] ?? '');

        file_put_contents($this->dir.'/open', $openIssue);
        file_put_contents($this->dir.'/calls', '');

        file_put_contents($this->dir.'/gh', <<<SH
            #!/usr/bin/env bash
            printf '%s\\n' "\$*" >> '{$this->dir}/calls'
            case "\$*" in
              'label create '*|'issue comment '*|'issue create '*) ;;
              'issue list '*) cat '{$this->dir}/open' ;;
              *) echo "unexpected gh \$*" >&2; exit 2 ;;
            esac
            SH);
        chmod($this->dir.'/gh', 0o755);

        [$exit, $output] = $this->runScript($script, [
            'GITHUB_REPOSITORY' => self::REPOSITORY,
            'GH_TOKEN' => 'not-a-token',
            'RUN_URL' => 'https://github.com/'.self::REPOSITORY.'/actions/runs/42',
        ]);

        return [$exit, $output, (string) file_get_contents($this->dir.'/calls')];
    }
}
