<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Source;

use App\Source\GitSafety;
use App\Source\SourceRefused;
use App\Source\SourceRejection;
use Tests\TestCase;

/**
 * §8.3.4's git configuration and §8.3.5's submodule rule.
 *
 * 🛑 **These are assertions about configuration**, and §18.18's lesson says
 * that is weak evidence on its own. The application refuses hostile URLs
 * before any git runs (`ExitCriteriaRefusalsTest`), and the fetcher's copy of
 * these flags is held to this set by
 * {@see self::test_the_fetcher_enforces_the_same_configuration()}. Neither
 * drives git: `HostileRemoteTest` does, running the git in the fetch image
 * with this configuration at `ext::`, `file://` and the other transports it
 * refuses (RM-265).
 *
 * What these tests *do* buy is a committed expectation: a change that drops
 * `protocol.allow=never` to make something work fails here rather than
 * passing quietly.
 */
final class GitSafetyTest extends TestCase
{
    /** 🛑 Deny everything, then name the one DocUp reads over (§8.3.1, §8.3.4). */
    public function test_it_denies_every_protocol_and_permits_only_https(): void
    {
        $config = GitSafety::configuration();

        $this->assertSame('never', $config['protocol.allow'], 'the default must be deny, not a deny list');
        $this->assertSame('always', $config['protocol.https.allow']);
        $this->assertSame('never', $config['protocol.ssh.allow']);
        $this->assertSame(['protocol.https.allow'], array_keys($config, 'always', true), 'a second protocol is permitted');

        // Named explicitly even though `never` already covers them, so a
        // later edit to the default cannot make RCE and local file
        // disclosure reachable as a side effect.
        $this->assertSame('never', $config['protocol.ext.allow']);
        $this->assertSame('never', $config['protocol.file.allow']);
        $this->assertSame('never', $config['protocol.git.allow']);
        $this->assertSame('never', $config['protocol.http.allow']);
    }

    /** 🛑 And the image that clones has no SSH client to be talked into using (§8.3.1, RM-287). */
    public function test_the_fetch_image_installs_no_ssh_client(): void
    {
        $dockerfile = (string) file_get_contents(base_path('deploy/Dockerfile.fetch'));

        $this->assertMatchesRegularExpression('/^ && apk add --no-cache git ca-certificates \\\\$/m', $dockerfile);
        $this->assertDoesNotMatchRegularExpression('/openssh|dropbear/i', $dockerfile);
    }

    /** §8.3.4: "MUST disable redirects". */
    public function test_it_disables_git_redirect_following(): void
    {
        $this->assertSame('false', GitSafety::configuration()['http.followRedirects']);
    }

    /** §8.3.5: never recursive, at any layer. */
    public function test_it_disables_submodule_recursion_in_configuration(): void
    {
        $config = GitSafety::configuration();

        $this->assertSame('false', $config['submodule.recurse']);
        $this->assertSame('false', $config['fetch.recurseSubmodules']);
    }

    /**
     * 🛑 The environment is where `insteadOf` would otherwise undo every
     * check above.
     *
     * A `url.<base>.insteadOf` rule in a system or user config rewrites the
     * remote **after** validation: the policy approves `https://github.com/x`
     * and git contacts something else. Pointing both config files at nothing
     * is the only way to be sure the validated URL is the used URL.
     */
    public function test_it_removes_every_inherited_git_configuration(): void
    {
        $environment = GitSafety::environment();

        $this->assertSame('/dev/null', $environment['GIT_CONFIG_GLOBAL']);
        $this->assertSame('/dev/null', $environment['GIT_CONFIG_SYSTEM']);
        $this->assertSame('https', $environment['GIT_ALLOW_PROTOCOL']);

        // What makes git apply its stricter policy to a URL it should not
        // trust — which is every URL DocUp hands it.
        $this->assertSame('0', $environment['GIT_PROTOCOL_FROM_USER']);

        // Nothing may block on a prompt.
        $this->assertSame('0', $environment['GIT_TERMINAL_PROMPT']);
        $this->assertSame('', $environment['GIT_ASKPASS']);

        // §8.5.7: credentials arrive through a file descriptor and nothing
        // else, so an inherited helper chain is cleared rather than extended.
        $this->assertSame('', GitSafety::configuration()['credential.helper']);
    }

    /** Every setting reaches argv, in `-c key=value` pairs. */
    public function test_the_configuration_reaches_argv(): void
    {
        $arguments = GitSafety::configurationArguments();
        $config = GitSafety::configuration();

        $this->assertCount(count($config) * 2, $arguments);

        foreach ($config as $key => $value) {
            $position = array_search($key.'='.$value, $arguments, true);

            $this->assertIsInt($position, $key.' is not passed to git');
            $this->assertSame('-c', $arguments[$position - 1]);
        }
    }

