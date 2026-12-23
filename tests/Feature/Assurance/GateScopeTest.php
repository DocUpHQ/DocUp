<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Assurance;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * 🛑 The decrease check sees scope as well as numbers, and the mutation gate
 * is computed from the diff (Q-02 and Q-03).
 *
 * SPEC 17 Phase 45's exit criteria: "Narrowing the mutation scope or the
 * coverage, not only lowering a threshold, fails the decrease check", and "A
 * pull request touching `EffectiveAccess` gets a mutation report covering
 * `EffectiveAccess`, and an uncovered mutant fails the gate."
 *
 * Both scripts run in CI against git revisions. Here they read the working
 * tree, and each way of narrowing a gate is applied to a copy of the text
 * the script reads. The narrowing must be reported, and nothing else.
 */
final class GateScopeTest extends TestCase
{
    /** The core deciders SPEC 17 Phase 45 names, which every run measures. */
    private const string HEALTH = 'tests/Arch/code-health-baseline.json';

    /** One restated preset rule, verbatim, as tests/Arch/PresetsTest.php writes it. */
    private const string HTTP_RULE = "arch('App\\Http is used only by the HTTP layer and the providers')\n    ->expect('App\\Http')\n    ->toOnlyBeUsedIn(['App\\Http', 'App\\Providers']);\n";

    private const array DECIDERS = [
        'App\Access\EffectiveAccess',
        'App\Serving\Resolver',
        'App\Readers\Grants\GrantVerifier',
        'App\Auth\Providers\Saml\ResponseValidator',
        'App\Auth\Providers\Saml\SignatureVerifier',
        'App\Artifacts\ArtifactIngestor',
    ];

    /**
     * Counts across app/, read once per process: the narrowings run many times.
     *
     * @var array<string, int>
     */
    private static array $occurrences = [];

    protected function setUp(): void
    {
        parent::setUp();

        require_once base_path('.github/scripts/mutation-scope.php');
        require_once base_path('.github/scripts/mutation-uncovered.php');
    }

    public function test_the_manifest_reads_every_gate_in_the_working_tree(): void
    {
        $manifest = $this->manifest();

        $this->assertSame(8, $manifest['phpstan.level']['value']);
        $this->assertSame(9, $manifest['phpstan-strict.level']['value']);
        $this->assertContains('app/Serving', $this->members($manifest, 'phpstan-strict.paths'));
        $this->assertContains('app/Auth', $this->members($manifest, 'phpstan-strict.paths'));

        foreach (['laravel', 'php', 'security', 'strict'] as $preset) {
            $this->assertContains("preset {$preset}", $this->members($manifest, 'arch.exemptions'));
        }

        $this->assertSame(75, $manifest['gates.mutation_min_score']['value']);
        $this->assertSame(0, $manifest['gates.mutation_max_uncovered']['value']);

        foreach (self::DECIDERS as $decider) {
            $this->assertContains($decider, $this->members($manifest, 'gates.mutation_classes'), "{$decider} must be on the mutation gate permanently");
        }

        $this->assertSame(1, $manifest['workflow.mutation_runs']['value']);
        $this->assertSame(1, $manifest['workflow.mutation_diff_scope']['value']);
        $this->assertSame(1, $manifest['workflow.mutation_score_check']['value']);
        $this->assertSame(1, $manifest['workflow.mutation_uncovered_check']['value']);
        $this->assertSame(0, $manifest['workflow.mutation_narrowing_flags']['value'], 'nothing may narrow the mutation run');
        $this->assertSame(1, $manifest['health.ratchet']['value']);
        $this->assertSame(100, $manifest['health.method_code_lines_ceiling']['value']);
        $this->assertSame(1000, $manifest['health.class_code_lines_ceiling']['value']);
        // Empty maps since RM-90 and RM-164: read as 0, where a missing map reads as unbounded.
        $this->assertSame(0, $manifest['health.long_methods']['value'], 'no method is recorded over the ceiling');
        $this->assertSame(0, $manifest['health.large_classes']['value'], 'no class is recorded over the ceiling');
        $this->assertSame(0, $manifest['health.undocumented']['value'], 'no public method is recorded without PHPDoc');
        $this->assertLessThan(PHP_INT_MAX, $manifest['health.phase_history']['value'], 'the phase-history map was not read');

        $exemptions = $this->members($manifest, 'arch.exemptions');
        $this->assertContains('preset laravel ignores App\Auth', $exemptions);
        $this->assertContains('no debug output, env() or exit in application code', $exemptions);
        $this->assertNotContains('preset strict ignores App\Providers', $exemptions, 'RM-88 removed this exemption');
    }

