<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Builds;

use App\Builds\Runner\Docker;
use App\Source\GitSafety;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\RequiresBuildImages;
use Tests\TestCase;

/**
 * 🛑 The git the fetcher ships, configured as the fetcher configures it,
 * refuses every transport but HTTPS (§8.3.4, RM-265, RM-287).
 *
 * `GitSafetyTest` holds `deploy/fetch-entrypoint.sh`'s flags equal to
 * {@see GitSafety}, and the application refuses a hostile URL before any git
 * runs. Neither runs git. This does: the git inside `docup/fetch:1`, with
 * {@see GitSafety::configurationArguments()} and
 * {@see GitSafety::environment()}, at remotes that would run a command or
 * read the fetcher's own filesystem, in a container with no network.
 *
 * Every case has a control: the same git at the same remote without that
 * configuration. A local remote it then clones, and an `ext::` remote's
 * command leaves its mark, so the refusal is the configuration's and the
 * mark is a check that can fail. And the two transports the fetcher needs are
 * attempted under the same configuration, so one that refused everything
 * would fail here too.
 */
final class HostileRemoteTest extends TestCase
{
    use RequiresBuildImages;

    /**
     * A repository for the local remotes to name, then the remote under the
     * fetcher's configuration, then under none. Each outcome is one line.
     */
    private const string SCRIPT = <<<'SH'
        set -u
        mark=/tmp/docup-ext-ran
        git -c init.defaultBranch=main init -q /tmp/work \
            && git -C /tmp/work -c user.name=docup -c user.email=docup@example.invalid commit -q --allow-empty -m one \
            && git -c protocol.file.allow=always clone -q --bare /tmp/work /tmp/origin.git \
            || { echo "setup failed"; exit 3; }
        GUARDED clone -q "$1" /tmp/guarded > /tmp/guarded.out 2>&1
        echo "guarded-exit=$?"
        sed 's/^/guarded: /' /tmp/guarded.out
        if [ -e "$mark" ]; then echo "guarded-mark=present"; else echo "guarded-mark=absent"; fi
        rm -f "$mark"
        GIT_CONFIG_GLOBAL=/dev/null GIT_CONFIG_SYSTEM=/dev/null git -c protocol.allow=always clone -q "$1" /tmp/control > /tmp/control.out 2>&1
        echo "control-exit=$?"
        sed 's/^/control: /' /tmp/control.out
        if [ -e "$mark" ]; then echo "control-mark=present"; else echo "control-mark=absent"; fi
        SH;

    /**
     * Each remote, the transport git must name when it refuses it, and what
     * the same git does with it unconfigured.
     *
     * @return iterable<string, array{string, string, string}>
     */
    public static function remotes(): iterable
    {
        yield 'ext, which runs a command' => ['ext::sh -c touch% /tmp/docup-ext-ran', 'ext', 'runs'];
        yield 'file' => ['file:///tmp/origin.git', 'file', 'clones'];
        yield 'a bare path, which is file' => ['/tmp/origin.git', 'file', 'clones'];
        yield 'git' => ['git://127.0.0.1/origin.git', 'git', 'connects'];
        yield 'plain http' => ['http://127.0.0.1/origin.git', 'http', 'connects'];
        yield 'ssh' => ['ssh://git@127.0.0.1/origin.git', 'ssh', 'connects'];
    }

    #[DataProvider('remotes')]
    public function test_the_fetchers_git_refuses_a_hostile_remote(string $remote, string $transport, string $unconfigured): void
    {
        $output = $this->cloneInFetchImage($remote);

        // 🛑 Refused, by git, as the transport it is.
        $this->assertStringNotContainsString('guarded-exit=0', $output, "the fetcher's git accepted {$remote}");
        $this->assertStringContainsString("guarded: fatal: transport '{$transport}' not allowed", $output);
        $this->assertStringContainsString('guarded-mark=absent', $output, "{$remote} ran its command under the fetcher's configuration");

        if ($unconfigured === 'runs') {
            $this->assertStringContainsString('control-mark=present', $output, 'without the configuration the command did not run, so the absent mark proves nothing');
        } elseif ($unconfigured === 'clones') {
            $this->assertStringContainsString('control-exit=0', $output, 'without the configuration the local remote did not clone, so the refusal proves nothing');
        } else {
            $this->assertStringNotContainsString('control: fatal: transport', $output, 'without the configuration git still refused the transport');
        }
    }

    /** @return iterable<string, array{string}> */
    public static function allowed(): iterable
    {
        yield 'https' => ['https://127.0.0.1/origin.git'];
    }

    /**
     * The other half: the transport a build fetches over is attempted, not
     * refused by name. With no network the attempt fails, at the connection.
     */
    #[DataProvider('allowed')]
    public function test_the_fetchers_git_attempts_https(string $remote): void
    {
        $output = $this->cloneInFetchImage($remote);

        $this->assertStringNotContainsString('not allowed', $output, "the fetcher's git refused {$remote} by name");
        $this->assertMatchesRegularExpression('/^guarded: .*(Failed to connect|Connection refused)/m', $output, "the fetcher's git did not try to reach {$remote}");
    }

    /**
     * The script, run in the fetch image with no network.
     *
     * @return string the outcome lines, guarded and control
     */
    private function cloneInFetchImage(string $remote): string
    {
        $this->requireBuildImages(['docup/fetch:1']);

        [$status, $output] = (new Docker)->capture([
            'run', '--rm', '--network', 'none', '--entrypoint', 'sh',
            'docup/fetch:1', '-c', str_replace('GUARDED', self::guardedGit(), self::SCRIPT), 'hostile-remote', $remote,
        ]);

        $this->assertSame(0, $status, "the fetch image did not run the script:\n".$output);
        $this->assertStringNotContainsString('setup failed', $output);

        return $output;
    }

    /** `git`, with the fetcher's configuration and environment, as one shell word list. */
    private static function guardedGit(): string
    {
        $environment = [];

        foreach (GitSafety::environment() as $name => $value) {
            $environment[] = escapeshellarg($name.'='.$value);
        }

        return 'env '.implode(' ', $environment).' git '.implode(' ', array_map(escapeshellarg(...), GitSafety::configurationArguments()));
    }
}
