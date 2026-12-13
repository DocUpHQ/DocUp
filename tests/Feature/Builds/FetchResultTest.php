<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Builds;

use Symfony\Component\Process\Process;
use Tests\Support\RequiresBuildImages;
use Tests\TestCase;

/**
 * 🛑 RM-97 (S2-07): the fetch result is valid JSON for every repository.
 *
 * `deploy/fetch-entrypoint.sh` writes `fetch-result.json` by hand, in a
 * heredoc, because the fetch image carries no JSON tool. Its file list was
 * escaped for one character, `"`, while git C-quotes every name that holds a
 * byte outside printable ASCII. One `docs/café.md` therefore made the file
 * invalid JSON. The runner reads an invalid result as no facts at all, so
 * §8.5.1's pin check and §8.4.1's configuration file both silently fell away.
 *
 * This runs the real entrypoint, in the real fetch image, on a repository
 * whose names are each a way the hand-built JSON could break. It uses the
 * `checkout` pass, which works on a clone already in place, so the test
 * needs no network and no git server.
 */
final class FetchResultTest extends TestCase
{
    use RequiresBuildImages;

    public function test_hostile_names_leave_the_result_valid_json(): void
    {
        $this->requireBuildImages(['docup/fetch:1']);

        $long = str_repeat('n', 200).'/'.str_repeat('m', 100).'.md';

        $result = $this->fetchResultFor([
            'mkdocs.yml',
            'docs/index.md',
            'x/y.md',
            'docs/café.md',
            'docs/a"b.md',
            'docs/back\\slash.md',
            "docs/tab\there.md",
            'docs/'.$long,
        ]);

        $this->assertSame(40, strlen((string) $result['commit_sha']), 'the pin check needs the commit');
        $this->assertIsArray($result['files'], json_encode($result, JSON_UNESCAPED_SLASHES) ?: '');

        // Plain names are listed, so preset detection still sees them.
        $this->assertContains('mkdocs.yml', $result['files']);
        $this->assertContains('docs/index.md', $result['files']);

        // A one-letter directory keeps its name. The prefix strip was a sed
        // pattern, and the root's "./" matched "x/".
        $this->assertContains('x/y.md', $result['files']);

        // Every name git would quote is left out rather than mis-escaped.
        foreach (['docs/café.md', 'docs/a"b.md', 'docs/back\\slash.md', "docs/tab\there.md"] as $quoted) {
            $this->assertNotContains($quoted, $result['files'], $quoted);
        }

        // As is a name too long for the runner's bound on the file.
        $this->assertNotContains('docs/'.$long, $result['files']);
        $this->assertCount(3, $result['files']);
    }

    /**
     * Commit the named files in a fresh repository inside the fetch image,
     * run the entrypoint's `checkout` pass over it, and decode the result.
     *
     * The source path is `.`, as the pipeline passes it for a component at
     * the repository root.
     *
     * Both scripts travel as base64 in the environment. That keeps every
     * hostile name out of a shell command line, and it needs no mount, so the
     * test works from the runner container, whose paths are not the
     * daemon's.
     *
     * @param  list<string>  $names
     * @return array<string, mixed>
     */
    private function fetchResultFor(array $names): array
    {
        $setup = "set -eu\ncd /workspace\ngit init -q source\ncd source\n";

        foreach ($names as $name) {
            $setup .= 'mkdir -p "$(dirname -- '.escapeshellarg($name).')"'."\n";
            $setup .= 'printf x > '.escapeshellarg($name)."\n";
        }

        $setup .= "git add -A\n"
            ."git -c user.email=fixture@docup.invalid -c user.name=fixture commit -q -m fixture\n"
            .'sh /tmp/entry.sh https://docup.invalid/fixture.git main /workspace/source . checkout </dev/null >&2'."\n"
            ."cat /workspace/fetch-result.json\n";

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
            'SETUP_B64' => base64_encode($setup),
            'ENTRY_B64' => base64_encode((string) file_get_contents(base_path('deploy/fetch-entrypoint.sh'))),
        ]);
        $process->setTimeout(120);
        $process->run();

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());

        try {
            /** @var array<string, mixed> $decoded */
            $decoded = json_decode($process->getOutput(), true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException $invalid) {
            $this->fail('fetch-result.json is not valid JSON ('.$invalid->getMessage()."):\n".$process->getOutput());
        }

        return $decoded;
    }
}