    public function test_an_unchanged_or_stricter_head_passes(): void
    {
        $base = $this->manifest();

        $this->assertSame([], \GateScope::compare($base, $base));

        $stricter = $this->manifest([
            'config/docup.php' => fn (string $text): string => self::nudge(str_replace("'mutation_min_score' => 75", "'mutation_min_score' => 80", $text), 'psalm_suppressions', -1),
            'phpstan-strict.neon' => fn (string $text): string => str_replace("    paths:\n", "    paths:\n        - app/Previews\n", $text),
            // A rule first written at the head narrows nothing, whatever it ignores.
            'tests/Arch/PresetsTest.php' => fn (string $text): string => $text."\narch('a rule new at the head')\n    ->expect('App')\n    ->not->toExtend('Illuminate\\Queue\\Worker')\n    ->ignoring('App\\Builds');\n",
        ]);

        $this->assertSame([], \GateScope::compare($base, $stricter));
    }

    /**
     * Each narrowing, applied alone, and the one problem it must produce.
     *
     * @return array<string, array{string, callable(string): string, string}>
     */
    public static function narrowings(): array
    {
        return [
            'a level-9 path deleted' => ['phpstan-strict.neon', fn (string $t): string => preg_replace('/^\s+- app\/Serving\n/m', '', $t, 1) ?? $t, '[phpstan-strict.paths] lost app/Serving'],
            'an ignoreErrors entry added' => ['phpstan.neon', fn (string $t): string => str_replace("    ignoreErrors:\n", "    ignoreErrors:\n        -\n            identifier: argument.type\n", $t), '[phpstan.ignoreErrors] increased: 1 -> 2'],
            'a baseline included' => ['phpstan.neon', fn (string $t): string => str_replace("includes:\n", "includes:\n    - phpstan-baseline.neon\n", $t), '[phpstan.includes] increased: 1 -> 2'],
            'a decider dropped from the mutation gate' => ['config/docup.php', fn (string $t): string => str_replace("'classes' => ['App\\Access\\EffectiveAccess'],", "'classes' => ['App\\Access\\DecisionLog'],", $t), '[gates.mutation_classes] lost App\Access\EffectiveAccess'],
            'a group\'s tests narrowed' => ['config/docup.php', fn (string $t): string => str_replace("'tests' => ['tests/Unit/Access', 'tests/Feature/Access'],", "'tests' => ['tests/Unit/Access'],", $t), '[gates.mutation_tests] lost tests/Feature/Access'],
            'a security-critical namespace dropped' => ['config/docup.php', fn (string $t): string => str_replace("                'App\\Egress',\n", '', $t), '[gates.mutation_namespaces] lost App\Egress'],
            'uncovered mutants allowed' => ['config/docup.php', fn (string $t): string => str_replace("'mutation_max_uncovered' => 0", "'mutation_max_uncovered' => 5", $t), '[gates.mutation_max_uncovered] increased: 0 -> 5'],
            'the threshold lowered' => ['config/docup.php', fn (string $t): string => str_replace("'mutation_min_score' => 75", "'mutation_min_score' => 70", $t), '[gates.mutation_min_score] decreased: 75 -> 70'],
            'a ceiling raised' => ['config/docup.php', fn (string $t): string => self::nudge($t, 'test_skips', 1), '[gates.ceilings.test_skips] increased'],
            'a ceiling removed' => ['config/docup.php', fn (string $t): string => (string) preg_replace("/^ *'psalm_taint_baseline' => \\d+,\\n/m", '', $t), '[gates.ceilings.psalm_taint_baseline] was removed'],
            'the corpus driver floor lowered' => ['config/docup.php', fn (string $t): string => str_replace("'corpus_min_drivers' => 110", "'corpus_min_drivers' => 2", $t), '[gates.corpus_min_drivers] decreased: 110 -> 2'],
            'an ignore flag added to the mutation run' => ['.github/workflows/gate.yml', fn (string $t): string => str_replace("            --mutate \\\n", "            --mutate \\\n            --ignore-msi-with-no-mutations \\\n", $t), '[workflow.mutation_narrowing_flags] increased: 0 -> 1'],
            'uncovered mutants dropped from the score' => ['.github/workflows/gate.yml', fn (string $t): string => str_replace("            --mutate \\\n", "            --mutate \\\n            --covered-only \\\n", $t), '[workflow.mutation_narrowing_flags] increased: 0 -> 1'],
            'the uncovered check removed' => ['.github/workflows/gate.yml', fn (string $t): string => str_replace('mutation_max_uncovered', 'mutation_max_uncounted', $t), '[workflow.mutation_uncovered_check] decreased: 1 -> 0'],
            'the score no longer held to the threshold' => ['.github/workflows/gate.yml', fn (string $t): string => str_replace('"$BASE" "$min" "$max"', '"$BASE" 1 "$max"', $t), '[workflow.mutation_score_check] decreased: 1 -> 0'],
            'the score\'s threshold no longer read' => ['.github/workflows/gate.yml', fn (string $t): string => str_replace('mutation_min_score', 'mutation_floor', $t), '[workflow.mutation_score_check] decreased: 1 -> 0'],
            'the uncovered count no longer held to the allowance' => ['.github/workflows/gate.yml', fn (string $t): string => str_replace('"$min" "$max"', '"$min" 99999', $t), '[workflow.mutation_uncovered_check] decreased: 1 -> 0'],
            'the diff scope removed' => ['.github/workflows/gate.yml', fn (string $t): string => str_replace('mutation-scope.php', 'mutation-fixed.php', $t), '[workflow.mutation_diff_scope] decreased: 1 -> 0'],
            'a job allowed to fail' => ['.github/workflows/gate.yml', fn (string $t): string => str_replace('    name: mutation score (', "    continue-on-error: true\n    name: mutation score (", $t), '[workflow.continue_on_error] increased: 0 -> 1'],
            'a namespace exempted from a preset' => ['tests/Arch/PresetsTest.php', fn (string $t): string => str_replace("        'App\\Session\\SessionManager',\n", "        'App\\Session\\SessionManager',\n        'App\\Serving',\n", $t), '[arch.exemptions] gained preset strict ignores App\Serving'],
            'a restated rule deleted' => ['tests/Arch/PresetsTest.php', fn (string $t): string => str_replace(self::HTTP_RULE, '', $t), '[arch.exemptions] lost the rule App\Http is used only by the HTTP layer and the providers'],
            'a restated rule given an exemption' => ['tests/Arch/PresetsTest.php', fn (string $t): string => str_replace(self::HTTP_RULE, str_replace(");\n", ")\n    ->ignoring('App\\Builds');\n", self::HTTP_RULE), $t), '[arch.exemptions] gained App\Http is used only by the HTTP layer and the providers ignores App\Builds'],
            'the method ceiling raised' => [self::HEALTH, fn (string $t): string => self::withBaseline($t, fn (array $b): array => ['method_code_lines_ceiling' => 120] + $b), '[health.method_code_lines_ceiling] increased: 100 -> 120'],
            'the class ceiling raised' => [self::HEALTH, fn (string $t): string => self::withBaseline($t, fn (array $b): array => ['class_code_lines_ceiling' => 1500] + $b), '[health.class_code_lines_ceiling] increased: 1000 -> 1500'],
            'a long method recorded' => [self::HEALTH, fn (string $t): string => self::withBaseline($t, fn (array $b): array => array_replace_recursive($b, ['methods' => ['App\Planted::run' => 150]])), '[health.long_methods] increased'],
            'a large class recorded' => [self::HEALTH, fn (string $t): string => self::withBaseline($t, fn (array $b): array => array_replace_recursive($b, ['classes' => ['App\Planted' => 1500]])), '[health.large_classes] increased'],
            'an undocumented method recorded' => [self::HEALTH, fn (string $t): string => self::withBaseline($t, fn (array $b): array => array_replace_recursive($b, ['undocumented' => ['app/Planted.php' => 1]])), '[health.undocumented] increased'],
            'a phase reference recorded' => [self::HEALTH, fn (string $t): string => self::withBaseline($t, fn (array $b): array => array_replace_recursive($b, ['phase_history' => ['app/Planted.php' => 1]])), '[health.phase_history] increased'],
            'the phase-history map deleted' => [self::HEALTH, fn (string $t): string => self::withBaseline($t, fn (array $b): array => array_diff_key($b, ['phase_history' => true])), '[health.phase_history] increased'],
            'the long-method map deleted' => [self::HEALTH, fn (string $t): string => self::withBaseline($t, fn (array $b): array => array_diff_key($b, ['methods' => true])), '[health.long_methods] increased'],
            'the large-class map deleted' => [self::HEALTH, fn (string $t): string => self::withBaseline($t, fn (array $b): array => array_diff_key($b, ['classes' => true])), '[health.large_classes] increased'],
            'the undocumented map deleted' => [self::HEALTH, fn (string $t): string => self::withBaseline($t, fn (array $b): array => array_diff_key($b, ['undocumented' => true])), '[health.undocumented] increased'],
            'a preset no longer applied' => ['tests/Arch/PresetsTest.php', fn (string $t): string => str_replace('arch()->preset()->security();', '', $t), '[arch.exemptions] lost the rule preset security'],
        ];
    }

