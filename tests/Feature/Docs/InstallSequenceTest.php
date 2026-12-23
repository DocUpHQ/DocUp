<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Docs;

use App\Support\Origins;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * 🛑 The README and the operator guide give one install sequence (RM-32, A-03).
 *
 * The two used to disagree. The guide migrated with `migrate --force` and left
 * out both builds, `docup:install` and the second `up`. An operator following
 * the guide got an installation with no administrator, no audit key and a
 * blank dashboard. Each document still explains the steps in its own words;
 * the commands, in order, must be the same.
 */
final class InstallSequenceTest extends TestCase
{
    /** The commands an install runs, and the shell lines that are not commands. */
    private const string COMMAND = '/^(?:cp|sed|docker|git clone|cd) /';

    #[Test]
    public function the_operator_guide_gives_the_readmes_install_sequence(): void
    {
        $readme = $this->commands($this->between((string) file_get_contents(base_path('README.md')), '## Install it', '### 6. Open it'));
        $guide = $this->commands($this->between((string) file_get_contents(base_path('docs/operator/docs/installing.md')), '# Install DocUp', '## The images'));

        // Clone and enter are the README's alone: the guide starts in the tree.
        $readme = array_values(array_filter($readme, static fn (string $line): bool => ! preg_match('/^(?:git clone|cd) /', $line)));

        $this->assertContains('docker compose exec app php artisan docup:install', $guide, 'the guide must prepare the installation with docup:install');
        $this->assertSame($readme, $guide);
    }

    /**
     * RM-382: the example hostnames are ones DocUp starts with.
     *
     * Both documents put the previews under the documentation's own domain,
     * which `Origins::assert()` refuses, so an operator who followed the
     * example got containers that restart for ever.
     */
    #[Test]
    public function the_example_hostnames_are_ones_docup_starts_with(): void
    {
        foreach (['README.md', 'docs/operator/docs/installing.md'] as $document) {
            $text = (string) file_get_contents(base_path($document));
            $this->assertSame(1, preg_match('/```dotenv\n(DOCUP_APP_HOST=.*?)```/s', $text, $block), "no hostnames in {$document}");
            preg_match_all('/^(DOCUP_[A-Z_]+)=(.*)$/m', $block[1] ?? '', $pairs);
            $hosts = array_combine($pairs[1], $pairs[2]);

            $this->assertSame(['DOCUP_APP_HOST', 'DOCUP_DOCS_APEX', 'DOCUP_PREVIEW_APEX', 'DOCUP_ASSET_HOST'], array_keys($hosts), $document);
            Origins::assert($hosts['DOCUP_APP_HOST'], $hosts['DOCUP_DOCS_APEX'], $hosts['DOCUP_PREVIEW_APEX'], false);
            $this->assertFalse(Origins::shareRegistrableDomain($hosts['DOCUP_ASSET_HOST'], $hosts['DOCUP_APP_HOST']), $document);

            // The preview hostname the text offers must be on a domain of its own as well.
            $this->assertSame(1, preg_match('/such as\s+`(previews\.[a-z.]+)`/', $text, $offered), "no preview hostname offered in {$document}");
            Origins::assert($hosts['DOCUP_APP_HOST'], $hosts['DOCUP_DOCS_APEX'], $offered[1] ?? '', false);
        }
    }

    /**
     * 🛑 RM-756: each setup fills every setting the compose files refuse to
     * start without, before its first `docker compose up`. `.env.example`
     * ships the database passwords empty and compose.yaml requires them with
     * `${VAR:?}`, so CONTRIBUTING's sequence stopped at its first `up`.
     */
    #[Test]
    public function each_setup_fills_the_required_blank_settings_before_its_first_up(): void
    {
        $required = [];

        foreach (['compose.yaml', 'compose.dev.yaml', 'compose.source.yaml'] as $file) {
            preg_match_all('/\$\{([A-Z0-9_]+):\?/', (string) file_get_contents(base_path($file)), $names);
            $required = [...$required, ...$names[1]];
        }

        preg_match_all('/^([A-Z0-9_]+)=$/m', (string) file_get_contents(base_path('.env.example')), $blank);
        $required = array_values(array_unique(array_intersect($required, $blank[1])));
        $this->assertContains('DB_PASSWORD', $required, 'the guard must see the password compose refuses to start without');

        $setups = [
            'README.md' => $this->between((string) file_get_contents(base_path('README.md')), '## Install it', '### 6. Open it'),
            'CONTRIBUTING.md' => $this->between((string) file_get_contents(base_path('CONTRIBUTING.md')), '## 3. Local setup', '## 4.'),
        ];

        foreach ($setups as $document => $section) {
            $before = [];

            foreach ($this->commands($section) as $command) {
                if (str_starts_with($command, 'docker compose up')) {
                    break;
                }

                $before[] = $command;
            }

            $edits = implode("\n", array_filter($before, static fn (string $line): bool => str_starts_with($line, 'sed ')));

            foreach ($required as $name) {
                $this->assertMatchesRegularExpression(
                    '/s[|\/]\^'.$name.'=\$[|\/]/',
                    $edits,
                    "{$document} reaches `docker compose up` with {$name} empty, which compose refuses",
                );
            }
        }
    }

    /** The guard: a sequence that differs, by one dropped command, fails. */
    #[Test]
    public function a_dropped_command_is_seen(): void
    {
        $full = "```bash\ndocker compose up -d\n```\n```bash\ndocker compose exec app php artisan docup:install\n```\n";

        $this->assertSame(['docker compose up -d', 'docker compose exec app php artisan docup:install'], $this->commands($full));
        $this->assertNotSame($this->commands($full), $this->commands("```bash\ndocker compose up -d\n```\n"));
    }

    private function between(string $text, string $from, string $to): string
    {
        $start = strpos($text, $from);
        $this->assertNotFalse($start, "no '{$from}'");
        $end = strpos($text, $to, $start);
        $this->assertNotFalse($end, "no '{$to}' after '{$from}'");

        return substr($text, $start, $end - $start);
    }

    /**
     * Every command line inside a fenced shell block, in order.
     *
     * @return list<string>
     */
    private function commands(string $markdown): array
    {
        $commands = [];
        $fence = null;

        // Line by line, so a block of another language (`dotenv`) cannot pair
        // its closing fence with the next block's opening one.
        foreach (explode("\n", $markdown) as $line) {
            $line = trim($line);

            if (str_starts_with($line, '```')) {
                $fence = $fence === null ? substr($line, 3) : null;

                continue;
            }

            if (in_array($fence, ['bash', 'sh', ''], true) && preg_match(self::COMMAND, $line) === 1) {
                $commands[] = $line;
            }
        }

        return $commands;
    }
}
