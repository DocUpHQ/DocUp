<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Assurance;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * 🛑 §9.3.6 (CI-11): secret scanning that runs, fails on a
 * finding, and cannot be quietly widened.
 *
 * Before CI-11 the only credential checks were the weekly scanners'
 * secret rules (Semgrep's, and Trivy's, which does not fail the run), over the
 * current tree. No pull request was scanned, and no commit in the history.
 * The 2026-12-10 review ran a full-history scan by hand and found the abuse
 * corpus invisible to it: `.gitattributes` marked the corpus `-diff`, so `git
 * log -p` printed "Binary files differ" where the content should have been.
 * These assertions keep the fix from being undone one quiet edit at a time:
 * the triggers, the scan's exit status, the attribute override, and the
 * allowlist's shape.
 *
 * Neither this file nor `.gitleaks.toml` holds a credential-shaped value. The
 * allowlist names the commits that added each fixture, never the value,
 * because every copy of a credential-shaped string is one more finding: GitHub
 * push protection refused the first draft of `.gitleaks.toml`, which copied
 * each fake credential in.
 */
final class SecretScanTest extends TestCase
{
    /** When the issue is opened: a failed or a cancelled scan, never on a pull request. */
    private const string NOTIFY_WHEN = '${{ !cancelled() && github.event_name != \'pull_request\' && (contains(needs.*.result, \'failure\') || contains(needs.*.result, \'cancelled\')) }}';

    private const string ROOT = __DIR__.'/../../..';

    private const string WORKFLOW = self::ROOT.'/.github/workflows/secret-scan.yml';

    private const string CONFIG = self::ROOT.'/.gitleaks.toml';

    /** The keys an allowlist entry may have. Anything else is a way to widen it. */
    private const array ENTRY_KEYS = ['description', 'condition', 'targetRules', 'paths', 'commits'];

    /**
     * 🛑 Every pull request, with no `paths:` filter, and every week. A workflow
     * that does not run cannot be a required check, and a credential can be in
     * any file.
     */
    public function test_it_scans_every_pull_request_and_the_history_every_week(): void
    {
        /** @var array<string, mixed> $on */
        $on = self::workflow()['on'];

        $this->assertArrayHasKey('pull_request', $on, 'pull requests are not scanned');
        $this->assertArrayNotHasKey('pull_request_target', $on, 'a scan of untrusted code must not run with the base branch\'s token');

        /** @var array<string, mixed>|null $pullRequest */
        $pullRequest = $on['pull_request'];

        foreach (['paths', 'paths-ignore'] as $filter) {
            $this->assertArrayNotHasKey($filter, $pullRequest ?? [], "a `{$filter}:` filter means some pull requests are never scanned, and the check cannot be required");
        }

        /** @var list<array{cron: string}> $schedule */
        $schedule = $on['schedule'] ?? [];

        $this->assertNotEmpty($schedule, 'the history is never scanned again, so a new rule never reaches an old commit');
        $this->assertMatchesRegularExpression('/^\d{1,2} \d{1,2} \* \* [0-6]$/', $schedule[0]['cron'], 'the history scan is not weekly');
    }

    /**
     * 🛑 A pull request's commits are scanned one by one, from its base to its
     * head, with the base branch's allowlist. A change cannot add an entry for
     * its own credential and pass.
     */
    public function test_a_pull_request_is_scanned_commit_by_commit_against_the_base_allowlist(): void
    {
        $job = self::job('pull-request');
        $script = self::script($job);

        $this->assertSame("github.event_name == 'pull_request'", $job['if'] ?? null);
        $this->assertSame(0, self::checkoutDepth($job), 'a shallow checkout has neither the base nor the commits between');

        /** @var array{env: array<string, string>} $step */
        $step = self::scanStep($job);

        $this->assertSame('${{ github.event.pull_request.base.sha }}', $step['env']['BASE']);
        $this->assertSame('${{ github.event.pull_request.head.sha }}', $step['env']['HEAD']);

        $this->assertStringContainsString('--log-opts="--full-history --diff-filter=tuxdb ${BASE}..${HEAD}"', $script);
        $this->assertStringContainsString('git show "${BASE}:.gitleaks.toml" > "$RUNNER_TEMP/gitleaks/gitleaks.toml"', $script);
        $this->assertStringContainsString('--config /config/gitleaks.toml', $script);
        $this->assertStringNotContainsString('--config .gitleaks.toml', $script, 'the pull request would be judged by its own allowlist');
    }