    /**
     * @param  callable(string): string  $narrow
     */
    #[DataProvider('narrowings')]
    public function test_each_way_of_narrowing_a_gate_fails_the_comparison(string $file, callable $narrow, string $expected): void
    {
        $base = $this->manifest();
        $narrowed = $this->manifest([$file => $narrow]);

        $problems = \GateScope::compare($base, $narrowed);

        $this->assertCount(1, $problems, 'exactly one measure moved: '.implode('; ', $problems));
        $this->assertStringContainsString($expected, $problems[0]);
    }

    public function test_deleting_the_code_health_ratchet_fails_the_comparison(): void
    {
        $problems = \GateScope::compare($this->manifest(), $this->manifest([self::HEALTH => fn (string $t): ?string => null]));

        $this->assertContains('[health.ratchet] decreased: 1 -> 0', $problems);
    }

    public function test_an_exemption_written_into_the_code_fails_the_comparison(): void
    {
        $base = $this->manifest();
        $narrowed = $this->manifest(count: fn (string $needle, int $real): int => $needle === '@pest-mutate-ignore' ? $real + 1 : $real);

        $this->assertSame(['[app.pest-mutate-ignore] increased: 0 -> 1'], \GateScope::compare($base, $narrowed));
    }

    /**
     * 🛑 PHP keeps the last of two equal keys, silently, so a ceiling stated
     * twice could be compared as either copy (CI-14).
     */
    public function test_a_gate_number_stated_twice_is_refused(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('the gates block states [test_skips] twice');

        \GateScope::gates("<?php return ['gates' => ['ceilings' => ['test_skips' => 24, 'test_skips' => 0]]];");
    }

