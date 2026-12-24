<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Docs;

use App\Auth\Capability;
use App\Unsafe\UnsafeMode;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The commands the guides tell an operator to paste are commands that work (RM-92).
 *
 * The review's spot-check of five pages found four that did not: an upgrade
 * that pulled an image DocUp does not publish, a cron line naming an
 * executable that does not exist and carrying `%` that cron would split, an
 * author example that runs `git` against a checkout with no `.git`, and a
 * README that promised a dashboard form no route serves. Each failed on main.
 */
final class OperatorCommandsTest extends TestCase
{
    /**
     * §15.3: the release checked out decides which images run, because
     * compose.yaml names them by its version. So the order is checkout, up,
     * then migrate: before `up` the old images would run the old migrations.
     */
    #[Test]
    public function the_upgrade_order_starts_the_releases_images_before_it_migrates(): void
    {
        $page = $this->read('docs/operator/docs/upgrading.md');

        $order = substr($page, (int) strpos($page, '## Upgrade, step by step'));
        $at = array_map(static fn (string $step): int|false => strpos($order, $step), [
            '`docup:backup`', 'git checkout v', 'docker compose up -d', '`docup:upgrade --confirm`',
        ]);

        $this->assertNotContains(false, $at, 'a step is missing from the upgrade order');
        $sorted = $at;
        sort($sorted);
        $this->assertSame($sorted, $at, 'the upgrade steps are out of order');
    }

    /**
     * Every `docup:` command `.env.example` and the configuration files name
     * is a command: they named `docup:retention`, which is not, beside the
     * setting it was meant to report (RM-780, B37-9).
     */
    #[Test]
    public function every_command_the_example_and_the_configuration_name_exists(): void
    {
        $commands = array_keys($this->app->make(Kernel::class)->all());
        $text = (string) file_get_contents(base_path('.env.example'));

        foreach (glob(base_path('config/*.php')) ?: [] as $file) {
            $text .= (string) file_get_contents($file);
        }

        preg_match_all('/`(?:php artisan )?(docup:[a-z][a-z:-]*[a-z])/', $text, $named);
        $this->assertGreaterThan(10, count(array_unique($named[1])));

        // config/docup.php names this one as the command that never existed.
        $history = ['docup:gate'];

        $this->assertSame([], array_values(array_diff(array_unique($named[1]), $commands, $history)), 'named in .env.example or config/ and not a command');
    }

    /**
     * 🛑 cron turns an unescaped `%` into a newline, and the host has no
     * `docup` executable: every operator command is Artisan in the container.
     */
    #[Test]
    public function every_cron_line_in_the_guides_runs_artisan_and_has_no_bare_percent(): void
    {
        $lines = [];

        foreach (glob(base_path('docs/operator/docs/*.md')) ?: [] as $file) {
            foreach ($this->codeLines((string) file_get_contents($file)) as $line) {
                // Five schedule fields, each digits, `*`, `/`, `,` or `-`, and the first opening with a digit or `*`.
                if (preg_match('/^(?=[\d*])([\d*\/,-]+\s+){5}\S/', $line) === 1) {
                    $lines[basename($file).': '.$line] = $line;
                }
            }

            $this->assertDoesNotMatchRegularExpression('/^\s*(\S+\s+){0,6}docup [a-z]/m', implode("\n", $this->codeLines((string) file_get_contents($file))), basename($file).' runs a `docup` executable that does not exist');
        }

        $this->assertNotSame([], $lines, 'backup.md carries a cron example');

        foreach ($lines as $where => $line) {
            $this->assertStringContainsString('php artisan docup:', $line, $where);
            $this->assertDoesNotMatchRegularExpression('/(?<!\\\\)%/', $line, $where.' — cron splits the line at %');
        }
    }