    /**
     * 🛑 The weekly scan reads every commit on every branch and tag: gitleaks'
     * own default, `git log -p --all`, which any `--log-opts` would replace.
     */
    public function test_the_weekly_scan_reads_every_ref(): void
    {
        $job = self::job('history');
        $script = self::script($job);

        $this->assertSame("github.event_name != 'pull_request'", $job['if'] ?? null);
        $this->assertSame(0, self::checkoutDepth($job), 'a shallow checkout is not the history');
        $this->assertDoesNotMatchRegularExpression('/--log-opts[= ]/', $script, '--log-opts replaces --all, and the scan would read less than every ref');
        $this->assertStringContainsString('--config .gitleaks.toml', $script);
    }

    /**
     * 🛑 Both scans fail the job on a finding, and nothing in the job can turn
     * that into a pass: not the exit code, not an inline `gitleaks:allow`
     * comment, not a `.gitleaksignore`.
     */
    public function test_a_finding_fails_both_scans(): void
    {
        foreach (['pull-request', 'history'] as $id) {
            $job = self::job($id);
            $script = self::script($job);

            $this->assertArrayNotHasKey('continue-on-error', $job, "{$id}: continue-on-error turns a finding into a pass");

            foreach (self::steps($job) as $step) {
                $this->assertArrayNotHasKey('continue-on-error', $step, "{$id}: continue-on-error on a step turns a finding into a pass");
            }

            $this->assertStringContainsString('--exit-code 1', $script, "{$id}: a finding must exit non-zero");
            $this->assertStringContainsString('|| status=$?', $script);
            $this->assertStringContainsString('exit "$status"', $script, "{$id}: the scan's status is not the step's");
            $this->assertStringContainsString('--ignore-gitleaks-allow', $script, "{$id}: a `gitleaks:allow` comment beside a credential would silence it");
            $this->assertStringContainsString('if [ -e .gitleaksignore ]; then', $script, "{$id}: gitleaks obeys a .gitleaksignore that nothing checks");
            $this->assertStringContainsString('--redact', $script, "{$id}: a finding would print the credential into a public log");

            foreach (['|| true', '--exit-code 0', '--exit-code=0', '--baseline-path', '--no-fail'] as $escape) {
                $this->assertStringNotContainsString($escape, $script, "{$id}: `{$escape}` lets a finding pass");
            }
        }
    }

    /**
     * 🛑 CI-11: `-diff` hid the corpus from the scan. Each scan resets `diff`
     * for every path in `$GIT_DIR/info/attributes`, which outranks any
     * `.gitattributes`, and does so before gitleaks reads a line.
     */
    public function test_no_attribute_can_hide_a_file_from_the_scan(): void
    {
        foreach (['pull-request', 'history'] as $id) {
            $script = self::script(self::job($id));

            $override = strpos($script, "printf '* !diff\\n' >> .git/info/attributes");
            $scan = strpos($script, 'docker run');

            $this->assertNotFalse($override, "{$id}: a `-diff` attribute would hide a file's lines from the scan");
            $this->assertNotFalse($scan);
            $this->assertLessThan($scan, $override, "{$id}: the attributes are reset after the scan has read the history");
        }
    }