    /**
     * A ceiling new at the head has nothing to compare with, and passes; the
     * next pull request is held to it.
     */
    public function test_a_ceiling_new_at_the_head_passes(): void
    {
        $base = $this->manifest(['config/docup.php' => fn (string $t): string => (string) preg_replace("/^ *'(?:phpstan_ignores|test_skips)' => \\d+,\\n/m", '', $t)]);

        $this->assertArrayNotHasKey('gates.ceilings.test_skips', $base);
        $this->assertSame([], \GateScope::compare($base, $this->manifest()));
    }

    public function test_the_gates_block_must_stay_literal(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('literals only');

        \GateScope::gates("<?php return ['gates' => ['security_critical' => ['mutation_min_score' => env('FLOOR', 75)]]];");
    }

    public function test_every_run_measures_the_core_deciders_whatever_the_diff(): void
    {
        $plan = \MutationScope::plan($this->critical(), [], fn (): array => [], fn (): bool => true, fn (): bool => true);
        $measured = implode(',', array_column($plan, 'classes'));

        foreach (self::DECIDERS as $decider) {
            $this->assertStringContainsString($decider, $measured);
        }

        $this->assertNotContains('changed', array_map(fn (array $group): string => explode(' ', $group['name'])[0], $plan));
    }

    public function test_a_changed_security_critical_class_is_measured_with_its_tests(): void
    {
        $plan = \MutationScope::plan(
            $this->critical(),
            ['app/Domains/SharedOrigin.php', 'app/Console/Commands/PerfSeedCommand.php', 'app/Access/EffectiveAccess.php', 'app/Domains/HstsPolicy.php'],
            fn (string $short): array => $short === 'SharedOrigin' ? ['tests/Feature/Domains/SharedOriginTest.php', 'tests/Feature/Tls/TlsConfigurationTest.php'] : [],
            fn (string $folder): bool => $folder === 'tests/Feature/Domains',
            fn (string $path): bool => $path !== 'app/Domains/HstsPolicy.php',
        );

        $changed = array_values(array_filter($plan, fn (array $group): bool => str_starts_with($group['name'], 'changed')));

        // The console command is outside the security-critical namespaces,
        // EffectiveAccess is already measured, and HstsPolicy changed only
        // in its comments.
        $this->assertSame([[
            'name' => 'changed Domains',
            'classes' => 'App\Domains\SharedOrigin',
            'paths' => 'app/Domains/SharedOrigin.php',
            'tests' => 'tests/Feature/Domains tests/Feature/Tls/TlsConfigurationTest.php',
        ]], $changed);
    }