    /**
     * Every option a guide gives a `docup:` command is one it has (RM-289).
     *
     * Two pages told an operator to filter the audit export with an option
     * that was never written.
     */
    #[Test]
    public function every_option_the_guides_give_a_command_exists(): void
    {
        $commands = $this->app->make(Kernel::class)->all();
        // What Artisan itself takes, whichever command it is given.
        $everywhere = ['no-interaction', 'no-ansi', 'ansi', 'env', 'help', 'quiet', 'verbose', 'version'];
        $missing = [];
        $checked = 0;

        foreach ($this->guides() as $name => $markdown) {
            // A command continued over several lines is one command.
            preg_match_all('/\b(docup:[a-z:-]*[a-z])\b([^`|\n]*)/', str_replace("\\\n", ' ', $markdown), $uses, PREG_SET_ORDER);

            foreach ($uses as [, $command, $rest]) {
                preg_match_all('/(?<![\w-])--([a-z][a-z-]+)/', $rest, $options);

                foreach (array_diff($options[1], $everywhere) as $option) {
                    $checked++;

                    if (! isset($commands[$command]) || ! $commands[$command]->getDefinition()->hasOption($option)) {
                        $missing[] = "{$name}: {$command} --{$option}";
                    }
                }
            }
        }

        $this->assertSame([], $missing);
        $this->assertGreaterThan(50, $checked, 'the guides give commands far more options than that, so the pattern has stopped matching');
    }

    /**
     * SPEC 8.19.1: a path a guide tells somebody to call is one DocUp answers.
     */
    #[Test]
    public function every_api_path_the_guides_name_exists(): void
    {
        $routes = [];

        foreach (Route::getRoutes()->getRoutes() as $route) {
            $routes[$this->shape('/'.$route->uri())] = true;
        }

        $missing = [];
        $checked = 0;

        foreach ($this->guides() as $name => $markdown) {
            // Read the Docs has an /api/v3 of its own, which the migration page calls.
            preg_match_all('#(?<!readthedocs\.org)/api/v3/[A-Za-z0-9_./{}<>$?=&-]*[A-Za-z0-9}>]#', $markdown, $paths);

            foreach (array_unique($paths[0]) as $path) {
                $checked++;

                if (! isset($routes[$this->shape($path)])) {
                    $missing[] = "{$name}: {$path}";
                }
            }
        }

        $this->assertSame([], $missing);
        $this->assertGreaterThan(20, $checked, 'the guides name more paths than that, so the pattern has stopped matching');
    }

    /**
     * Every setting a guide names is one DocUp reads (RM-289).
     *
     * Client-certificate sign-in could not be set up from the guide, because
     * two of its four settings were written under other names.
     */
    #[Test]
    public function every_setting_the_guides_name_is_read(): void
    {
        // Names the reader's own shell or proxy holds, and DocUp never sees.
        $theirs = ['DOCUP_TOKEN', 'DOCUP_URL', 'DOCUP_ASSERTION_SECRET'];
        // And settings DocUp no longer reads, which a guide names so the line can be deleted.
        $theirs = [...$theirs, ...array_keys(UnsafeMode::WITHDRAWN)];
        $read = $this->read('.env.example').$this->read('compose.yaml').$this->read('deploy/Dockerfile').$this->read('app/Config/HtmlContext.php');

        // The last group sets the variables a build is given, which the author guide names.
        foreach ([...glob(base_path('config/*.php')) ?: [], ...glob(base_path('compose.*.yaml')) ?: [], ...glob(base_path('deploy/*.sh')) ?: [], ...glob(base_path('app/Builds/{,*/}*.php'), GLOB_BRACE) ?: []] as $file) {
            $read .= (string) file_get_contents($file);
        }

        $missing = [];
        $checked = 0;

        foreach ($this->guides() as $name => $markdown) {
            preg_match_all('/\b(?:DOCUP|APP|DB|REDIS|MAIL|LOG|SESSION|QUEUE|CACHE)_[A-Z0-9_]*[A-Z0-9]\b/', $markdown, $settings);

            foreach (array_diff(array_unique($settings[0]), $theirs) as $setting) {
                $checked++;

                if (preg_match('/\b'.$setting.'\b/', $read) !== 1) {
                    $missing[] = "{$name}: {$setting}";
                }
            }
        }

        $this->assertSame([], $missing);
        $this->assertGreaterThan(100, $checked, 'the guides name far more settings than that, so the pattern has stopped matching');
    }

    /** `deploy/fetch-entrypoint.sh` removes `.git`, and builds run under `set -euo pipefail`. */
    #[Test]
    public function no_author_example_runs_git_against_a_checkout_without_git(): void
    {
        foreach (glob(base_path('docs/author/docs/*.md')) ?: [] as $file) {
            foreach ($this->codeLines((string) file_get_contents($file)) as $line) {
                $this->assertDoesNotMatchRegularExpression('/^\s*-\s+git\s/', $line, basename($file).': '.$line);
            }
        }

        $this->assertStringContainsString('rm -rf "$TARGET/.git"', $this->read('deploy/fetch-entrypoint.sh'), 'the guide explains the removal; if it stops, revisit the guide');
    }

