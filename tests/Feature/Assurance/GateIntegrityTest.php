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
 * 🛑 The gate is still the gate (Phase 39, CI-14).
 *
 * The `thresholds` job compared four numbers, and nothing noticed a job or a
 * step removed, a step allowed to fail, or the architecture step gone. This
 * holds what a number cannot:
 *
 * - every job is still there, reporting the check names the ruleset on
 *   `main` requires (CI-01), so a removed or renamed job is a red test here
 *   rather than a required check that stops reporting;
 * - the steps that decide each job still run the commands they ran, whole
 *   and in order, and nothing lets a step pass when its command fails:
 *   `continue-on-error`, `|| true`, `set +e`, an early `exit 0`, a shell
 *   without `-e`, a condition on the step, or a condition or `needs` on the
 *   job, because a skipped required check reads as a passing one;
 * - the gate runs on every pull request and every push to `main`, with no
 *   path filter, and holds read access only;
 * - the baseline runs on the PHP floor and on the PHP the images ship
 *   (CI-19);
 * - the `thresholds` job's own script fails a lowered floor and a raised
 *   ceiling, run here with a stand-in `git`.
 *
 * 🛑 The limit, plainly. A pull request that weakens the gate can edit this
 * test in the same diff, and on that pull request both run as it wrote them.
 * What stops it is the ruleset on `main` requiring these checks by name with
 * no bypass (CI-01), and a reader who treats a change to this file as a
 * change to the gate. This makes the accidental and the casual weakening
 * fail; it cannot make a deliberate one impossible. Pinned lines are compared
 * whole, but a step can still be neutralised by something added before them
 * that these rules do not anticipate.
 */
final class GateIntegrityTest extends TestCase
{
    private const string ROOT = __DIR__.'/../../..';

    private const string WORKFLOW = self::ROOT.'/.github/workflows/gate.yml';

    private const string THRESHOLDS = 'Compare thresholds against the base branch';

    /**
     * Every job, and the check names it reports. These are the names the
     * ruleset on `main` must require (CI-01): a check renamed here has to be
     * renamed there, or the ruleset waits on a name nothing reports.
     *
     * @var array<string, list<string>>
     */
    private const array CHECKS = [
        'baseline' => ['baseline gate (8.4)', 'baseline gate (8.5)'],
        'thresholds' => ['gate thresholds did not decrease'],
        'data-classification' => ['every column is classified'],
        'asvs' => ['the ASVS matrix is complete and every citation resolves'],
        'corpus' => ['the abuse corpus still defends what it claims'],
        'dco' => ['every commit is signed off'],
        'edge' => ['edge driver (caddy-intercept)', 'edge driver (nginx-accel)'],
        'sandbox' => ['build sandbox and its exit criteria'],
        'mutation' => ['mutation score on changed domain code'],
        'ldap' => ['LDAP against a real OpenLDAP'],
        'oidc' => ['OIDC against a real Keycloak'],
        'meilisearch' => ['Meilisearch runs the identical suite'],
        'tls' => ['TLS automation and certificate sources'],
        'restore-drill' => ['the backup restores'],
    ];

    /**
     * The jobs that run on pull requests only, because each compares a pull
     * request with its base. On a push there is no base to compare with.
     *
     * @var list<string>
     */
    private const array PULL_REQUEST_ONLY = ['thresholds', 'dco'];

