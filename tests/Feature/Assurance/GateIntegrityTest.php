<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Assurance;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * 🛑 The gate is still the gate (CI-14).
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
 * - the gate runs on every pull request into `main`, on demand and when a
 *   release calls it, with no path filter, and holds read access only. In
 *   Gitflow only a release branch merges into `main`, so that is every
 *   release; every other pull request runs checks.yml, whose jobs are this
 *   file's and which FastChecksTest holds to them (RM-374);
 * - the baseline runs on the PHP floor and on the PHP the images ship
 *   (CI-19);
 * - the `thresholds` job runs `gate-scope.php`'s comparison, against the
 *   base on a pull request and against the commit a push replaced. What
 *   that comparison refuses, a floor lowered or a ceiling raised among
 *   them, GateScopeTest holds.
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

    private const string THRESHOLDS = 'Compare every gate\'s scope against the base';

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
        'asvs-evidence' => ['every ASVS citation ran and passed'],
        'corpus' => ['the abuse corpus still defends what it claims'],
        'dco' => ['every commit is signed off'],
        'edge' => ['edge driver (caddy-intercept)', 'edge driver (nginx-accel)'],
        'install' => ['the README, word for word, on a clean machine'],
        'sandbox' => ['build sandbox and its exit criteria'],
        'mutation-scope' => ['mutation scope from the diff'],
        // The groups come from the diff at run time, so the names do too.
        // None is a check the ruleset requires: a name it waited on could be
        // one no run reports. The next job's fixed name stands for them all
        // (RM-729).
        'mutation' => ['mutation score (${{ matrix.group.name }})'],
        'mutation-result' => ['every mutation group passed'],
        'ldap' => ['LDAP against a real OpenLDAP'],
        'oidc' => ['OIDC against a real Keycloak'],
        'mcp' => ['MCP against the official client'],
        'meilisearch' => ['Meilisearch runs the identical suite'],
        'tls' => ['TLS automation and certificate sources'],
        'restore-drill' => ['the backup restores'],
    ];

    /**
     * The jobs that wait on others. The mutation groups are the scope job's
     * output (Q-02). The ASVS evidence job reads the test reports of every
     * job that runs PHP tests (RM-72). If a job waited on fails, it is a red
     * check of its own, so nothing is skipped silently.
     *
     * @var array<string, string|list<string>>
     */
    private const array NEEDS = [
        'mutation' => 'mutation-scope',
        'mutation-result' => ['mutation-scope', 'mutation'],
        'asvs-evidence' => ['baseline', 'sandbox', 'ldap', 'meilisearch', 'tls'],
    ];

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
            // RM-380: no package's install script runs in the gate.
            'Build the front end' => ['npm ci --ignore-scripts', 'npm run build'],
            'Accessibility (axe, WCAG 2.2 AA)' => ['npm run axe'],
            'Chrome runtime (closed shadow root, keyboard, RTL)' => ['npm run test:js'],
            'Harden the audit log' => ['mysql -h 127.0.0.1 -u root docup_test < deploy/mysql/init/10-audit-append-only.sql'],
            'Architecture invariants' => ['./vendor/bin/pest --testsuite=Arch'],
            'Tests' => [
                'set -o pipefail',
                'if php artisan test --colors=never --log-junit /tmp/junit-baseline.xml 2>&1 | tee /tmp/tests.log; then',
                'exit 0',
                'fi',
                'exit 1',
            ],
            'Dependency audit' => ['composer audit --locked --abandoned=fail'],
        ],
        'thresholds' => [
            self::THRESHOLDS => ['php .github/scripts/gate-scope.php compare "$BASE" HEAD'],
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
        'asvs-evidence' => [
            'Every cited test passed somewhere and failed nowhere' => [
                'php artisan docup:asvs --check --evidence=/tmp/junit',
            ],
        ],
        'corpus' => [
            'Run every test that defends a corpus case' => [
                'set -euo pipefail',
                'grep -rl \'AbuseCorpus\' tests --include=\'*.php\' | grep -v \'^tests/Support/\' | sort',
                'echo (int) config("docup.gates.security_critical.corpus_min_drivers");\'',
                'if [ -z "$floor" ] || [ "$floor" -lt 1 ]; then',
                'exit 1',
                'if [ "${#drivers[@]}" -lt "$floor" ]; then',
                'exit 1',
                './vendor/bin/pest --colors=never "${drivers[@]}"',
            ],
        ],
        'dco' => [
            'Check sign-off on each commit' => [],
        ],
        'edge' => [
            'Verify the handoff through the real edge (SPEC 18.18)' => [
                'SEED_CMD=\'docker compose exec -T app php deploy/seed-edge-fixture.php\' bash deploy/verify-edge.sh \'${{ matrix.base }}\' docup-docs.localhost \'${{ matrix.driver }}\'',
            ],
            'Private-asset containment self-test (SPEC 8.12.22)' => [
                'DOCUP_CONTAINMENT_BASE=\'${{ matrix.base }}\' ARTISAN=\'docker compose exec -T app php artisan\' sh deploy/containment-self-test.sh',
            ],
        ],
        'install' => [
            'Follow the README, and sign in, inside fifteen minutes' => [
                'python3 .github/scripts/follow-readme.py 15',
            ],
            'Every service is healthy, and nothing private is served' => [
                'set -euo pipefail',
                'docker compose logs runner | grep -q \'sandbox isolation self-test passed\'',
                'docker compose run --rm --no-deps containment',
            ],
        ],
        'sandbox' => [
            'The documentation sites build with plain MkDocs, strictly' => [
                'set -euo pipefail',
                'for site in operator author reference; do',
                'docker run --rm --network none -v "$PWD/docs/$site:/docs:ro" -w /docs --entrypoint mkdocs docup/build-mkdocs:1 build --strict -d /tmp/site',
            ],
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
            'The sandbox and build exit criteria, and the end-to-end build' => [
                'set -o pipefail',
                'sudo env "PATH=$PATH" "DB_HOST=${DB_HOST}" "DB_DATABASE=${DB_DATABASE}" "DOCUP_WORKSPACE_ROOT=${DOCUP_WORKSPACE_ROOT}" "DOCUP_RUNNER_SPOOL=${DOCUP_RUNNER_SPOOL}" "DOCUP_SANDBOX_NETWORK=${DOCUP_SANDBOX_NETWORK}" "DOCUP_BUILD_ISOLATION=${DOCUP_BUILD_ISOLATION}" "DOCUP_SANDBOX_EGRESS=${DOCUP_SANDBOX_EGRESS}" "DOCUP_CGROUP_ROOT=${DOCUP_CGROUP_ROOT}" "DOCUP_E2E=${DOCUP_E2E}" "NO_COLOR=${NO_COLOR}" ./vendor/bin/pest tests/Feature/Builds --colors=never --log-junit /tmp/junit-sandbox.xml 2>&1 | tee /tmp/sandbox.log',
            ],
        ],
        'mutation-result' => [
            'Every mutation group passed' => ['[ "$SCOPE" = success ] && [ "$MUTATION_GROUPS" = success ]'],
        ],
        'mutation' => [
            'SPEC 9.4\'s mutation score' => [
                'set -euo pipefail',
                'if [ -z "$min" ] || [ "$min" -lt 1 ]; then',
                'exit 1',
                './vendor/bin/pest --mutate --path="$FILES" "${tests[@]}" --colors=never 2>&1 | tee /tmp/mutation.log',
                'php .github/scripts/mutation-score.php /tmp/mutation.log "$BASE" "$min" "$max"',
            ],
        ],
        'ldap' => [
            'An LDAP group removal drops access, end to end' => [
                'set -o pipefail',
                'docker compose -f compose.yaml -f compose.source.yaml -f compose.ldap.yaml exec -T -e DB_DATABASE=docup_test -e DOCUP_LDAP_E2E=1 -e NO_COLOR=1 app ./vendor/bin/pest tests/Feature/Ldap --colors=never --log-junit storage/logs/junit-ldap.xml',
            ],
        ],
        'oidc' => [
            'Two realms, one browser session' => ['set -euo pipefail', 'bash deploy/verify-oidc.sh'],
        ],
        'mcp' => [
            'The official client, on both revisions' => ['set -euo pipefail', 'bash deploy/verify-mcp.sh'],
        ],
        'meilisearch' => [
            'The engine contract, on the real engine' => [
                'set -o pipefail',
                'docker compose -f compose.yaml -f compose.source.yaml -f compose.meilisearch.yaml exec -T -e DB_DATABASE=docup_test -e DOCUP_SEARCH_E2E=1 -e NO_COLOR=1 app ./vendor/bin/pest tests/Feature/Search/EngineContractTest.php --colors=never --log-junit storage/logs/junit-meilisearch.xml',
            ],
        ],
        'tls' => [
            'TLS automation and certificate sources, end to end' => [
                'set -o pipefail',
                'docker compose -f compose.yaml -f compose.source.yaml -f compose.tls.yaml exec -T -e DOCUP_E2E=1 -e NO_COLOR=1 app ./vendor/bin/pest tests/Feature/Tls tests/Unit/Tls --colors=never --log-junit storage/logs/junit-tls.xml 2>&1 | tee /tmp/tls.log',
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
                'if [ "$(tr -d \'[:space:]\' < RELEASE)" = unreleased ]; then',
                'printf \'1.0.0\\n\' > RELEASE',
                'php artisan docup:upgrade --strict',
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
            foreach (['continue-on-error', 'defaults'] as $key) {
                $this->assertArrayNotHasKey($key, $job, "job `{$id}` sets `{$key}`");
            }

            $this->assertSame(self::NEEDS[$id] ?? null, $job['needs'] ?? null, "job `{$id}` waits on a job it did not wait on");

            $this->assertSame('ubuntu-latest', $job['runs-on'] ?? null, "job `{$id}` runs somewhere else");
            /*
             * No job runs on a condition. `thresholds` and `dco` ran only on a
             * pull request (or a push), so a hand-started run reported both as
             * skipped under the same names, and a skipped required check reads
             * as passed. Each now finds its own base (RM-776, B45-6).
             */
            /*
             * The one exception is the mutation aggregate's `always()`, which
             * is the opposite of a skip: it runs whatever its needs did, so a
             * failed group reports as its failure (RM-729).
             */
            if ($id === 'mutation-result') {
                $this->assertSame('always()', $job['if'] ?? null, 'the mutation aggregate can be skipped, and a skipped required check reads as passed');
            } else {
                $this->assertArrayNotHasKey('if', $job, "job `{$id}` runs on a condition");
            }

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

    /**
     * 🛑 The gate runs on every pull request into `main`, with no path
     * filter, and holds read access only. In Gitflow that is every release
     * (SPEC 15.6, as amended; RM-374), and the tag runs it again through
     * `workflow_call` on the commit it names. No `push` to `main`: the
     * release pull request ran it on the same merge.
     */
    public function test_the_gate_runs_on_every_release_with_read_access_only(): void
    {
        $workflow = self::workflow();

        $this->assertSame([
            'pull_request' => ['branches' => ['main']],
            'workflow_dispatch' => null,
            'workflow_call' => null,
        ], $workflow['on'] ?? null, 'the gate no longer runs on every pull request into `main`');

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
     * `sudo env` passes it on, and until CI-19 the sandbox job's did not.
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

        /*
         * 🛑 A test that asserts nothing, or one that raises a PHP warning,
         * fails the run (RM-760, B46-2). Without these PHPUnit only calls it
         * risky and exits 0: a loop over a list that became empty guards
         * nothing and every job stays green.
         */
        $root = $phpunit->documentElement;
        $this->assertInstanceOf(\DOMElement::class, $root);
        $this->assertSame('true', $root->getAttribute('failOnRisky'), 'phpunit.xml must fail on a test that asserts nothing');
        $this->assertSame('true', $root->getAttribute('failOnWarning'), 'phpunit.xml must fail on a warning');
    }

    /**
     * The step takes the base from the environment, not the script: on a
     * pull request its base, on a push the commit the push replaced.
     */
    public function test_the_thresholds_step_takes_its_base_from_the_environment(): void
    {
        $step = self::step('thresholds', self::THRESHOLDS);

        $this->assertSame([
            'BASE' => "\${{ github.event_name == 'pull_request' && github.event.pull_request.base.sha || github.event.before }}",
            'DEFAULT_BRANCH' => '${{ github.event.repository.default_branch }}',
        ], $step['env'] ?? null);

        // With neither, the merge base on the default branch (RM-776, B45-6).
        $this->assertStringContainsString('git merge-base HEAD "origin/${DEFAULT_BRANCH}"', (string) ($step['run'] ?? ''));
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

    /** @return array<string, mixed> */
    private static function workflow(): array
    {
        /** @var array<string, mixed> $workflow */
        $workflow = Yaml::parseFile(self::WORKFLOW);

        return $workflow;
    }
}
