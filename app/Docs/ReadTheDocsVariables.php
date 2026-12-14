<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Docs;

use App\Builds\BuildEnvironment;
use App\Builds\EnvironmentScope;

/**
 * §8.4.13's table of the fourteen `READTHEDOCS_*` variables, for the migration
 * guide, generated from {@see BuildEnvironment}.
 *
 * "The full 14-variable table with each variable's scope and value source MUST
 * ship in the migration guide." It did not: no page under `docs/` named a
 * single one (RM-109). Thousands of `conf.py` files branch on these, so an
 * operator migrating from Read the Docs needs to know which arrive, with what,
 * and which never do.
 *
 * 🛑 The names and scopes come from `byScope()`, the same map that injects
 * them, so the table cannot list a variable that is not set or omit one that
 * is. Only the sentence describing where each value comes from is written
 * here, and {@see toMarkdown()} refuses a variable that has none.
 */
final class ReadTheDocsVariables
{
    /**
     * Where each value comes from, in an operator's words.
     *
     * @var array<string, string>
     */
    private const array SOURCES = [
        'READTHEDOCS' => 'always the literal `True`, the exact string `conf.py` files compare against',
        'READTHEDOCS_OUTPUT' => '`'.BuildEnvironment::OUTPUT_PATH.'`, the directory a build writes its site into',
        'READTHEDOCS_VIRTUALENV_PATH' => '`'.BuildEnvironment::VIRTUALENV_PATH.'`',
        'READTHEDOCS_REPOSITORY_PATH' => '`'.BuildEnvironment::REPOSITORY_PATH.'`, the checked-out source',
        'READTHEDOCS_PRODUCTION_DOMAIN' => 'the installation\'s documentation origin (`DOCUP_DOCS_APEX`), not a project\'s domain',
        'READTHEDOCS_GIT_CLONE_URL' => 'the component\'s repository URL, with any credentials removed',
        'READTHEDOCS_GIT_IDENTIFIER' => 'the ref being built: a branch or tag name',
        'READTHEDOCS_GIT_COMMIT_HASH' => 'the full commit SHA being built',
        'READTHEDOCS_VERSION_NAME' => 'the **ref\'s** label (`main`, `v2.1`), which the component owns',
        'READTHEDOCS_VERSION_TYPE' => '`branch`, `tag` or `external`',
        'READTHEDOCS_PROJECT' => '**never set**: a build is shared by every project that mounts it',
        'READTHEDOCS_VERSION' => '**never set**: the consuming project\'s version slug, which differs per project',
        'READTHEDOCS_LANGUAGE' => '**never set**: the consuming project\'s language',
        'READTHEDOCS_CANONICAL_URL' => '**never set**: the canonical URL is emitted when the page is served (§8.11.9), because it changes per domain',
    ];

    /**
     * The markdown table, one row per variable, sorted by name.
     *
     * @return string the block body, without its markers
     *
     * @throws \LogicException when a variable the build injects has no source sentence here
     */
    public static function toMarkdown(): string
    {
        $scopes = (new BuildEnvironment('docs.example.com', 'c', 'https://example.com/r.git', 'main', str_repeat('0', 40), 'main'))->byScope();
        $rows = [];

        foreach ($scopes as $scope => $variables) {
            foreach (array_keys($variables) as $name) {
                if (! str_starts_with($name, 'READTHEDOCS')) {
                    continue;
                }

                $source = self::SOURCES[$name] ?? throw new \LogicException($name.' is injected and has no source in '.self::class);
                $docup = $name === 'READTHEDOCS' ? 'DOCUP' : 'DOCUP_'.substr($name, strlen('READTHEDOCS_'));
                $alias = $scope === EnvironmentScope::Project->value || ! array_key_exists($docup, $variables) ? '—' : '`'.$docup.'`';

                $rows[$name] = sprintf('| `%s` | %s | %s | %s |', $name, $scope, $alias, $source);
            }
        }

        ksort($rows);

        return implode("\n", [
            '| Variable | Scope | DocUp name | Value |',
            '|---|---|---|---|',
            ...array_values($rows),
        ]);
    }
}