    /**
     * 🛑 The scanner is gitleaks' release image pinned by digest, the same one
     * in both scans, run with no network. The scanned text cannot issue
     * workflow commands while it prints (CI-17).
     */
    public function test_the_scanner_is_pinned_offline_and_cannot_issue_workflow_commands(): void
    {
        $images = [];

        foreach (['pull-request', 'history'] as $id) {
            $script = self::script(self::job($id));

            $this->assertSame(1, preg_match('#ghcr\.io/gitleaks/gitleaks:v\d+\.\d+\.\d+@sha256:[0-9a-f]{64}#', $script, $image), "{$id}: the gitleaks image is not pinned by digest");
            $images[] = $image[0] ?? '';

            $this->assertStringContainsString('docker run --rm --network none', $script, "{$id}: the scanner needs no network and gets none");
            $this->assertStringContainsString('-v "$PWD:/repo:ro"', $script, "{$id}: the scanner can write to the checkout");

            $stop = strpos($script, 'echo "::stop-commands::${token}"');
            $scan = strpos($script, 'docker run');
            $resume = strpos($script, 'echo "::${token}::"');

            $this->assertNotFalse($stop, "{$id}: the findings are printed with workflow commands on");
            $this->assertNotFalse($scan);
            $this->assertNotFalse($resume);
            $this->assertLessThan($scan, $stop);
            $this->assertGreaterThan($scan, $resume);
            $this->assertStringContainsString('token="$(openssl rand -hex 16)"', $script, "{$id}: a fixed token can be guessed and printed by the scanned text");
        }

        $this->assertCount(1, array_unique($images), 'the two scans run different gitleaks releases');
    }

    /**
     * 🛑 RM-731 (§9.3.6): both scans read each merge's own resolution. `git
     * log -p` prints nothing for a merge, so a credential pasted while
     * resolving a conflict passed the pull request scan and every weekly
     * scan after it.
     */
    public function test_both_scans_read_what_each_merge_resolution_changed(): void
    {
        foreach (['pull-request' => '"${BASE}..${HEAD}"', 'history' => '--all'] as $id => $range) {
            $script = self::script(self::job($id));

            $this->assertStringContainsString("git log --merges --diff-merges=remerge -p --format='commit %H' {$range} > \"\$RUNNER_TEMP/merges.patch\"", $script, "{$id}: merge resolutions are not scanned");
            $this->assertStringContainsString('< "$RUNNER_TEMP/merges.patch"', $script, "{$id}: the merge patch never reaches gitleaks");

            $stdin = strpos($script, ' stdin --config ');
            $this->assertNotFalse($stdin, "{$id}: gitleaks does not read the merge patch");
            $this->assertLessThan(strpos($script, 'echo "::${token}::"'), $stdin, "{$id}: the merge findings print with workflow commands on");
            $this->assertSame(substr_count($script, 'docker run'), substr_count($script, 'docker run --rm --network none') + substr_count($script, 'docker run --rm -i --network none'), "{$id}: a scanner has the network");
        }
    }

    /** 🛑 A failing scheduled scan opens or updates an issue, so a person hears of it. */
    public function test_a_failing_history_scan_opens_or_updates_an_issue(): void
    {
        $notify = self::job('notify');

        $this->assertSame(['history'], $notify['needs'] ?? null);
        // A job that ran out of time is cancelled, not failed (RM-777, B46-4).
        $this->assertSame(self::NOTIFY_WHEN, $notify['if'] ?? null);
        $this->assertSame(['issues' => 'write'], $notify['permissions'] ?? null);

        $script = self::script($notify);

        $this->assertStringContainsString('gh issue create', $script);
        $this->assertStringContainsString('gh issue comment', $script);
    }

