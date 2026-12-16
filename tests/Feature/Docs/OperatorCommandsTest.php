<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Docs;

use App\Auth\Capability;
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

        $order = substr($page, (int) strpos($page, '## What is not here'));
        $at = array_map(static fn (string $step): int|false => strpos($order, $step), [
            '`docup:backup`', 'git checkout v', 'docker compose up -d', '`docup:upgrade --confirm`',
        ]);

        $this->assertNotContains(false, $at, 'a step is missing from the upgrade order');
        $sorted = $at;
        sort($sorted);
        $this->assertSame($sorted, $at, 'the upgrade steps are out of order');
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
