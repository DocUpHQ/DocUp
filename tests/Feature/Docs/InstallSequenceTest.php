<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Docs;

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
        $readme = $this->commands($this->between((string) file_get_contents(base_path('README.md')), '## Install it', '### 7. Open it'));
        $guide = $this->commands($this->between((string) file_get_contents(base_path('docs/operator/docs/installing.md')), '# Installing', '## What `docup:install` checks'));

        // Clone and enter are the README's alone: the guide starts in the tree.
        $readme = array_values(array_filter($readme, static fn (string $line): bool => ! preg_match('/^(?:git clone|cd) /', $line)));

        $this->assertContains('docker compose exec app php artisan docup:install', $guide, 'the guide must prepare the installation with docup:install');
        $this->assertSame($readme, $guide);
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