    /**
     * The steps that decide each job, and the lines each must still run, in
     * this order, compared whole after comments are dropped, continuation
     * lines joined and whitespace collapsed. An empty list holds only that
     * the step is there and unconditional; its behaviour is tested elsewhere
     * (the thresholds step below, the sign-off step in SignOffCheckTest).
     *
     * @var array<string, array<string, list<string>>>
     */
    private const array DECISIVE = [
        'baseline' => [
            'Install dependencies' => ['composer install --no-interaction --prefer-dist --no-progress'],
            'Code style (Pint)' => ['./vendor/bin/pint --test'],
            'Static analysis, level 8 repo-wide' => ['./vendor/bin/phpstan analyse --no-progress --memory-limit=1G'],
            'Static analysis, level 9 on the strict namespaces' => ['./vendor/bin/phpstan analyse -c phpstan-strict.neon --no-progress --memory-limit=1G'],
            'Build the front end' => ['npm ci', 'npm run build'],
            'Accessibility (axe, WCAG 2.2 AA)' => ['npm run axe'],
            'Chrome runtime (closed shadow root, keyboard, RTL)' => ['npm run test:js'],
            'Harden the audit log' => ['mysql -h 127.0.0.1 -u root docup_test < deploy/mysql/init/10-audit-append-only.sql'],
            'Architecture invariants' => ['./vendor/bin/pest --testsuite=Arch'],
            'Tests' => [
                'set -o pipefail',
                'if php artisan test --colors=never 2>&1 | tee /tmp/tests.log; then',
                'exit 0',
                'fi',
                'exit 1',
            ],
            'Dependency audit' => ['composer audit --locked --abandoned=fail'],
        ],
        'thresholds' => [
            self::THRESHOLDS => [],
        ],
        'data-classification' => [
            'Migrate and check column coverage' => ['php artisan migrate --force', 'php artisan docup:classify --check'],
        ],
        'asvs' => [
            'Every targeted requirement maps to evidence' => ['php artisan docup:asvs --check'],
            'The matrix test' => ['./vendor/bin/pest tests/Feature/Assurance/AsvsMatrixTest.php'],
            'The published page regenerates from the matrix' => [
                'php artisan docup:asvs --json > /tmp/asvs.json',
                'test -s /tmp/asvs.json',
                './vendor/bin/pest tests/Feature/Docs/AssurancePageTest.php',
            ],
        ],
        'corpus' => [
            'Run every test that defends a corpus case' => [
                'set -euo pipefail',
                'grep -rl \'AbuseCorpus\' tests --include=\'*.php\' | grep -v \'^tests/Support/\' | sort',
                'if [ "${#drivers[@]}" -lt 20 ]; then',
                'exit 1',
                './vendor/bin/pest --colors=never "${drivers[@]}"',
            ],
        ],
        'dco' => [
            'Check sign-off on each commit' => [],
        ],
        'edge' => [
            'Verify the handoff through the real edge (SPEC 18.18)' => [
                'SEED_CMD=\'docker compose -f ${{ matrix.compose }} exec -T app php deploy/seed-edge-fixture.php\' bash deploy/verify-edge.sh \'${{ matrix.base }}\' docup-docs.localhost \'${{ matrix.driver }}\'',
            ],
            'Private-asset containment self-test (SPEC 8.12.22)' => [
                'DOCUP_CONTAINMENT_BASE=\'${{ matrix.base }}\' ARTISAN=\'docker compose -f ${{ matrix.compose }} exec -T app php artisan\' sh deploy/containment-self-test.sh',
            ],
        ],
        'sandbox' => [
            'The Sphinx image is within its stated size ceiling' => [
                'set -euo pipefail',
                'ceiling=$((400 * 1024 * 1024))',
                'actual=$(docker save docup/build-sphinx:1 | gzip -6 | wc -c)',
                'if [ "$actual" -gt "$ceiling" ]; then',
                'exit 1',
            ],
            'Start the runner, which runs the §8.5.12 self-test' => [
                'set -euo pipefail',
                'sudo env "PATH=$PATH" "DB_HOST=${DB_HOST}" "DB_DATABASE=${DB_DATABASE}" "DOCUP_WORKSPACE_ROOT=${DOCUP_WORKSPACE_ROOT}" "DOCUP_RUNNER_SPOOL=${DOCUP_RUNNER_SPOOL}" "DOCUP_SANDBOX_NETWORK=${DOCUP_SANDBOX_NETWORK}" "DOCUP_BUILD_ISOLATION=${DOCUP_BUILD_ISOLATION}" "DOCUP_SANDBOX_EGRESS=${DOCUP_SANDBOX_EGRESS}" "DOCUP_CGROUP_ROOT=${DOCUP_CGROUP_ROOT}" php artisan docup:runner --once',
                'test -f /var/lib/docup/spool/self-test.json',
                'grep -q \'"passed":true\' /var/lib/docup/spool/self-test.json',
            ],
            'Phase 07 and Phase 09 exit criteria, and the end-to-end build' => [
                'set -o pipefail',
                'sudo env "PATH=$PATH" "DB_HOST=${DB_HOST}" "DB_DATABASE=${DB_DATABASE}" "DOCUP_WORKSPACE_ROOT=${DOCUP_WORKSPACE_ROOT}" "DOCUP_RUNNER_SPOOL=${DOCUP_RUNNER_SPOOL}" "DOCUP_SANDBOX_NETWORK=${DOCUP_SANDBOX_NETWORK}" "DOCUP_BUILD_ISOLATION=${DOCUP_BUILD_ISOLATION}" "DOCUP_SANDBOX_EGRESS=${DOCUP_SANDBOX_EGRESS}" "DOCUP_CGROUP_ROOT=${DOCUP_CGROUP_ROOT}" "DOCUP_E2E=${DOCUP_E2E}" "NO_COLOR=${NO_COLOR}" ./vendor/bin/pest tests/Feature/Builds --colors=never 2>&1 | tee /tmp/sandbox.log',
            ],
        ],
        'mutation' => [
            'SPEC 9.4\'s mutation score' => [
                'set -o pipefail',
                'echo (int) config("docup.gates.security_critical.mutation_min_score");\'',
                'if [ -z "$min" ] || [ "$min" -lt 1 ]; then',
                'exit 1',
                './vendor/bin/pest --mutate --covered-only --min="$min" --class=\'App\\Auth\\CidrRange,App\\Branding\\ContrastGate,App\\Artifacts\\ChromeInjector,App\\Search\\QueryParser,App\\Search\\SearchRanking,App\\Search\\SearchGenerations\' tests/Feature/InvitationAndTokenTest.php tests/Feature/Providers/ProviderCorpusTest.php tests/Unit/Branding tests/Unit/Artifacts/ChromeInjectorTest.php tests/Feature/Addons/AddonsCorpusTest.php tests/Unit/Search tests/Feature/Search/SearchCorpusTest.php tests/Feature/Search/ExitCriteriaTest.php --colors=never 2>&1 | tee /tmp/mutation.log',
            ],
        ],
        'ldap' => [
            'SPEC 17\'s Phase 26b exit criterion 1, end to end' => [
                'set -o pipefail',
                'docker compose -f compose.yaml -f compose.ldap.yaml exec -T -e DB_DATABASE=docup_test -e DOCUP_LDAP_E2E=1 -e NO_COLOR=1 app ./vendor/bin/pest tests/Feature/Ldap --colors=never',
            ],
        ],
        'oidc' => [
            'Two realms, one browser session (SPEC 17 Phase 24)' => ['set -euo pipefail', 'bash deploy/verify-oidc.sh'],
        ],
        'meilisearch' => [
            'SPEC 17\'s Phase 29 exit criterion 4, on the real engine' => [
                'set -o pipefail',
                'docker compose -f compose.yaml -f compose.meilisearch.yaml exec -T -e DB_DATABASE=docup_test -e DOCUP_SEARCH_E2E=1 -e NO_COLOR=1 app ./vendor/bin/pest tests/Feature/Search/EngineContractTest.php --colors=never',
            ],
        ],
        'tls' => [
            'Phase 19 exit criteria' => [
                'set -o pipefail',
                'docker compose -f compose.yaml -f compose.tls.yaml exec -T -e DOCUP_E2E=1 -e NO_COLOR=1 app ./vendor/bin/pest tests/Feature/Tls tests/Unit/Tls --colors=never 2>&1 | tee /tmp/tls.log',
            ],
            'The edge upgrades plaintext to HTTPS' => [
                'set -euo pipefail',
                'if [ "$code" != "308" ] || [ "$location" != "https://docs.example.com/" ]; then',
                'exit 1',
            ],
        ],
        'restore-drill' => [
            'Seed an installation' => [
                'set -euo pipefail',
                'DOCUP_RELEASE=1.0.0 php artisan docup:upgrade --strict',
                'php artisan db:seed --force',
            ],
            'Back it up' => [
                'set -euo pipefail',
                'php artisan docup:backup --destination=/tmp/drill/backup --checksums',
                'test -s /tmp/drill/backup/checksums.sha256',
            ],
            'Restore into the second schema and a fresh artifact root' => [
                'set -euo pipefail',
                'php artisan docup:restore --source=/tmp/drill/backup --confirm',
            ],
            '🛑 The append-only controls came back' => [
                'set -euo pipefail',
                'if [ "$triggers" -ne 4 ]; then',
                'exit 1',
            ],
            '🛑 Every table is identical, and there are tables' => [
                'set -euo pipefail',
                'if [ "$tables" -lt 90 ]; then',
                'exit 1',
                'test "$mismatched" -eq 0',
            ],
            '🛑 Every artifact byte is identical' => [
                'set -euo pipefail',
                'diff -r /tmp/drill/artifacts /tmp/drill/restored-artifacts',
                'diff -r /tmp/drill/theme /tmp/drill/restored-theme',
                'cmp /tmp/drill/artifacts/demo/en/latest/_static/binary.bin /tmp/drill/restored-artifacts/demo/en/latest/_static/binary.bin',
            ],
            'The pre-flight refuses a tampered archive' => [
                'set -euo pipefail',
                'if php artisan docup:restore --source=/tmp/drill/backup; then',
                'exit 1',
            ],
        ],
    ];

