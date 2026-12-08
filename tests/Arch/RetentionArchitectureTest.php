<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Arch;

use App\Retention\Retention;
use App\Retention\RetentionClass;
use Tests\TestCase;

/**
 * 🛑 §8.22.8's "one retention table", enforced rather than asserted.
 *
 * `RetentionRegistryTest` proves the block is complete and internally
 * consistent. This file proves it is the ONLY one — which is the part of the
 * clause that decays, because nothing stops the next phase from reading an
 * environment variable a second time or applying bounds of its own, and a
 * second number that agrees today is the dangerous one: nothing notices when
 * only one of the two gets updated.
 *
 * The clause states its own reason, and it is a failure mode rather than a
 * preference: "Scattered, mutually inconsistent retention numbers are how a
 * compliance claim quietly becomes false."
 */
final class RetentionArchitectureTest extends TestCase
{
    /**
     * 🛑 A §20.3 retention variable is read in `config/retention.php` and
     * nowhere else.
     *
     * Before Phase 35 these figures lived in seven places and four of the
     * seven enforced no bounds at all, so an operator who set
     * `DOCUP_WEBHOOK_DELIVERY_RETENTION_DAYS=1` had the value read in one
     * file, defaulted in a second and clamped in a third.
     *
     * A comment NAMING a variable is fine, and deliberately so: the comments
     * recording where each figure used to live are worth more than the silence
     * a looser rule would reward. Only a call counts.
     */
    public function test_only_the_retention_block_reads_a_retention_variable(): void
    {
        $retention = app(Retention::class);

        $variables = [];

        foreach (RetentionClass::cases() as $class) {
            $variable = $retention->variable($class);

            if ($variable !== null) {
                $variables[$variable] = $class->value;
            }
        }

        $this->assertGreaterThan(
            10,
            count($variables),
            'the registry declares almost no variables, so this test would prove nothing',
        );

        $offenders = [];

        foreach ($this->phpSources() as $relative => $source) {
            if ($relative === 'config/retention.php') {
                continue;
            }

            foreach ($variables as $variable => $class) {
                $pattern = '/\b(env|getenv)\(\s*[\'"]'.preg_quote($variable, '/').'[\'"]/';

                if (preg_match($pattern, $this->withoutComments($source)) === 1) {
                    $offenders[] = $relative.' reads '.$variable.' ('.$class.')';
                }
            }
        }

        sort($offenders);

        $this->assertSame(
            [],
            $offenders,
            'SPEC 8.22.8: a SPEC 20.3 retention figure is read in `config/retention.php` and nowhere else, so the '
                .'period published and the period applied cannot drift apart: '.implode('; ', $offenders),
        );
    }

    /**
     * 🛑 And nothing outside the registry applies bounds of its own.
     *
     * The clamp is §8.22.8's "minimum and maximum bounds per class", and it is
     * reported — by `doctor` and by `retention:report` — precisely so an
     * operator can see that the figure in force is not the one they wrote. A
     * second clamp is worse than none: `PruneWebhookDeliveriesCommand` held
     * `max(7, min(90, $days))` of its own until Phase 35, so the figure
     * actually applied could differ from the figure the one report said was in
     * force, and the report is what an operator is asked to trust.
     */
    public function test_nothing_outside_the_registry_clamps_a_retention_figure(): void
    {
        $offenders = [];

        foreach ($this->phpSources() as $relative => $source) {
            if (str_starts_with($relative, 'app/Retention/')) {
                continue;
            }

            if (! str_contains(strtolower($source), 'retention')) {
                continue;
            }

            /*
             * Comments stripped before matching, because the comment in
             * `PruneWebhookDeliveriesCommand` that records the clamp this
             * phase REMOVED quotes it verbatim — and a rule that punished
             * that comment would be a rule that rewards deleting the record
             * of why the code looks the way it does.
             */
            $code = $this->withoutComments($source);

            // `max(7, min(90, $x))` and `min(90, max(7, $x))` — a bound pair
            // applied inline, which is the shape the registry replaced.
            if (preg_match('/\b(max|min)\(\s*\d+\s*,\s*(min|max)\(/', $code) === 1) {
                $offenders[] = $relative;
            }
        }

        sort($offenders);

        $this->assertSame(
            [],
            $offenders,
            'SPEC 20.3\'s bounds are applied once, in `App\Retention\Retention`, and reported. A second clamp '
                .'makes the one report wrong: '.implode('; ', $offenders),
        );
    }

    /**
     * 🛑 The mandatory purge is scheduled, and is not behind a flag.
     *
     * §8.22.6: `deleted_at` is a recovery window, "not an operator-optional
     * one". If the hard purge is conditional on configuration then "deleted"
     * means "hidden", and the erasure promise in §8.22.9 is unprovable — the
     * rows are still there, the export still finds them, and the only thing
     * that changed is the dashboard.
     *
     * So the schedule entry is asserted to exist, and asserted not to sit
     * behind a `when()`, an `env()` or a `config()` test.
     */
    public function test_the_mandatory_purge_is_scheduled_unconditionally(): void
    {
        $schedule = (string) file_get_contents(base_path('routes/console.php'));

        $this->assertStringContainsString(
            "Schedule::command('docup:purge')",
            $schedule,
            'SPEC 8.22.6: the 30-day hard purge is a scheduled job, not a thing an operator remembers to run',
        );

        /** @var list<string> $lines */
        $lines = preg_split('/\r?\n/', $schedule) ?: [];

        foreach ($lines as $index => $line) {
            if (! str_contains($line, "Schedule::command('docup:purge')")) {
                continue;
            }

            // The whole chained statement, to its terminating semicolon.
            $statement = '';

            for ($cursor = $index; $cursor < count($lines); $cursor++) {
                $statement .= $lines[$cursor]."\n";

                if (str_contains($lines[$cursor], ';')) {
                    break;
                }
            }

            foreach (['->when(', '->skip(', 'env(', 'config('] as $conditional) {
                $this->assertStringNotContainsString(
                    $conditional,
                    $statement,
                    'SPEC 8.22.6: the hard purge is not operator-optional, so its schedule entry carries no condition',
                );
            }

            return;
        }

        $this->fail('the purge schedule entry was not found, so nothing was checked');
    }

    /**
     * The source with every comment removed, so a rule about CODE is not
     * triggered by prose about code.
     */
    private function withoutComments(string $source): string
    {
        $code = '';

        foreach (token_get_all($source) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            $code .= is_array($token) ? $token[1] : $token;
        }

        return $code;
    }

    /**
     * Every first-party PHP source under `app/` and `config/`, keyed by its
     * repository-relative path with forward slashes.
     *
     * @return array<string, string>
     */
    private function phpSources(): array
    {
        $sources = [];
        $base = str_replace('\\', '/', base_path()).'/';

        foreach ([app_path(), config_path()] as $root) {
            /** @var \RecursiveIteratorIterator<\RecursiveDirectoryIterator> $files */
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root));

            foreach ($files as $file) {
                if (! $file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                    continue;
                }

                $path = str_replace('\\', '/', (string) $file->getRealPath());

                $sources[str_replace($base, '', $path)] = (string) file_get_contents($path);
            }
        }

        ksort($sources);

        return $sources;
    }
}
