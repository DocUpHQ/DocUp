<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Builds;

use Symfony\Component\Process\Process;
use Tests\Support\RequiresBuildImages;
use Tests\TestCase;

/**
 * 🛑 RM-583 (§8.3.5): the fetcher checks out the submodules the worker names,
 * one level deep, and none when it names none.
 *
 * The opt-in and the `submodules` keys were accepted and ignored: no `git
 * submodule` command ran in any mode, so a site built with empty submodule
 * directories and nobody was told. Run against the real fetch image, with
 * the entrypoint from this checkout, over file:// as FetchPullRequestRefTest
 * does.
 */
final class FetchSubmodulesTest extends TestCase
{
    use RequiresBuildImages;

    public function test_the_named_submodules_are_checked_out_one_level_deep(): void
    {
        $this->requireBuildImages(['docup/fetch:1']);

        $out = $this->fetchInImage('all', '');

        $this->assertSame('from the submodule', $out['theme']);
        $this->assertSame('0', $out['nested'], '🛑 a submodule of a submodule was fetched');
        $this->assertSame('2', $out['fetched']);
        $this->assertSame('0', $out['dotgit'], 'a .git was left for the build');
    }

    public function test_an_excluded_submodule_is_left_empty(): void
    {
        $this->requireBuildImages(['docup/fetch:1']);

        $out = $this->fetchInImage('all', 'vendor/theme');

        $this->assertSame('', $out['theme']);
        $this->assertSame('1', $out['fetched']);
    }

    public function test_no_submodules_are_fetched_unless_named(): void
    {
        $this->requireBuildImages(['docup/fetch:1']);

        $out = $this->fetchInImage('', '');

        $this->assertSame('', $out['theme']);
        $this->assertSame('0', $out['fetched']);
    }

    /**
     * A repository with two submodules, one of which has its own; then a
     * checkout with the given submodule environment.
     *
     * @return array<string, string>
     */
    private function fetchInImage(string $include, string $exclude): array
    {
        $script = <<<'SH'
            set -eu
            cd /workspace
            commit() { git -c user.email=f@docup.invalid -c user.name=f -c protocol.file.allow=always "$@"; }
            for name in nested theme extra; do
                git init -q --bare --initial-branch=main $name.git
                git init -q w-$name
                printf 'from the %s\n' "$( [ $name = theme ] && echo submodule || echo $name )" > w-$name/README.md
                git -C w-$name add -A
                commit -C w-$name commit -q -m $name
                git -C w-$name push -q ../$name.git HEAD:refs/heads/main
            done
            commit -C w-theme submodule add -q ../nested.git deep
            commit -C w-theme commit -q -m deep
            git -C w-theme push -q ../theme.git HEAD:refs/heads/main
            git init -q --bare --initial-branch=main origin.git
            git init -q work
            printf 'site\n' > work/index.md
            git -C work add -A
            commit -C work commit -q -m site
            commit -C work submodule add -q ../theme.git vendor/theme
            commit -C work submodule add -q ../extra.git vendor/extra
            commit -C work commit -q -m submodules
            git -C work push -q ../origin.git HEAD:refs/heads/main
            sed -e 's/protocol.file.allow=never/protocol.file.allow=always/' \
                -e 's/^export GIT_ALLOW_PROTOCOL=https$/export GIT_ALLOW_PROTOCOL=https:file/' \
                /tmp/entry.sh > /tmp/entry-local.sh
            sh /tmp/entry-local.sh file:///workspace/origin.git main /workspace/site . full </dev/null >&2
            echo "theme=$(cat /workspace/site/vendor/theme/README.md 2>/dev/null || true)"
            echo "nested=$(ls -A /workspace/site/vendor/theme/deep 2>/dev/null | wc -l)"
            echo "fetched=$(sed -n 's/.*"submodules_fetched": *\([0-9]*\).*/\1/p' /workspace/fetch-result.json)"
            echo "dotgit=$(find /workspace/site -name .git | wc -l)"
            SH;

        $process = new Process([
            'docker', 'run', '--rm',
            '--network', 'none',
            '--tmpfs', '/workspace:rw,uid=10001,gid=10001',
            '--tmpfs', '/run:rw,uid=10001,gid=10001',
            '--env', 'SETUP_B64',
            '--env', 'ENTRY_B64',
            '--env', 'DOCUP_SUBMODULES',
            '--env', 'DOCUP_SUBMODULES_EXCLUDE',
            '--entrypoint', 'sh',
            'docup/fetch:1',
            '-c', 'printf %s "$ENTRY_B64" | base64 -d > /tmp/entry.sh && printf %s "$SETUP_B64" | base64 -d > /tmp/setup.sh && sh /tmp/setup.sh',
        ], null, [
            'SETUP_B64' => base64_encode($script."\n"),
            'ENTRY_B64' => base64_encode((string) file_get_contents(base_path('deploy/fetch-entrypoint.sh'))),
            'DOCUP_SUBMODULES' => $include,
            'DOCUP_SUBMODULES_EXCLUDE' => $exclude,
        ]);
        $process->setTimeout(120);
        $process->run();

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());

        $values = [];

        foreach (explode("\n", trim($process->getOutput())) as $line) {
            [$key, $value] = array_pad(explode('=', $line, 2), 2, '');
            $values[$key] = $value;
        }

        return $values;
    }
}
