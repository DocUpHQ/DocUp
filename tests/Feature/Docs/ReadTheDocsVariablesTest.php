<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Docs;

use App\Builds\BuildEnvironment;
use App\Docs\GeneratedBlocks;
use App\Docs\ReadTheDocsVariables;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * 🛑 §8.4.13: the migration guide carries the fourteen-variable table (RM-109).
 *
 * "The full 14-variable table with each variable's scope and value source MUST
 * ship in the migration guide." No page under `docs/` named one of them. These
 * fail on that guide, and on any table that drifts from what a build is given.
 */
final class ReadTheDocsVariablesTest extends TestCase
{
    private const string PAGE = 'docs/operator/docs/migrating.md';

    #[Test]
    public function the_guide_lists_every_variable_a_build_is_given_and_no_other(): void
    {
        $page = $this->page();
        preg_match_all('/^\| `(READTHEDOCS[A-Z_]*)` \|/m', $page, $listed);

        $this->assertSame(BuildEnvironment::readTheDocsAliases(), $listed[1]);
        $this->assertCount(14, $listed[1]);
    }

    /**
     * 🛑 What reaches the container is what the guide says reaches it: the
     * four "never set" rows are exactly the four absent from the container's
     * environment, and every other row is present with its DocUp twin.
     */
    #[Test]
    public function the_never_set_rows_are_exactly_the_ones_the_container_lacks(): void
    {
        $container = (new BuildEnvironment('docs.example.com', 'c', 'https://example.com/r.git', 'main', str_repeat('0', 40), 'main'))->forContainer();
        $page = $this->page();

        foreach (BuildEnvironment::readTheDocsAliases() as $name) {
            $this->assertSame(1, preg_match('/^\| `'.$name.'` \| (\w+) \| ([^|]+) \| ([^\n]+) \|$/m', $page, $row), $name.' has no row');

            if (array_key_exists($name, $container)) {
                $this->assertStringNotContainsString('never set', $row[3] ?? '', $name.' reaches the container');
                $twin = $name === 'READTHEDOCS' ? 'DOCUP' : 'DOCUP_'.substr($name, strlen('READTHEDOCS_'));
                $this->assertSame('`'.$twin.'`', trim($row[2] ?? ''));
                $this->assertSame($container[$name], $container[$twin] ?? null, $twin.' must carry the same value');
            } else {
                $this->assertStringContainsString('**never set**', $row[3] ?? '', $name.' never reaches the container and the guide must say so');
                $this->assertSame('project', $row[1] ?? null);
            }
        }
    }

    #[Test]
    public function the_paths_in_the_table_are_the_ones_the_build_uses(): void
    {
        $this->assertStringContainsString('| `READTHEDOCS_OUTPUT` | installation | `DOCUP_OUTPUT` | `'.BuildEnvironment::OUTPUT_PATH.'`', ReadTheDocsVariables::toMarkdown());
    }

    #[Test]
    public function the_committed_table_is_current_and_the_unavailable_mode_is_stated(): void
    {
        $page = $this->page();

        $this->assertSame($page, GeneratedBlocks::replace($page, 'readthedocs-variables', ReadTheDocsVariables::toMarkdown()), 'run `php artisan docup:docs:render`');
        $this->assertStringContainsString('**`build_context_mode: project_bound` is not available.**', $page);

        // RM-270: the page names the refusal the pipeline actually raises.
        $this->assertStringContainsString('`config.project_bound_unavailable`', $page);
        $this->assertStringContainsString("'project_bound_unavailable'", (string) file_get_contents(base_path('app/Builds/BuildPipeline.php')));
    }

    private function page(): string
    {
        return (string) file_get_contents(base_path(self::PAGE));
    }
}