    /**
     * Ways a script lets a failing command pass. A step that only collects
     * logs after a failure (`if: failure()`) may use them; nothing else may.
     *
     * @var array<string, string>
     */
    private const array MASKS = [
        '/\|\|\s*(?:true\b|:(?=\s|;|\)|$))/' => '`|| true`',
        '/\|\|\s*exit\s+0\b/' => '`|| exit 0`',
        '/\bset\s+\+[a-z]*e/' => '`set +e`',
        '/\bset\s+\+o\s+(?:errexit|pipefail)\b/' => '`set +o`',
    ];

    private string $fixtures;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fixtures = sys_get_temp_dir().'/docup-thresholds-'.bin2hex(random_bytes(6));
        mkdir($this->fixtures.'/bin', 0o755, true);
    }

    protected function tearDown(): void
    {
        self::remove($this->fixtures);

        parent::tearDown();
    }

    /** 🛑 Every job is still there, under the check names the ruleset requires. */
    public function test_every_job_reports_the_checks_the_ruleset_requires(): void
    {
        $reported = [];

        foreach (self::jobs() as $id => $job) {
            $reported[$id] = self::checkNames($job);
        }

        $this->assertSame(self::CHECKS, $reported, 'a job was added, removed or renamed; the ruleset on `main` requires checks by name (CI-01)');
    }

    /** 🛑 The steps that decide each job still run what they ran, unconditionally. */
    public function test_the_decisive_steps_still_run_what_they_did(): void
    {
        foreach (self::DECISIVE as $id => $decisive) {
            foreach ($decisive as $name => $required) {
                $step = self::step($id, $name);

                $this->assertArrayNotHasKey('if', $step, "`{$id}` / `{$name}` runs only on a condition");

                $lines = self::lines((string) ($step['run'] ?? ''));
                $from = 0;

                foreach ($required as $line) {
                    $at = array_search($line, array_slice($lines, $from), true);

                    $this->assertIsInt($at, "`{$id}` / `{$name}` no longer runs, in this order:\n  {$line}\nIt runs:\n  ".implode("\n  ", $lines));
                    $from += $at + 1;
                }
            }
        }
    }

    /**
     * 🛑 Nothing lets a job or a step pass when its command fails, and
     * nothing can skip a job: a skipped required check reads as a pass.
     */
    public function test_nothing_in_the_gate_can_pass_by_failing_quietly(): void
    {
        $workflow = self::workflow();

        $this->assertArrayNotHasKey('defaults', $workflow, 'a default shell can drop `-e` from every step');

        foreach (self::jobs() as $id => $job) {
            foreach (['continue-on-error', 'defaults', 'needs'] as $key) {
                $this->assertArrayNotHasKey($key, $job, "job `{$id}` sets `{$key}`");
            }

            $this->assertSame('ubuntu-latest', $job['runs-on'] ?? null, "job `{$id}` runs somewhere else");
            $this->assertSame(
                in_array($id, self::PULL_REQUEST_ONLY, true) ? "github.event_name == 'pull_request'" : null,
                $job['if'] ?? null,
                "job `{$id}` runs on a condition it did not have",
            );

            foreach (self::steps($id) as $index => $step) {
                $label = "`{$id}` / `".($step['name'] ?? $step['uses'] ?? "step {$index}").'`';

                $this->assertArrayNotHasKey('continue-on-error', $step, "{$label} may fail");
                $this->assertArrayNotHasKey('shell', $step, "{$label} picks its own shell, which can run without `-e`");

                $diagnostic = ($step['if'] ?? null) === 'failure()';

                $this->assertTrue(! isset($step['if']) || $diagnostic, "{$label} runs only on a condition");

                if ($diagnostic) {
                    continue;
                }

                // How deep in an `if`, a loop, a `case` or a function each line
                // sits, read roughly: quoted text dropped, then keywords in
                // command position counted.
                $depth = 0;

                foreach (self::lines((string) ($step['run'] ?? '')) as $line) {
                    foreach (self::MASKS as $pattern => $mask) {
                        $this->assertDoesNotMatchRegularExpression($pattern, $line, "{$label} masks a failure with {$mask}: {$line}");
                    }

                    // A successful exit is fine inside a branch or a loop that
                    // decided on it. At the top of a script it ends the step
                    // green before the step has checked anything.
                    if ($depth === 0) {
                        $this->assertDoesNotMatchRegularExpression('/^(?:exit|return)(?: 0)?$/', $line, "{$label} ends early with success");
                    }

                    $code = (string) preg_replace(['/\'[^\']*\'/', '/"(?:[^"\\\\]|\\\\.)*"/'], "''", $line);
                    $depth += preg_match_all('/(?:^|[;&|(]\s*)(?:if|for|while|until|case)\b|\{$/', $code)
                        - preg_match_all('/(?:^|[;&|]\s*)(?:fi|done|esac)\b|^\}/', $code);
                }
            }
        }
    }

    /** 🛑 The gate runs on every change, with no path filter, and holds read access only. */
    public function test_the_gate_runs_on_every_change_with_read_access_only(): void
    {
        $workflow = self::workflow();

        $this->assertSame([
            'push' => ['branches' => ['main']],
            'pull_request' => null,
            'workflow_dispatch' => null,
            'workflow_call' => null,
        ], $workflow['on'] ?? null, 'the gate no longer runs on every pull request and every push to `main`');

        $this->assertSame(['contents' => 'read'], $workflow['permissions'] ?? null);

        foreach (self::jobs() as $id => $job) {
            $this->assertArrayNotHasKey('permissions', $job, "job `{$id}` widens the gate's permissions");
        }
    }

    /**
     * No script expands a value from outside the repository: only matrix
     * values, which the workflow itself defines, appear as `${{ }}` in a
     * `run:`. Anything else is passed through `env:` (CI-09's rule).
     */
    public function test_no_script_expands_a_value_from_outside_the_repository(): void
    {
        foreach (array_keys(self::jobs()) as $id) {
            foreach (self::steps($id) as $step) {
                preg_match_all('/\$\{\{(.*?)\}\}/s', (string) ($step['run'] ?? ''), $expressions);

                foreach ($expressions[1] as $expression) {
                    $this->assertMatchesRegularExpression('/^\s*matrix\.[\w-]+\s*$/', $expression, "job `{$id}` expands `{$expression}` into a script");
                }
            }
        }
    }

    /**
     * 🛑 A flag that turns skips into failures reaches the tests. `sudo`
     * resets the environment, so a flag set on the step stops there unless
     * `sudo env` passes it on, and until Phase 39 the sandbox job's did not.
     */
    public function test_an_e2e_flag_reaches_the_suite_through_sudo(): void
    {
        $checked = 0;

        foreach (self::jobs() as $id => $job) {
            foreach (self::steps($id) as $step) {
                /** @var array<string, mixed> $env */
                $env = [...(array) ($job['env'] ?? []), ...(array) ($step['env'] ?? [])];

                foreach (array_keys($env) as $flag) {
                    if (preg_match('/^DOCUP_\w*E2E$/', (string) $flag) !== 1) {
                        continue;
                    }

                    foreach (self::lines((string) ($step['run'] ?? '')) as $line) {
                        if (str_starts_with($line, 'sudo ') && str_contains($line, 'pest')) {
                            $this->assertStringContainsString('"'.$flag.'=${'.$flag.'}"', $line, "`{$id}` sets {$flag} and runs the suite under `sudo` without it");
                            $checked++;
                        }
                    }
                }
            }
        }

        $this->assertGreaterThan(0, $checked, 'no step runs the suite under `sudo`, so this test reads nothing');
    }

    /**
     * 🛑 The baseline runs on the PHP DocUp promises and on the PHP it ships
     * (CI-19): the floor from composer.json's `php` constraint (ADR 0007),
     * and the version each image is built on. Raising the floor or moving an
     * image to a new PHP changes the matrix in the same commit, or this
     * fails. Every other job that sets PHP up on the runner uses the floor.
     */
    public function test_the_baseline_runs_on_the_floor_and_on_what_the_images_ship(): void
    {
        /** @var array{require: array{php: string}} $composer */
        $composer = json_decode((string) file_get_contents(self::ROOT.'/composer.json'), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(1, preg_match('/^\^(\d+\.\d+)\.\d+$/', $composer['require']['php'], $constraint), 'composer.json\'s `php` constraint is no longer a caret on a patch release');

        $floor = $constraint[1] ?? '';
        $versions = [$floor];

        foreach (['deploy/Dockerfile', 'deploy/Dockerfile.fpm'] as $dockerfile) {
            // `FROM php:8.5-fpm`, `FROM dunglas/frankenphp:1-php8.5`, with or
            // without a digest after the tag.
            preg_match_all('/^FROM\s+(?:--platform=\S+\s+)?\S*?php:?(\d+\.\d+)/mi', (string) file_get_contents(self::ROOT.'/'.$dockerfile), $bases);

            $this->assertNotSame([], $bases[1], "{$dockerfile} no longer builds on an image whose tag names its PHP");
            $versions = [...$versions, ...$bases[1]];
        }

        $baseline = self::jobs()['baseline'];

        /** @var array{matrix?: array{php?: list<string>}} $strategy */
        $strategy = $baseline['strategy'] ?? [];

        $this->assertSame(array_values(array_unique($versions)), $strategy['matrix']['php'] ?? null, 'the baseline does not run on the floor and on the PHP the images ship');

        foreach (self::jobs() as $id => $job) {
            foreach (self::steps($id) as $step) {
                if (! str_starts_with((string) ($step['uses'] ?? ''), 'shivammathur/setup-php@')) {
                    continue;
                }

                /** @var array{php-version?: string} $with */
                $with = $step['with'] ?? [];

                $this->assertSame($id === 'baseline' ? '${{ matrix.php }}' : $floor, $with['php-version'] ?? null, "job `{$id}` sets up a PHP the gate does not hold it to");
            }
        }
    }

    /**
     * 🛑 The suite the gate runs is every test: three directories, nothing
     * excluded, no group left out. A directory dropped here is every test in
     * it skipped, and no skip site would count it.
     *
     * By name, not in order. The order matters for a different reason —
     * Arch runs first, so the architecture presets parse on a small memory
     * base — and `SuiteOrderTest` holds it and names that reason when it
     * fails. Held here as well, one change would fail two tests and the order
     * would have two owners.
     */
    public function test_phpunit_still_runs_every_test_directory(): void
    {
        $phpunit = new \DOMDocument;
        $this->assertTrue($phpunit->load(self::ROOT.'/phpunit.xml'));

        $suites = [];

        foreach ($phpunit->getElementsByTagName('testsuite') as $suite) {
            foreach ($suite->childNodes as $entry) {
                if ($entry instanceof \DOMElement) {
                    $suites[$suite->getAttribute('name')][] = $entry->tagName.' '.trim($entry->textContent);
                }
            }
        }

        ksort($suites);

        $this->assertSame([
            'Arch' => ['directory tests/Arch'],
            'Feature' => ['directory tests/Feature'],
            'Unit' => ['directory tests/Unit'],
        ], $suites);

        $this->assertSame(0, $phpunit->getElementsByTagName('groups')->length, 'phpunit.xml selects or excludes groups');
    }

    /** The step takes the base commit from the environment, not the script. */
    public function test_the_thresholds_step_takes_its_base_from_the_environment(): void
    {
        $step = self::step('thresholds', self::THRESHOLDS);

        $this->assertSame(['BASE' => '${{ github.event.pull_request.base.sha }}'], $step['env'] ?? null);
    }

    /**
     * 🛑 Unchanged, the job passes, and it read every number the gate
     * commits, as config/docup.php and the PHPStan files state them.
     */
    public function test_the_thresholds_job_reads_every_committed_number(): void
    {
        [$exit, $output] = $this->compare(self::tree(), self::tree());

        $this->assertSame(0, $exit, $output);

        $levels = [];

        foreach (['phpstan.neon' => 'floor_phpstan_level', 'phpstan-strict.neon' => 'floor_phpstan_strict_level'] as $file => $key) {
            preg_match('/^ *level: *(\d+) *$/m', self::tree()[$file], $level);
            $levels[$key] = (int) ($level[1] ?? -1);
        }

        $expected = [
            ...$levels,
            'floor_mutation_min_score' => self::committed('mutation_min_score'),
            'floor_corpus_min_cases' => self::committed('corpus_min_cases'),
            'ceiling_phpstan_ignores' => self::committed('phpstan_ignores'),
            'ceiling_psalm_suppressions' => self::committed('psalm_suppressions'),
            'ceiling_psalm_taint_baseline' => self::committed('psalm_taint_baseline'),
            'ceiling_test_skips' => self::committed('test_skips'),
        ];
        ksort($expected);

        [, $head] = explode("--- head ---\n", $output, 2) + [1 => ''];
        preg_match_all('/^(\w+)=(\d+)$/m', $head, $read, PREG_SET_ORDER);

        $numbers = [];

        foreach ($read as [, $key, $value]) {
            $numbers[$key] = (int) $value;
        }
        ksort($numbers);

        $this->assertSame($expected, $numbers);
    }

    /**
     * Moves of one number, and whether the job lets them through.
     *
     * @return iterable<string, array{0: string, 1: int, 2: int, 3: string}>
     */
    public static function moves(): iterable
    {
        yield 'a floor lowered' => ['corpus_min_cases', -1, 1, '::error::gate floor [floor_corpus_min_cases] DECREASED'];
        yield 'a PHPStan level lowered' => ['level', -1, 1, '::error::gate floor [floor_phpstan_level] DECREASED'];
        yield 'a ceiling raised' => ['test_skips', 1, 1, '::error::gate ceiling [ceiling_test_skips] INCREASED'];
        yield 'a floor raised' => ['mutation_min_score', 1, 0, ''];
        yield 'a ceiling lowered' => ['psalm_suppressions', -1, 0, ''];
    }

    /** 🛑 A floor may rise and a ceiling may fall; neither may go the other way. */
    #[DataProvider('moves')]
    public function test_the_thresholds_job_holds_each_number_in_one_direction(string $number, int $by, int $exit, string $error): void
    {
        [$code, $output] = $this->compare(self::tree(), self::moved(self::tree(), $number, $by));

        $this->assertSame($exit, $code, $output);
        $this->assertStringContainsString($error, $output);
    }

    /**
     * 🛑 A number that goes is a number lowered: deleted, made something other
     * than a plain integer, or its file deleted.
     */
    public function test_the_thresholds_job_fails_a_number_that_is_no_longer_read(): void
    {
        $removed = self::tree();
        $removed['config/docup.php'] = (string) preg_replace("/^ *'test_skips' => \\d+,\\n/m", '', $removed['config/docup.php']);

        $computed = self::tree();
        $computed['config/docup.php'] = (string) preg_replace("/^( *'psalm_suppressions' => )(\\d+),\$/m", "\$1env('PSALM_SUPPRESSIONS', \$2),", $computed['config/docup.php']);

        $deleted = self::tree();
        unset($deleted['phpstan-strict.neon']);

        foreach (['ceiling_test_skips' => $removed, 'ceiling_psalm_suppressions' => $computed, 'floor_phpstan_strict_level' => $deleted] as $key => $head) {
            [$exit, $output] = $this->compare(self::tree(), $head);

            $this->assertSame(1, $exit, $output);
            $this->assertStringContainsString("::error::gate number [{$key}] was REMOVED", $output);
        }
    }

    /** 🛑 A number stated twice could be compared against either copy. */
    public function test_the_thresholds_job_fails_a_number_stated_twice(): void
    {
        $head = self::tree();
        $head['config/docup.php'] = (string) preg_replace("/^( *'test_skips' => \\d+,)\$/m", "\$1\n            'test_skips' => 0,", $head['config/docup.php']);

        [$exit, $output] = $this->compare(self::tree(), $head);

        $this->assertSame(1, $exit, $output);
        $this->assertStringContainsString('::error::gate number [ceiling_test_skips] is stated more than once', $output);
    }

    /**
     * A number new at the head has nothing to compare with, and passes; the
     * next pull request is held to it. This is the pull request that added
     * the ceilings.
     */
    public function test_the_thresholds_job_passes_a_number_new_at_the_head(): void
    {
        $base = self::tree();
        $base['config/docup.php'] = (string) preg_replace("/^ *'(?:phpstan_ignores|psalm_suppressions|test_skips)' => \\d+,\\n/m", '', $base['config/docup.php']);

        [$exit, $output] = $this->compare($base, self::tree());

        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('ceiling_test_skips=', $output);
    }

    /**
     * Runs the thresholds step with `base` and `HEAD` as the two trees, and a
     * stand-in `git` that answers the two calls the step makes from them.
     *
     * @param  array<string, string>  $base
     * @param  array<string, string>  $head
     * @return array{0: int, 1: string}
     */
    private function compare(array $base, array $head): array
    {
        foreach (['base' => $base, 'HEAD' => $head] as $revision => $tree) {
            // A fresh tree each time: a file left by the last comparison
            // would stand in for one this comparison deleted.
            self::remove("{$this->fixtures}/{$revision}");

            foreach ($tree as $path => $contents) {
                $file = "{$this->fixtures}/{$revision}/{$path}";

                if (! is_dir(dirname($file))) {
                    mkdir(dirname($file), 0o755, true);
                }

                file_put_contents($file, $contents);
            }
        }

        file_put_contents($this->fixtures.'/bin/git', <<<'SH'
            #!/usr/bin/env bash
            case "$1 $2" in
              'cat-file -e') spec="$3" ;;
              show\ *)       spec="$2" ;;
              *) echo "unexpected git $*" >&2; exit 2 ;;
            esac
            file="$FIXTURES/${spec%%:*}/${spec#*:}"
            [ -f "$file" ] || exit 128
            if [ "$1" = show ]; then cat "$file"; fi
            SH);
        chmod($this->fixtures.'/bin/git', 0o755);

        $result = (new Factory)
            ->env([
                'BASE' => 'base',
                'FIXTURES' => $this->fixtures,
                'PATH' => $this->fixtures.'/bin:'.(string) getenv('PATH'),
            ])
            ->run(['bash', '-c', (string) (self::step('thresholds', self::THRESHOLDS)['run'] ?? '')]);

        return [(int) $result->exitCode(), $result->output().$result->errorOutput()];
    }

    /**
     * The three files the thresholds job reads, as committed.
     *
     * @return array<string, string>
     */
    private static function tree(): array
    {
        $tree = [];

        foreach (['phpstan.neon', 'phpstan-strict.neon', 'config/docup.php'] as $file) {
            $tree[$file] = (string) file_get_contents(self::ROOT.'/'.$file);
        }

        return $tree;
    }

    /**
     * The tree with one number moved: `level` is phpstan.neon's level, any
     * other name a number in config/docup.php.
     *
     * @param  array<string, string>  $tree
     * @return array<string, string>
     */
    private static function moved(array $tree, string $number, int $by): array
    {
        [$file, $pattern] = $number === 'level'
            ? ['phpstan.neon', '/^( *level: *)(\d+)()$/m']
            : ['config/docup.php', "/^( *'{$number}' => )(\\d+)(,)\$/m"];

        $tree[$file] = (string) preg_replace_callback(
            $pattern,
            static fn (array $match): string => $match[1].((int) $match[2] + $by).$match[3],
            $tree[$file],
            -1,
            $count,
        );

        self::assertSame(1, $count, "the fixture has no `{$number}` to move");

        return $tree;
    }

    /** A number as config/docup.php commits it; GateCeilingsTest holds the form. */
    private static function committed(string $key): int
    {
        preg_match("/^ *'{$key}' => (\\d+),\$/m", self::tree()['config/docup.php'], $value);

        return (int) ($value[1] ?? -1);
    }

    /**
     * The check names a job reports: its name, once for each combination of
     * its matrix, with `${{ matrix.* }}` filled in as GitHub fills it.
     *
     * @param  array<string, mixed>  $job
     * @return list<string>
     */
    private static function checkNames(array $job): array
    {
        $name = (string) ($job['name'] ?? '');

        /** @var array{matrix?: array<string, mixed>} $strategy */
        $strategy = $job['strategy'] ?? [];
        $matrix = $strategy['matrix'] ?? [];

        /** @var list<array<string, scalar>> $include */
        $include = $matrix['include'] ?? [];
        unset($matrix['include']);

        /** @var list<array<string, scalar>> $combinations */
        $combinations = [[]];

        foreach ($matrix as $key => $values) {
            $next = [];

            foreach ($combinations as $combination) {
                foreach ((array) $values as $value) {
                    $next[] = [...$combination, $key => is_scalar($value) ? $value : ''];
                }
            }

            $combinations = $next;
        }

        if ($include !== []) {
            self::assertSame([], $matrix, 'a matrix with both a product and an `include` is not expanded here');
            $combinations = $include;
        }

        if ($combinations === [[]]) {
            return [$name];
        }

        self::assertStringContainsString('${{ matrix.', $name, 'a matrix job without its values in its name reports names GitHub makes up');

        return array_map(
            static fn (array $values): string => (string) preg_replace_callback(
                '/\$\{\{\s*matrix\.([\w-]+)\s*\}\}/',
                static fn (array $match): string => (string) ($values[$match[1]] ?? ''),
                $name,
            ),
            $combinations,
        );
    }

    /**
     * A script as logical lines: comments dropped, continuation lines joined,
     * whitespace collapsed, so a pinned line is compared with what bash runs.
     *
     * @return list<string>
     */
    private static function lines(string $script): array
    {
        $lines = [];
        $pending = '';

        foreach (preg_split('/\R/', $script) ?: [] as $line) {
            $trimmed = trim($line);

            if ($pending === '' && ($trimmed === '' || str_starts_with($trimmed, '#'))) {
                continue;
            }

            if (str_ends_with($trimmed, '\\')) {
                $pending .= substr($trimmed, 0, -1).' ';

                continue;
            }

            $lines[] = trim((string) preg_replace('/\s+/', ' ', $pending.$trimmed));
            $pending = '';
        }

        if (trim($pending) !== '') {
            $lines[] = trim((string) preg_replace('/\s+/', ' ', $pending));
        }

        return $lines;
    }

    /** @return array<string, mixed> */
    private static function step(string $job, string $name): array
    {
        foreach (self::steps($job) as $step) {
            if (($step['name'] ?? null) === $name) {
                return $step;
            }
        }

        self::fail("job `{$job}` has no step named `{$name}`");
    }

    /** @return list<array<string, mixed>> */
    private static function steps(string $job): array
    {
        /** @var list<array<string, mixed>> $steps */
        $steps = self::jobs()[$job]['steps'] ?? [];

        return $steps;
    }

    /** @return array<string, array<string, mixed>> */
    private static function jobs(): array
    {
        /** @var array<string, array<string, mixed>> $jobs */
        $jobs = self::workflow()['jobs'] ?? [];

        return $jobs;
    }

    /** Deletes a directory and everything under it, if it exists. */
    private static function remove(string $directory): void
    {
        if (! is_dir($directory)) {
            return;
        }

        $tree = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($tree as $entry) {
            if ($entry instanceof \SplFileInfo) {
                $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
            }
        }

        rmdir($directory);
    }

    /** @return array<string, mixed> */
    private static function workflow(): array
    {
        /** @var array<string, mixed> $workflow */
        $workflow = Yaml::parseFile(self::WORKFLOW);

        return $workflow;
    }
}