    /**
     * 🛑 git_url-017: submodules are opt-in and never recursive.
     *
     * The recursion request is **refused loudly** rather than silently
     * downgraded. Quietly doing the safe thing would leave the caller
     * believing recursion happened, and a caller who believes that will
     * eventually depend on it.
     */
    public function test_submodules_are_opt_in_and_recursion_is_refused(): void
    {
        $this->assertSame([], GitSafety::submoduleArguments(enabled: false));

        $arguments = GitSafety::submoduleArguments(enabled: true);

        $this->assertSame(['submodule', 'update', '--init', '--depth', '1'], $arguments);
        $this->assertNotContains('--recursive', $arguments);

        try {
            GitSafety::submoduleArguments(enabled: true, recursive: true);
            $this->fail('recursion was accepted');
        } catch (SourceRefused $refused) {
            $this->assertSame(SourceRejection::SubmoduleRecursionForbidden, $refused->rejection);
        }

        // Refused even when submodules are off, so the answer does not depend
        // on which flag the caller got wrong.
        $this->expectException(SourceRefused::class);
        GitSafety::submoduleArguments(enabled: false, recursive: true);
    }

    /** The §8.3.5 CVEs are reached through symlinks and malformed objects. */
    public function test_it_closes_the_submodule_cve_primitives(): void
    {
        $config = GitSafety::configuration();

        $this->assertSame('false', $config['core.symlinks'], 'CVE-2023-22490 needs a symlinked work-tree path');
        $this->assertSame('true', $config['transfer.fsckObjects']);
        $this->assertSame('true', $config['fetch.fsckObjects']);
        $this->assertSame('/dev/null', $config['core.hooksPath']);
    }

    /**
     * 🛑 The fetcher enforces exactly the policy this class describes.
     *
     * `deploy/fetch-entrypoint.sh` once claimed that the two were asserted
     * equal by a test that did not exist, and the claim sat in a comment
     * until this test was written (RM-264).
     *
     * The divergence it guards against is not cosmetic. The application
     * validates a clone URL against one policy and the fetcher clones under
     * another; a flag present in one and absent from the other means the
     * check that passed was not the check that ran. `http.followRedirects`
     * is the sharpest example — without it in the fetcher, a URL approved by
     * `GitUrlPolicy` can 302 to one that would not have been.
     *
     * `credential.helper` is the one exemption, and it is a real difference
     * rather than a drift: §8.5.7 makes the fetcher set it to a helper
     * reading a file descriptor when a credential arrived, and to the empty
     * string when none did. This class declares the empty default; the
     * fetcher implements both branches, and both are checked below.
     */
    public function test_the_fetcher_enforces_the_same_configuration(): void
    {
        $script = (string) file_get_contents(base_path('deploy/fetch-entrypoint.sh'));

        foreach (GitSafety::configuration() as $key => $value) {
            if ($key === 'credential.helper') {
                continue;
            }

            $this->assertStringContainsString(
                '-c '.$key.'='.$value,
                $script,
                "deploy/fetch-entrypoint.sh does not set {$key}={$value}; §8.3.4's policy "
                    .'must be the one the fetcher actually runs under',
            );
        }

        // §8.5.7's two branches, both present. 🛑 The helper is scoped to the
        // repository's own host (RM-583), so a submodule elsewhere is not handed the credential.
        $this->assertStringContainsString('-c credential.helper= -c "credential.${CRED_ORIGIN}.helper=!cat $CRED_FILE"', $script);
        $this->assertStringNotContainsString('-c "credential.helper=!cat', $script, '🛑 a credential helper for every host');
        $this->assertStringContainsString('-c credential.helper=', $script);

        // And the environment half, which §8.3.4 cares about just as much:
        // a `url.<base>.insteadOf` rule in a system or user config rewrites
        // the remote AFTER it has been validated.
        foreach (GitSafety::environment() as $name => $value) {
            /*
             * The whole line, so an empty value is empty: `export
             * GIT_ASKPASS=` was a prefix of any askpass program at all
             * (RM-762, B65-6).
             */
            $this->assertMatchesRegularExpression(
                '/^\s*export '.preg_quote($name, '/').'='.preg_quote($value, '/').'\s*$/m',
                $script,
                'deploy/fetch-entrypoint.sh does not export exactly '.$name.'='.$value,
            );
        }
    }
}