    /**
     * 🛑 Every group names the file of each class it measures, and nothing else (RM-257).
     *
     * The workflow gives Pest these files. Pest matches a class name by
     * prefix, and only after `class` or `trait`. `App\Auth\Role` mutated
     * `RoleGrants`, `RoleInheritance` and `RoleAssignments`, and never the
     * `Role` enum. So a group whose files are not exactly its classes'
     * measures something other than what its job names.
     */
    public function test_every_group_names_the_file_of_each_class_it_measures(): void
    {
        $plan = \MutationScope::plan(
            $this->critical(),
            ['app/Auth/Role.php', 'app/Auth/RoleGrants.php'],
            fn (string $short): array => ["tests/Feature/{$short}Test.php"],
            fn (): bool => false,
            fn (string $path): bool => $path === 'app/Auth/Role.php',
        );

        $groups = array_column($plan, null, 'name');

        // The enum is measured on its own; the class beside it, whose code
        // did not change, is not.
        $this->assertSame('App\Auth\Role', $groups['changed Auth']['classes']);
        $this->assertSame('app/Auth/Role.php', $groups['changed Auth']['paths']);

        foreach ($plan as $group) {
            $classes = explode(',', $group['classes']);
            $paths = explode(',', $group['paths']);

            $this->assertCount(count($classes), $paths, "[{$group['name']}] names one file per class");

            foreach ($classes as $index => $class) {
                $this->assertSame('app/'.str_replace('\\', '/', substr($class, 4)).'.php', $paths[$index], "[{$group['name']}] names {$class}'s own file");
                $this->assertFileExists(base_path($paths[$index]));
            }
        }
    }

    public function test_a_permanent_group_naming_a_class_with_no_file_is_refused(): void
    {
        $critical = $this->critical();
        $groups = $critical['mutation_groups'] ?? null;
        $this->assertIsArray($groups);
        $groups['access'] = ['classes' => ['App\Access\EffectiveAcess'], 'tests' => ['tests/Unit/Access']];
        $critical['mutation_groups'] = $groups;

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('mutation group [access] names App\Access\EffectiveAcess, and app/Access/EffectiveAcess.php does not exist');

        \MutationScope::plan($critical, [], fn (): array => [], fn (): bool => true, fn (): bool => true);
    }

    /**
     * 🛑 The job hands Pest the group's files, never its class names (RM-257).
     *
     * `--class` is the flag a reader expects to find here, so this is where
     * the next person would put it back.
     */
    public function test_the_mutation_job_gives_pest_files_not_class_names(): void
    {
        $workflow = (string) file_get_contents(base_path('.github/workflows/gate.yml'));

        $this->assertStringContainsString('FILES: ${{ matrix.group.paths }}', $workflow);
        $this->assertStringContainsString('--path="$FILES"', $workflow);
        $this->assertDoesNotMatchRegularExpression('/^\s*--class=/m', $workflow);
    }

    public function test_a_changed_class_no_test_could_measure_is_refused(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('App\Egress\AddressGuard is security-critical and changed');

        \MutationScope::plan($this->critical(), ['app/Egress/AddressGuard.php'], fn (): array => [], fn (): bool => false, fn (): bool => true);
    }