    /**
     * The README's first-project path is the route table's: every endpoint
     * it names is a POST that exists, and the token it mints carries every
     * capability those endpoints demand — no more is needed and none is missing.
     */
    #[Test]
    public function the_readme_first_project_path_matches_the_routes_and_their_capabilities(): void
    {
        $readme = $this->read('README.md');

        $this->assertStringNotContainsString('including the first built project', $readme);
        $this->assertStringNotContainsString('add a project pointing at a repository', $readme);

        preg_match_all('/--capability=([a-z.]+)/', $readme, $minted);
        $granted = $minted[1];

        foreach ($granted as $value) {
            $this->assertNotNull(Capability::tryFrom($value), 'no capability "'.$value.'"');
        }

        preg_match_all('#`POST (/[a-z0-9_/{}.-]+)`#', $readme, $named);
        $this->assertGreaterThanOrEqual(7, count($named[1]));

        foreach ($named[1] as $path) {
            $route = $this->postRoute($path);
            $this->assertInstanceOf(RouteDefinition::class, $route, 'no POST '.$path);

            foreach ($route->gatherMiddleware() as $middleware) {
                if (is_string($middleware) && str_starts_with($middleware, 'token.can:')) {
                    $this->assertContains(substr($middleware, strlen('token.can:')), $granted, 'POST '.$path.' needs it');
                }
            }
        }

        $this->assertInstanceOf(RouteDefinition::class, $this->postRoute('/_/webhook/{integration}'));
    }

    /** §9.4's list is a floor; `phpstan-strict.neon` is the list. */
    #[Test]
    public function contributing_does_not_shrink_the_strict_tier_to_four_directories(): void
    {
        $contributing = $this->read('CONTRIBUTING.md');
        $neon = $this->read('phpstan-strict.neon');

        $this->assertStringContainsString('Level 9 applies to every directory `phpstan-strict.neon` lists.', $contributing);
        $this->assertGreaterThan(4, preg_match_all('#^\s+- app/#m', $neon));

        foreach (['Serving', 'Auth', 'Artifacts', 'Config'] as $named) {
            $this->assertStringContainsString('- app/'.$named, $neon);
            $this->assertFileExists(base_path('app/'.$named.'/README.md'));
        }
    }

    private function postRoute(string $path): ?RouteDefinition
    {
        foreach (Route::getRoutes()->getRoutes() as $route) {
            if ('/'.ltrim($route->uri(), '/') === $path && in_array('POST', $route->methods(), true)) {
                return $route;
            }
        }

        return null;
    }

    /** @return array<string, string> the README, every page of both guides, and what AI agents are given (§8.25), by path */
    private function guides(): array
    {
        $pages = [];
        $agents = [base_path('AGENTS.md'), ...glob(base_path('agents/*.md')) ?: [], ...glob(base_path('skills/{,*/,*/references/}*.md'), GLOB_BRACE) ?: []];

        foreach ([base_path('README.md'), ...glob(base_path('docs/*/docs/*.md')) ?: [], ...$agents] as $file) {
            $pages[substr($file, strlen(base_path()) + 1)] = (string) file_get_contents($file);
        }

        return $pages;
    }

    /**
     * An API path as a pattern-free shape: every parameter, whether a guide
     * writes `{project}`, `<id>` or `$PROJECT`, becomes `{}`. So does the
     * example project and version the agent pages spell out, which are there
     * so that a command runs as it is written.
     */
    private function shape(string $path): string
    {
        $path = (string) preg_replace('/\?.*$/', '', $path);

        return rtrim((string) preg_replace('#/(?:\{[^/]*\}|<[^/]*>|\$[A-Z_]+|handbook(?=/|$)|latest(?=/|$))#', '/{}', $path), '/');
    }

    /** @return list<string> the lines inside fenced code blocks */
    private function codeLines(string $markdown): array
    {
        preg_match_all('/^\s*```[^\n]*\n(.*?)^\s*```/ms', $markdown, $blocks);

        return array_values(array_filter(explode("\n", implode("\n", $blocks[1])), static fn (string $line): bool => trim($line) !== ''));
    }

    private function read(string $path): string
    {
        return (string) file_get_contents(base_path($path));
    }
}
