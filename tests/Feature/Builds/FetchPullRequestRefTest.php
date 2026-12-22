<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Builds;

use Symfony\Component\Process\Process;
use Tests\Support\RequiresBuildImages;
use Tests\TestCase;

/**
 * 🛑 RM-409: the fetcher fetches a full ref, such as a pull request's
 * `refs/pull/7/head`.
 *
 * A pull request from a fork has its branch in the fork, so the repository
 * DocUp clones holds its head commit only under the provider's pull request
 * ref, and `git clone --branch` takes a branch or tag name and nothing else.
 *
 * This runs the real entrypoint in the real fetch image, against a local
 * repository whose only copy of the head commit is under `refs/pull/7/head`.
 * The one change to the script is that the local `file` transport is
 * allowed, so that the test needs no network and no git server; every other
 * safety flag is as shipped, and `GitSafetyTest` holds those.
 */
final class FetchPullRequestRefTest extends TestCase
{
    use RequiresBuildImages;

    public function test_a_pull_request_ref_is_fetched_in_each_pass(): void
    {
        $this->requireBuildImages(['docup/fetch:1']);

        $out = $this->fetchInImage(<<<'SH'
            sh /tmp/entry-local.sh file:///workspace/origin.git refs/pull/7/head /workspace/probe . probe </dev/null >&2
            echo "probe-sha=$(sed -n 's/.*"commit_sha": *"\([0-9a-f]*\)".*/\1/p' /workspace/fetch-result.json)"
            echo "probe-config=$(sed -n 's/.*"config_file": *"\([^"]*\)".*/\1/p' /workspace/fetch-result.json)"
            echo "probe-tree=$(ls -A /workspace/probe | grep -v '^\.git$' | wc -l)"
            sh /tmp/entry-local.sh file:///workspace/origin.git refs/pull/7/head /workspace/probe . checkout </dev/null >&2
            echo "checkout=$(cat /workspace/probe/docs/fork.md)"
            rm -rf /workspace/fetch-result.json
            sh /tmp/entry-local.sh file:///workspace/origin.git refs/pull/7/head /workspace/full . full </dev/null >&2
            echo "full=$(cat /workspace/full/docs/fork.md)"
            echo "full-sha=$(sed -n 's/.*"commit_sha": *"\([0-9a-f]*\)".*/\1/p' /workspace/fetch-result.json)"
            echo "filter=$(sed -n 's/.*"partial_clone_filter": *"\([^"]*\)".*/\1/p' /workspace/fetch-result.json)"
            echo "head=$(cat /workspace/head)"
            SH);

        $head = $out['head'];
        $this->assertMatchesRegularExpression('/^[0-9a-f]{40}$/', $head);
        $this->assertSame($head, $out['probe-sha'], 'the probe pins the pull request\'s head commit');
        $this->assertSame('.docup.yaml', $out['probe-config'], 'and reads its configuration from the object store');
        $this->assertSame('0', $out['probe-tree'], 'with no working tree');
        $this->assertSame('from the fork', $out['checkout']);
        $this->assertSame('from the fork', $out['full']);
        $this->assertSame($head, $out['full-sha']);
        $this->assertSame('blob:none', $out['filter'], 'still a partial clone (ADR 0010)');
    }

    public function test_a_malformed_ref_is_refused_before_it_reaches_a_refspec(): void
    {
        $this->requireBuildImages(['docup/fetch:1']);

        $out = $this->fetchInImage(<<<'SH'
            if sh /tmp/entry-local.sh file:///workspace/origin.git 'refs/pull/7/../head' /workspace/bad . full </dev/null 2>/workspace/err; then
                echo "exit=0"
            else
                echo "exit=$?"
            fi
            echo "said=$(tail -1 /workspace/err)"
            SH);

        $this->assertSame('2', $out['exit']);
        $this->assertSame("docup-fetch: 'refs/pull/7/../head' is not a ref", $out['said']);
    }

    public function test_a_branch_is_still_cloned_by_name(): void
    {
        $this->requireBuildImages(['docup/fetch:1']);

        $out = $this->fetchInImage(<<<'SH'
            sh /tmp/entry-local.sh file:///workspace/origin.git main /workspace/plain . full </dev/null >&2
            echo "plain=$(cat /workspace/plain/index.md)"
            SH);

        $this->assertSame('base', $out['plain']);
    }

    /**
     * A base repository with `main` and, only under `refs/pull/7/head`, the
     * fork's commit; then `$steps`, whose `key=value` lines are returned.
     *
     * @return array<string, string>
     */
    private function fetchInImage(string $steps): array
    {
        $setup = <<<'SH'
            set -eu
            cd /workspace
            git init -q --bare origin.git
            git -C origin.git config uploadpack.allowFilter true
            git init -q work
            cd work
            printf 'base\n' > index.md
            git add -A
            git -c user.email=f@docup.invalid -c user.name=f commit -q -m base
            git push -q ../origin.git HEAD:refs/heads/main
            mkdir -p docs
            printf 'site_name: fork\n' > .docup.yaml
            printf 'from the fork\n' > docs/fork.md
            git add -A
            git -c user.email=f@docup.invalid -c user.name=f commit -q -m fork
            git rev-parse HEAD > /workspace/head
            git push -q ../origin.git HEAD:refs/pull/7/head
            cd /workspace
            sed -e 's/protocol.file.allow=never/protocol.file.allow=always/' \
                -e 's/^export GIT_ALLOW_PROTOCOL=https$/export GIT_ALLOW_PROTOCOL=https:file/' \
                /tmp/entry.sh > /tmp/entry-local.sh
            grep -q 'protocol.file.allow=always' /tmp/entry-local.sh
            grep -q '^export GIT_ALLOW_PROTOCOL=https:file$' /tmp/entry-local.sh

            SH;

        $process = new Process([
            'docker', 'run', '--rm',
            '--network', 'none',
            '--tmpfs', '/workspace:rw,uid=10001,gid=10001',
            '--tmpfs', '/run:rw,uid=10001,gid=10001',
            '--env', 'SETUP_B64',
            '--env', 'ENTRY_B64',
            '--entrypoint', 'sh',
            'docup/fetch:1',
            '-c', 'printf %s "$ENTRY_B64" | base64 -d > /tmp/entry.sh && printf %s "$SETUP_B64" | base64 -d > /tmp/setup.sh && sh /tmp/setup.sh',
        ], null, [
            'SETUP_B64' => base64_encode($setup.$steps."\n"),
            'ENTRY_B64' => base64_encode((string) file_get_contents(base_path('deploy/fetch-entrypoint.sh'))),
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