    public function test_a_comment_is_not_code(): void
    {
        $before = "<?php\n\n// §9.4\nfunction a(): int { return 1; }\n";
        $comment = "<?php\n\n/** §8.19.6, the upload API */\nfunction a(): int\n{\n    return 1;\n}\n";
        $code = "<?php\n\n// §9.4\nfunction a(): int { return 2; }\n";

        $this->assertSame(\MutationScope::code($before), \MutationScope::code($comment));
        $this->assertNotSame(\MutationScope::code($before), \MutationScope::code($code));
    }

    /**
     * 🛑 A mutant no test reaches counts against the uncovered allowance,
     * and one on a declaration no coverage driver records does not.
     *
     * The source is `SearchRanking`'s shape: a constant a test pins, and a
     * branch no test took. Without the split, the constant's mutant fails
     * the gate on every run, whatever the tests do.
     */
    public function test_only_a_mutant_on_a_line_a_test_can_reach_counts_as_uncovered(): void
    {
        $source = <<<'PHP'
            <?php

            final class Ranking
            {
                public const int MIN_RANK = -10;

                public const array DEFAULT_IGNORE = [
                    'search.html',
                    '404.html',
                ];

                private array $seen = [
                    'a',
                ];

                public function clamp(int $rank): int
                {
                    if ($rank < self::MIN_RANK) {
                        return self::MIN_RANK;
                    }

                    return $rank;
                }
            }

            enum Kind: string
            {
                case Page = 'page';
            }
            PHP;

        $log = implode("\n", [
            '   UNCOVERED  app/Ranking.php  > Line 5: IncrementInteger - ID: a1',
            '   UNCOVERED  app/Ranking.php  > Line 8: RemoveArrayItem - ID: a2',
            '   UNCOVERED  app/Ranking.php  > Line 13: RemoveArrayItem - ID: a3',
            '   UNCOVERED  app/Ranking.php  > Line 19: RemoveEarlyReturn - ID: a4',
            '   UNTESTED  app/Ranking.php  > Line 18: LessToLessOrEqual - ID: a5',
            '   UNCOVERED  app/Ranking.php  > Line 28: ConcatRemoveLeft - ID: a6',
            // Pest can print a mutant twice. It is one mutant.
            '   UNCOVERED  app/Ranking.php  > Line 19: RemoveEarlyReturn - ID: a4',
        ]);

        $split = \UncoveredMutants::split($log, fn (string $path): ?string => $path === 'app/Ranking.php' ? $source : null);

        $this->assertSame(['app/Ranking.php:19 RemoveEarlyReturn'], $split['reachable']);
        $this->assertSame([
            'app/Ranking.php:5 IncrementInteger',
            'app/Ranking.php:8 RemoveArrayItem',
            'app/Ranking.php:13 RemoveArrayItem',
            'app/Ranking.php:28 ConcatRemoveLeft',
        ], $split['declarations']);
    }

    /**
     * 🛑 A property hook's body is code a test runs, so only a property's
     * default is a declaration.
     */
    public function test_a_property_hook_is_reachable(): void
    {
        $source = <<<'PHP'
            <?php

            final class Hooked
            {
                public string $name {
                    get => strtoupper($this->name);
                }
            }
            PHP;

        $split = \UncoveredMutants::split(
            '   UNCOVERED  app/Hooked.php  > Line 6: RemoveFunctionCall - ID: b1',
            fn (): string => $source,
        );

        $this->assertSame(['app/Hooked.php:6 RemoveFunctionCall'], $split['reachable']);
    }

    /**
     * 🛑 A file this cannot read or parse has no declarations, so every
     * mutant in it counts: a fault here makes the gate stricter.
     */
    public function test_an_unreadable_or_unparseable_file_counts_every_mutant(): void
    {
        $log = implode("\n", [
            '   UNCOVERED  app/Gone.php  > Line 5: IncrementInteger - ID: c1',
            '   UNCOVERED  app/Broken.php  > Line 5: IncrementInteger - ID: c2',
        ]);

        $split = \UncoveredMutants::split($log, fn (string $path): ?string => $path === 'app/Broken.php' ? "<?php\nfinal class {\n    public const int A = 1;\n" : null);

        $this->assertSame(['app/Gone.php:5 IncrementInteger', 'app/Broken.php:5 IncrementInteger'], $split['reachable']);
        $this->assertSame([], $split['declarations']);
    }

