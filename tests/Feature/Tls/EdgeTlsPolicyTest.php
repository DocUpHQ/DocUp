<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Tls;

use PHPUnit\Framework\TestCase;

/**
 * 🛑 The shipped edge lowers nothing (§9.3, ASVS 5.0.0 V12.1.1 and V12.1.2).
 *
 * The floor itself is Caddy's: TLS 1.2 minimum, TLS 1.3 preferred, and only
 * forward-secret cipher suites, with the strongest offered first. DocUp does
 * not restate any of that in its configuration, and **that is the posture
 * being asserted here** — a `protocols` line or a `ciphers` line in the
 * Caddyfile is a hand-maintained copy of somebody else's security research
 * that goes stale silently, and the only thing it can realistically do over
 * time is lower the floor.
 *
 * So this file is a negative test, by design. It cannot prove a handshake
 * refuses TLS 1.0 — nothing static can — and it does not pretend to: the
 * `tls:` CI job probes a **running** edge with `openssl s_client` for that.
 * What it proves is the thing a static test is actually good for: that no
 * commit has quietly introduced a directive which would take the floor below
 * what the probe tested.
 */
final class EdgeTlsPolicyTest extends TestCase
{
    /**
     * Every file that can configure the edge's TLS.
     *
     * `deploy/Caddyfile` is the one that terminates TLS on the default
     * profile — FrankenPHP serves 443 directly (compose.yaml publishes it) —
     * and nginx is included because `deploy/nginx.conf` listens on 80 behind
     * the proxy today, and a future commit adding a listener there would need
     * to pass this test too.
     *
     * @var list<string>
     */
    private const array EDGE_CONFIGS = [
        'deploy/Caddyfile',
        'deploy/nginx.conf',
    ];

    /**
     * 🛑 No `protocols` directive, so Caddy's own floor stands.
     *
     * If a future commit genuinely needs one — a compliance regime that
     * demands TLS 1.3 only, say — this test is where that decision gets
     * recorded: raising the floor is permitted and lowering it is not, and
     * the assertion below says which is which rather than banning the
     * directive outright.
     */
    public function test_the_shipped_edge_does_not_lower_the_tls_floor(): void
    {
        foreach (self::EDGE_CONFIGS as $relative) {
            $lines = $this->directiveLines($relative, 'protocols');

            foreach ($lines as $line) {
                /*
                 * `protocols tls1.3` and `protocols tls1.2 tls1.3` both raise
                 * or hold the floor. Anything naming tls1.0 or tls1.1 lowers
                 * it, and so does ssl3.
                 */
                $this->assertDoesNotMatchRegularExpression(
                    '/\b(ssl3|tls1\.0|tls1\.1)\b/i',
                    $line,
                    $relative.' lowers the TLS floor: '.trim($line),
                );
            }
        }

        // The posture as it stands, stated so a change to it is visible here.
        $this->assertSame(
            [],
            $this->directiveLines('deploy/Caddyfile', 'protocols'),
            'the Caddyfile now pins protocols; that is allowed, but say why in a comment '
            .'and check the `tls:` job still probes the floor you pinned',
        );
    }

    /**
     * No cipher list, so the forward-secret defaults stand.
     *
     * 🛑 An enumerated list is the directive most likely to rot: a suite that
     * is prudent at 1.0 is a finding at 2.0, and the list is read by
     * nobody between those two dates.
     */
    public function test_the_shipped_edge_configures_no_cipher_list(): void
    {
        foreach (self::EDGE_CONFIGS as $relative) {
            $this->assertSame(
                [],
                $this->directiveLines($relative, 'ciphers'),
                $relative.' enumerates cipher suites; Caddy\'s defaults are forward-secret only '
                .'and are maintained upstream',
            );
            $this->assertSame(
                [],
                $this->directiveLines($relative, 'ssl_ciphers'),
                $relative.' enumerates cipher suites',
            );
        }
    }