    /**
     * 🛑 The allowlist extends gitleaks' rules and removes none of them, and it
     * never holds a value. Every entry is narrow: commit, path and rule must
     * all match, the path is one exact file under tests/, and each commit is a
     * full SHA. A credential added to one of these files later is in a commit
     * no entry names, so it still fails.
     */
    public function test_every_allowlist_entry_is_one_file_its_commits_and_named_rules(): void
    {
        $config = self::config();

        $this->assertSame(['useDefault' => true], $config['tables']['extend'] ?? null, 'the allowlist must extend the default rules and disable none');
        $this->assertSame(['extend'], array_keys($config['tables']), 'a table other than [extend] can add a rule or a global allowlist');
        $this->assertSame([], array_diff(array_keys($config['root']), ['title']), 'a top-level key other than the title changes how the rules load');
        $this->assertNotEmpty($config['allowlists'], 'the history has credential-shaped fixtures, so an empty allowlist fails the weekly scan');

        foreach ($config['allowlists'] as $i => $entry) {
            $where = "allowlist #{$i}";

            // `regexes` and `stopwords` hold a value, and a credential-shaped
            // value copied here is one more copy of it; `regexTarget` changes
            // what a value is matched against.
            $this->assertSame([], array_diff(array_keys($entry), self::ENTRY_KEYS), "{$where}: only description, condition, targetRules, paths and commits are allowed (no regexes, stopwords or regexTarget)");
            $description = $entry['description'] ?? '';
            $this->assertIsString($description);
            $this->assertNotSame('', $description, "{$where}: says nothing about why it exists");
            $this->assertDoesNotMatchRegularExpression('/\S{20,}/', $description, "{$where}: the description holds a run that could be a credential; describe the fixture, do not quote it");
            $this->assertSame('AND', $entry['condition'] ?? null, "{$where}: without AND, a path alone or a commit alone passes");

            $rules = self::stringList($entry, 'targetRules', $where);
            $paths = self::stringList($entry, 'paths', $where);
            $commits = self::stringList($entry, 'commits', $where);

            $this->assertNotEmpty($rules, "{$where}: applies to every rule");
            $this->assertCount(1, $paths, "{$where}: names more or fewer than one file");
            $this->assertNotEmpty($commits, "{$where}: a path with no commit is the whole file, in every commit");
            $this->assertTrue(self::isAnchoredLiteral($paths[0]), "{$where}: `{$paths[0]}` is not one exact path between ^ and \$");
            $this->assertStringStartsWith('tests/', self::literal($paths[0]), "{$where}: a credential-shaped value outside tests/ is a finding, not a fixture");

            foreach ($commits as $commit) {
                $this->assertMatchesRegularExpression('/\A[0-9a-f]{40}\z/', $commit, "{$where}: `{$commit}` is not a full commit SHA, and a short one can name more than one commit");
            }
        }
    }

    /** The repository has no `.gitleaksignore`, which gitleaks would obey. */
    public function test_there_is_no_gitleaksignore(): void
    {
        $this->assertFileDoesNotExist(self::ROOT.'/.gitleaksignore');
    }

    /**
     * 🛑 CI-11: the corpus keeps `-text`, so no byte of a hostile fixture is
     * normalised, and loses `-diff`, so its additions are read. No path is
     * marked `-diff`, and `binary` is kept to file extensions.
     */
    public function test_the_abuse_corpus_is_byte_exact_and_visible_in_a_diff(): void
    {
        $lines = file(self::ROOT.'/.gitattributes', FILE_IGNORE_NEW_LINES);
        $this->assertIsArray($lines);

        $corpus = null;

        foreach ($lines as $line) {
            $line = trim($line);

            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            $fields = preg_split('/\s+/', $line);
            $this->assertIsArray($fields);

            $this->assertNotContains('-diff', $fields, "`{$line}` hides a file's lines from every diff, and from the people reading one");

            if (in_array('binary', $fields, true)) {
                $this->assertMatchesRegularExpression('/^\*\.[a-z0-9]+$/', $fields[0], "`{$line}` marks a path binary by location, not by what the file is");
            }

            if ($fields[0] === 'tests/Fixtures/AbuseCorpus/**') {
                $corpus = $fields;
            }
        }

        $this->assertNotNull($corpus, 'the abuse corpus has no attribute line');
        $this->assertContains('-text', $corpus, 'normalising a byte of a hostile fixture turns an attack case into a passing test (§9.4)');
    }

    /**
     * Whether `$pattern` is `^…$` around one literal string: every regex
     * metacharacter escaped, and no class, group or quantifier. Such a pattern
     * matches exactly one string. `\n` is allowed, because a match can span
     * lines.
     */
    private static function isAnchoredLiteral(string $pattern): bool
    {
        return preg_match('/\A\^(?:[^\\\\.+*?()|\[\]{}^$]|\\\\[\\\\.+*?()|\[\]{}^$n])+\$\z/', $pattern) === 1;
    }

    /** The one string an anchored literal pattern matches. */
    private static function literal(string $pattern): string
    {
        return (string) preg_replace_callback(
            '/\\\\(.)/',
            static fn (array $m): string => $m[1] === 'n' ? "\n" : $m[1],
            substr($pattern, 1, -1),
        );
    }