    /**
     * The step fails on one reachable mutant over the allowance, passes on
     * a declaration's, and refuses an empty log rather than passing it.
     */
    public function test_the_script_fails_on_a_reachable_uncovered_mutant(): void
    {
        $directory = sys_get_temp_dir().'/docup-uncovered-'.bin2hex(random_bytes(4));
        mkdir($directory.'/app', 0o700, true);
        file_put_contents($directory.'/app/Ranking.php', "<?php\n\nfinal class Ranking\n{\n    public const int MIN = -10;\n\n    public function min(): int\n    {\n        return self::MIN;\n    }\n}\n");
        file_put_contents($directory.'/declaration.log', "   UNCOVERED  app/Ranking.php  > Line 5: IncrementInteger - ID: d1\n");
        file_put_contents($directory.'/reachable.log', "   UNCOVERED  app/Ranking.php  > Line 9: IncrementInteger - ID: d2\n");
        file_put_contents($directory.'/empty.log', '');
        symlink(base_path('vendor'), $directory.'/vendor');

        try {
            $run = function (string $log) use ($directory): array {
                $result = Process::path($directory)->run([PHP_BINARY, base_path('.github/scripts/mutation-uncovered.php'), $log, '0']);

                return [$result->exitCode(), $result->output()];
            };

            [$status, $output] = $run('declaration.log');
            $this->assertSame(0, $status, $output);
            $this->assertStringContainsString('::notice::uncovered mutant on a declaration', $output);

            [$status, $output] = $run('reachable.log');
            $this->assertSame(1, $status, $output);
            $this->assertStringContainsString('::error::uncovered mutant: app/Ranking.php:9 IncrementInteger', $output);

            [$status, $output] = $run('empty.log');
            $this->assertSame(1, $status, $output);
        } finally {
            File::deleteDirectory($directory);
        }
    }

    /** config/docup.php with one plain-integer gate number moved by $by. */
    private static function nudge(string $config, string $key, int $by): string
    {
        $moved = preg_replace_callback(
            "/^( *'{$key}' => )(\\d+)(,)\$/m",
            static fn (array $match): string => $match[1].((int) $match[2] + $by).$match[3],
            $config,
            -1,
            $count,
        );

        self::assertSame(1, $count, "config/docup.php has no `{$key}` to move");

        return (string) $moved;
    }

    /**
     * The working tree's manifest, with any file's text changed first.
     *
     * @param  array<string, callable(string): ?string>  $changes
     * @param  (callable(string, int): int)|null  $count
     * @return array<string, array{kind: string, value: int|list<string>}>
     */
    private function manifest(array $changes = [], ?callable $count = null): array
    {
        return \GateScope::manifest(
            function (string $path) use ($changes): ?string {
                $file = base_path($path);

                if (! is_file($file)) {
                    return null;
                }

                $text = (string) file_get_contents($file);

                return isset($changes[$path]) ? ($changes[$path])($text) : $text;
            },
            function (string $needle) use ($count): int {
                $real = $this->occurrencesInApp($needle);

                return $count === null ? $real : $count($needle, $real);
            },
        );
    }

    /**
     * The code-health baseline with one change applied, written back as the file writes it.
     *
     * @param  callable(array<string, mixed>): array<string, mixed>  $change
     */
    private static function withBaseline(string $text, callable $change): string
    {
        /** @var array<string, mixed> $baseline */
        $baseline = json_decode($text, true, flags: JSON_THROW_ON_ERROR);

        return json_encode($change($baseline), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
    }

    /**
     * A list measure's entries.
     *
     * @param  array<string, array{kind: string, value: int|list<string>}>  $manifest
     * @return list<string>
     */
    private function members(array $manifest, string $name): array
    {
        $value = $manifest[$name]['value'];
        $this->assertIsArray($value, "{$name} is a list");

        return $value;
    }

    private function occurrencesInApp(string $needle): int
    {
        if (isset(self::$occurrences[$needle])) {
            return self::$occurrences[$needle];
        }

        $total = 0;

        /** @var \SplFileInfo $file */
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path('app'), \RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() === 'php') {
                $total += substr_count((string) file_get_contents($file->getPathname()), $needle);
            }
        }

        return self::$occurrences[$needle] = $total;
    }

    /**
     * @return array<array-key, mixed>
     */
    private function critical(): array
    {
        $critical = \GateScope::gates((string) file_get_contents(base_path('config/docup.php')))['security_critical'] ?? [];

        return is_array($critical) ? $critical : [];
    }
}