    /**
     * A deprecated protocol is absent from every edge configuration, in any
     * form — not only as a value of `protocols`.
     *
     * This catches the shapes the test above would miss: nginx's
     * `ssl_protocols TLSv1`, a `curve` list that excludes every modern curve,
     * and a commented-out line somebody is one keystroke from restoring.
     */
    public function test_no_edge_configuration_enables_a_deprecated_protocol(): void
    {
        foreach (self::EDGE_CONFIGS as $relative) {
            $contents = $this->contents($relative);

            foreach (['SSLv2', 'SSLv3', 'TLSv1 ', 'TLSv1;', 'TLSv1.1', 'tls1.0', 'tls1.1'] as $needle) {
                $this->assertStringNotContainsString(
                    $needle,
                    $contents,
                    $relative.' mentions '.trim($needle).'; a deprecated protocol must not appear in an '
                    .'edge configuration at all, because the next reader cannot tell a disabled one '
                    .'from an enabled one',
                );
            }
        }
    }

    /**
     * 🛑 HTTP is not an alternative route to the same bytes (§8.10.18).
     *
     * This requirement was once specified and not built: §8.10.18 names "the
     * HTTPS redirect" as one of the three things the ACME challenge must be
     * matched before, and there was no HTTPS redirect for it to be matched
     * before. An installation on a real domain served documentation on
     * plaintext HTTP with no upgrade.
     *
     * The three exempt paths are asserted individually, because each one is a
     * different way the redirect could have broken the installation and the
     * reason differs in each case — a challenge reaches a name with no
     * certificate, a health check that followed the redirect would report a
     * live installation as down, and 🛑 the edge's own loopback calls would
     * deadlock: a certificate lookup cannot depend on completing the handshake
     * it is being asked about.
     */
    public function test_the_plaintext_listener_redirects_to_https(): void
    {
        $caddyfile = $this->contents('deploy/Caddyfile');

        $this->assertMatchesRegularExpression(
            '/redir\s+@insecure\s+https:\/\/\{host\}\{uri\}\s+308/',
            $caddyfile,
            'port 80 no longer redirects to HTTPS; §8.10.18 presupposes that it does',
        );

        $insecure = $this->matcherBody($caddyfile, '@insecure');

        foreach (['/.well-known/acme-challenge/*', '/_/edge/*', '/_/health'] as $exempt) {
            $this->assertStringContainsString(
                $exempt,
                $insecure,
                $exempt.' is no longer exempt from the HTTPS redirect',
            );
        }

        /*
         * 🛑 RFC 6761 reserves `.localhost`, so it can never be a public name:
         * the exemption cannot be abused to disable the redirect on a real
         * installation, and it is what keeps the development compose file, the
         * e2e suites and the containment self-test working unchanged.
         */
        $this->assertStringContainsString(
            'not host localhost 127.0.0.1',
            $insecure,
            'the redirect no longer exempts the loopback addresses by name',
        );
    }