    /**
     * @param  array<string, string|bool|list<string>>  $entry
     * @return list<string>
     */
    private static function stringList(array $entry, string $key, string $where): array
    {
        $value = $entry[$key] ?? null;

        self::assertIsArray($value, "{$where}: has no {$key}");

        return $value;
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

        self::assertArrayHasKey($id, $workflow['jobs'], "secret-scan.yml has no `{$id}` job");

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

    /**
     * @param  array<string, mixed>  $job
     * @return array<string, mixed> the step that runs gitleaks
     */
    private static function scanStep(array $job): array
    {
        foreach (self::steps($job) as $step) {
            if (is_string($step['run'] ?? null) && str_contains($step['run'], 'gitleaks')) {
                return $step;
            }
        }

        self::fail('no step runs gitleaks');
    }

    /** @param  array<string, mixed>  $job */
    private static function script(array $job): string
    {
        return implode("\n", array_map(
            static fn (array $step): string => is_string($step['run'] ?? null) ? $step['run'] : '',
            self::steps($job),
        ));
    }

    /** @param  array<string, mixed>  $job */
    private static function checkoutDepth(array $job): ?int
    {
        foreach (self::steps($job) as $step) {
            if (is_string($step['uses'] ?? null) && str_starts_with($step['uses'], 'actions/checkout@')) {
                /** @var array{fetch-depth?: int} $with */
                $with = $step['with'] ?? [];

                return $with['fetch-depth'] ?? null;
            }
        }

        return null;
    }

    /**
     * Reads `.gitleaks.toml` as the small subset of TOML it is written in, and
     * fails on anything outside that subset rather than guessing: a construct
     * this reader does not know is one nobody has reviewed here.
     *
     * @return array{root: array<string, string|bool|list<string>>, tables: array<string, array<string, string|bool|list<string>>>, allowlists: list<array<string, string|bool|list<string>>>}
     */
    private static function config(): array
    {
        $lines = file(self::CONFIG, FILE_IGNORE_NEW_LINES);
        self::assertIsArray($lines, '.gitleaks.toml is missing');

        $root = [];
        $tables = [];
        $allowlists = [];
        $section = null;

        for ($n = 0, $count = count($lines); $n < $count; $n++) {
            $line = trim($lines[$n]);

            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            if ($line === '[[allowlists]]') {
                $allowlists[] = [];
                $section = '[[allowlists]]';

                continue;
            }

            if (preg_match('/^\[([A-Za-z.]+)\]$/', $line, $m) === 1) {
                $section = $m[1];
                $tables[$section] = [];

                continue;
            }

            if (preg_match('/^([A-Za-z]+)\s*=\s*(.+)$/', $line, $m) !== 1) {
                self::fail(".gitleaks.toml line {$n}: `{$line}` is outside the TOML this test reads");
            }

            [, $key, $raw] = $m;

            if ($raw === '[') {
                $value = [];

                while (++$n < $count && trim($lines[$n]) !== ']') {
                    $value[] = self::tomlString(rtrim(trim($lines[$n]), ','), $n);
                }
            } elseif (str_starts_with($raw, '[') && str_ends_with($raw, ']')) {
                $value = array_map(
                    static fn (string $item): string => self::tomlString(trim($item), $n),
                    preg_split("/,(?=\\s*(?:'''|\"))/", substr($raw, 1, -1)) ?: [],
                );
            } elseif ($raw === 'true' || $raw === 'false') {
                $value = $raw === 'true';
            } else {
                $value = self::tomlString($raw, $n);
            }

            if ($section === '[[allowlists]]') {
                $allowlists[array_key_last($allowlists)][$key] = $value;
            } elseif ($section !== null) {
                $tables[$section][$key] = $value;
            } else {
                $root[$key] = $value;
            }
        }

        return ['root' => $root, 'tables' => $tables, 'allowlists' => $allowlists];
    }

    /** One TOML string: `'''literal'''`, or `"basic"` with no escapes in it. */
    private static function tomlString(string $raw, int $line): string
    {
        if (preg_match("/^'''(.*)'''$/", $raw, $m) === 1 || preg_match('/^"([^"\\\\]*)"$/', $raw, $m) === 1) {
            return $m[1];
        }

        self::fail(".gitleaks.toml line {$line}: `{$raw}` is not a string this test reads");
    }
}
