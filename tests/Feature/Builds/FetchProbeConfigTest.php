<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Builds;

use Symfony\Component\Process\Process;
use Tests\Support\RequiresBuildImages;
use Tests\TestCase;

/**
 * 🛑 RM-721 (§8.4.11): the probe finds and reads the configuration of a
 * blobless clone, whose file contents are not fetched yet.
 *
 * The probe asked whether a candidate existed by reading its contents, which
 * a blobless clone fetches on demand, and fetched them without the login: a
 * private repository's configuration read as "none", and its `sparse` key
 * was silently ignored. Existence now comes from the tree; the contents are
 * read with the login. The login half needs a server that asks for one,
 * which this test does not stand up; the tree half is measured here.
 */
final class FetchProbeConfigTest extends TestCase
{
    use RequiresBuildImages;

    public function test_a_blobless_probe_finds_and_reads_the_configuration(): void
    {
        $this->requireBuildImages(['docup/fetch:1']);

        $script = <<<'SH'
            set -eu
            cd /workspace
            export HOME=/workspace GIT_CONFIG_NOSYSTEM=1
            git config --global user.email t@example.test
            git config --global user.name t
            git config --global uploadpack.allowFilter true
            git init -q --bare --initial-branch=main origin.git
            git -C origin.git config uploadpack.allowFilter true
            git init -q work
            printf 'version: 2\nsparse:\n  - docs\n' > work/.docup.yaml
            git -C work add -A
            git -C work commit -q -m config
            git -C work push -q ../origin.git HEAD:refs/heads/main
            sed -e 's/protocol.file.allow=never/protocol.file.allow=always/' \
                -e 's/^export GIT_ALLOW_PROTOCOL=https$/export GIT_ALLOW_PROTOCOL=https:file/' \
                /tmp/entry.sh > /tmp/entry-local.sh
            sh /tmp/entry-local.sh file:///workspace/origin.git main /workspace/site . probe </dev/null >&2
            echo "file=$(sed -n 's/.*"config_file": *"\([^"]*\)".*/\1/p' /workspace/fetch-result.json)"
            echo "b64=$(sed -n 's/.*"config_b64": *"\([^"]*\)".*/\1/p' /workspace/fetch-result.json)"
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
            'SETUP_B64' => base64_encode($script."\n"),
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

        $this->assertSame('.docup.yaml', $values['file'] ?? null, '🛑 the probe did not find the configuration');
        $this->assertStringContainsString('sparse', (string) base64_decode($values['b64'] ?? '', true));
    }
}