    /**
     * 🛑 The `.localhost` exemption is a SUFFIX test at ANY label depth, and
     * this test exists because the wildcard form passed its own assertions
     * while being wrong.
     *
     * Caddy's `host *.localhost` matches exactly one label. That covers
     * `docup.localhost` and misses `edgepub-a36fb917.docup-docs.localhost`,
     * which is the shape the handoff tests and the preview hosts generate - so
     * the first version of this redirect 308'd the CI edge-driver job's publish
     * and the first version of this test did not notice, because it asserted
     * the text of the matcher rather than what the matcher covers.
     *
     * Asserting the host-matcher form is therefore not enough. What has to be
     * true is that a name of any depth under `.localhost` is exempt, and the
     * only configuration form that makes that true is a suffix test.
     */
    public function test_the_localhost_exemption_holds_at_any_label_depth(): void
    {
        $insecure = $this->matcherBody($this->contents('deploy/Caddyfile'), '@insecure');

        $this->assertStringContainsString(
            '.endsWith(".localhost")',
            $insecure,
            'the .localhost exemption is no longer a suffix test, so a multi-label '
            .'development host such as edgepub-x.docup-docs.localhost is redirected to '
            .'HTTPS and every handoff test that publishes through the real edge fails',
        );

        // A wildcard host matcher for `.localhost` is the specific regression.
        $this->assertDoesNotMatchRegularExpression(
            '/not host[^
]*\*\.localhost/',
            $insecure,
            'the redirect is back to a one-label wildcard for .localhost',
        );
    }

    /**
     * RM-311: plaintext carrying `X-Forwarded-Proto` goes to the application,
     * which redirects it unless a trusted proxy sent it
     * (`ForwardedPlaintextTest`). Without this line a TLS terminator in front
     * loops forever; with it and without the application's half, a header
     * would turn the redirect off. The two tests together hold both.
     */
    public function test_forwarded_plaintext_is_left_to_the_application(): void
    {
        $insecure = $this->matcherBody($this->contents('deploy/Caddyfile'), '@insecure');

        $this->assertMatchesRegularExpression(
            '/^\s*not header X-Forwarded-Proto \*\s*$/m',
            $insecure,
            'the edge redirects a terminator\'s plaintext again, so a tunnel or load balancer in front loops',
        );
    }

    /**
     * 🛑 There is no flag that turns the redirect off.
     *
     * The condition is the request host, which needs no configuration and so
     * cannot default to the wrong value. A `{$DOCUP_...}` substitution
     * appearing in this block would mean somebody had reintroduced exactly
     * that: a switch whose safe setting depends on an operator reading the
     * documentation.
     */
    public function test_the_redirect_is_not_configurable(): void
    {
        $insecure = $this->matcherBody($this->contents('deploy/Caddyfile'), '@insecure');

        $this->assertStringNotContainsString('{$', $insecure);
        $this->assertStringNotContainsString('{env.', $insecure);
    }

    /**
     * The body of a named matcher block, `{` and `}` excluded.
     *
     * Read rather than asserted against whole-file contents so that a second
     * `not host` line elsewhere in the file cannot satisfy these tests.
     */
    private function matcherBody(string $caddyfile, string $name): string
    {
        $matched = preg_match(
            '/'.preg_quote($name, '/').'\s*\{(.*?)
	\}/s',
            $caddyfile,
            $m,
        );

        $this->assertSame(1, $matched, $name.' is no longer a named matcher block in the Caddyfile');

        return $m[1];
    }

    /**
     * Lines on which a directive appears, comments excluded.
     *
     * 🛑 Comments are stripped before matching because this project's
     * configuration files are heavily commented by policy — the §8.10 blocks
     * discuss `protocols` and `ciphers` as prose, and a test that matched
     * those would fail on documentation.
     *
     * @return list<string>
     */
    private function directiveLines(string $relative, string $directive): array
    {
        $found = [];

        foreach (explode("\n", $this->contents($relative)) as $line) {
            $code = trim($line);

            if ($code === '' || str_starts_with($code, '#')) {
                continue;
            }

            if (preg_match('/^'.preg_quote($directive, '/').'\b/', $code) === 1) {
                $found[] = $line;
            }
        }

        return $found;
    }

    /**
     * 🛑 Resolved from `__DIR__`, not `base_path()`: this class extends
     * PHPUnit's TestCase and the application is not booted, so the container
     * has no base path to give.
     */
    private function contents(string $relative): string
    {
        $path = __DIR__.'/../../../'.$relative;

        $this->assertFileExists($path, $relative.' has moved; this test is now asserting nothing');

        return (string) file_get_contents($path);
    }

    /**
     * 🛑 RM-727 (§8.10.18): the nginx edge redirects plaintext on a real
     * hostname, as the Caddyfile does, with the same exemptions. Only the
     * Caddyfile had the redirect, so nginx served real hostnames in the clear.
     */
    public function test_the_nginx_edge_redirects_plaintext_with_the_caddyfiles_exemptions(): void
    {
        $config = (string) file_get_contents(base_path('deploy/nginx.conf'));

        $this->assertMatchesRegularExpression('/if \(\$docup_redirect_https\) \{\s*return 308 https:\/\/\$host\$request_uri;/', $config);
        $this->assertMatchesRegularExpression('/map "\$docup_forwarded\$docup_local_host\$docup_exempt_path" \$docup_redirect_https \{\s*default 0;\s*"000"\s+1;/', $config);

        foreach (['~\\.localhost$', 'localhost', '127.0.0.1', '"[::1]"', '~^/\\.well-known/acme-challenge/', '~^/_/edge/', '/_/health'] as $exempt) {
            $this->assertStringContainsString($exempt, $config, 'nginx lacks the Caddyfile\'s exemption '.$exempt);
        }
    }
}
