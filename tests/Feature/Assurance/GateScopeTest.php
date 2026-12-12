<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Assurance;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * 🛑 The decrease check sees scope as well as numbers, and the mutation gate
 * is computed from the diff (Phase 45, Q-02 and Q-03).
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
        $this->assertSame(1, $manifest['workflow.mutation_uncovered_check']['value']);
        $this->assertSame(0, $manifest['workflow.mutation_narrowing_flags']['value'], 'nothing may narrow the mutation run');
        $this->assertSame(1, $manifest['health.ratchet']['value']);
        $this->assertSame(100, $manifest['health.method_code_lines_ceiling']['value']);
        $this->assertSame(1000, $manifest['health.class_code_lines_ceiling']['value']);
        $this->assertGreaterThan(0, $manifest['health.undocumented']['value']);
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
            'config/docup.php' => fn (string $text): string => str_replace("'mutation_min_score' => 75", "'mutation_min_score' => 80", $text),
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
            'the corpus driver floor lowered' => ['config/docup.php', fn (string $t): string => str_replace("'corpus_min_drivers' => 20", "'corpus_min_drivers' => 2", $t), '[gates.corpus_min_drivers] decreased: 20 -> 2'],
            'uncovered mutants dropped from the score' => ['.github/workflows/gate.yml', fn (string $t): string => str_replace("            --mutate \\\n", "            --mutate \\\n            --covered-only \\\n", $t), '[workflow.mutation_narrowing_flags] increased: 0 -> 1'],
            'the uncovered check removed' => ['.github/workflows/gate.yml', fn (string $t): string => str_replace('mutation_max_uncovered', 'mutation_max_uncounted', $t), '[workflow.mutation_uncovered_check] decreased: 1 -> 0'],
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
            'tests' => 'tests/Feature/Domains tests/Feature/Tls/TlsConfigurationTest.php',
        ]], $changed);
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
