<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Builds;

use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use Tests\Support\AbuseCorpus;
use Tests\TestCase;

/**
 * 🛑 §8.5.9: the policy the egress proxy is rendered with.
 *
 * `deploy/proxy-entrypoint.sh` writes squid's whole configuration from the
 * allowlist file, so this runs the real script and reads what it wrote. squid
 * itself is replaced by a stub that exits: what matters here is the policy
 * squid would be handed. The sandbox suite proves what squid then refuses.
 *
 * The one thing the sandbox suite cannot prove is RM-96 (S2-06), the PTR
 * bypass. It needs an address whose reverse record names an allowlisted
 * host, and a build cannot choose that in CI. So the rule is pinned where it
 * is written.
 */
final class EgressProxyConfigTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir().'/docup-proxy-'.bin2hex(random_bytes(6));
        File::ensureDirectoryExists($this->dir.'/bin');
        file_put_contents($this->dir.'/bin/squid', "#!/bin/sh\nexit 0\n");
        chmod($this->dir.'/bin/squid', 0755);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);

        parent::tearDown();
    }

    /**
     * 🛑 RM-96 (S2-06, CWE-350). Without `-n`, squid matches an IP-literal
     * CONNECT by the address's PTR record, and an address's owner writes
     * that. Every dstdomain ACL the script writes carries `-n`.
     */
    public function test_the_allowlist_matches_names_without_a_reverse_lookup(): void
    {
        $this->assertSame('the allowlist matches the requested name only', AbuseCorpus::expect('sandbox-011'));

        $conf = $this->render("pypi.org\n# a comment\ngithub.com\n");

        $this->assertMatchesRegularExpression(
            '/^acl docup_allowed dstdomain -n pypi\.org github\.com$/m',
            $conf,
        );
        $this->assertSame(
            0,
            preg_match('/^acl\s+\S+\s+dstdomain\b(?!\s+-n\b)/m', $conf),
            'a dstdomain ACL without -n falls back to the PTR record for an IP literal',
        );
    }

    /**
     * An address on the list would match an IP-literal CONNECT, past the
     * name check `-n` keeps. The script refuses to start instead.
     */
    public function test_an_address_on_the_allowlist_refuses_to_start(): void
    {
        $process = $this->runEntrypoint("pypi.org\n203.0.113.7\n");

        $this->assertSame(1, $process->getExitCode());
        $this->assertStringContainsString(
            "line 2: '203.0.113.7' is an address; only hostnames are permitted",
            $process->getErrorOutput(),
        );
        $this->assertFileDoesNotExist($this->dir.'/squid.conf');
    }

    /** The existing refusals still hold: a wildcard and a non-hostname. */
    public function test_a_wildcard_or_a_non_hostname_refuses_to_start(): void
    {
        foreach (['.pythonhosted.org' => 'is a wildcard', '2001:db8::1' => 'is not a hostname'] as $entry => $reason) {
            $process = $this->runEntrypoint($entry."\n");

            $this->assertSame(1, $process->getExitCode(), $entry);
            $this->assertStringContainsString($reason, $process->getErrorOutput(), $entry);
        }
    }

    /**
     * Run the real entrypoint and return the configuration it rendered.
     */
    private function render(string $allowlist): string
    {
        $process = $this->runEntrypoint($allowlist);

        $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());

        return (string) file_get_contents($this->dir.'/squid.conf');
    }

    /**
     * The script renders into squid's tmpfs, which does not exist here. The
     * copy differs only in that path, and the assertion makes sure the
     * substitution happened, so a moved path fails here rather than writing
     * somewhere unexpected.
     */
    private function runEntrypoint(string $allowlist): Process
    {
        $source = (string) file_get_contents(base_path('deploy/proxy-entrypoint.sh'));
        $line = 'CONF=/var/run/squid/squid.conf';
        $this->assertSame(1, substr_count($source, $line), 'the rendered path moved; update this test');

        file_put_contents($this->dir.'/entrypoint.sh', str_replace($line, 'CONF='.$this->dir.'/squid.conf', $source));
        file_put_contents($this->dir.'/allowlist.conf', $allowlist);

        $process = new Process(['sh', $this->dir.'/entrypoint.sh'], null, [
            'DOCUP_EGRESS_ALLOWLIST' => $this->dir.'/allowlist.conf',
            'PATH' => $this->dir.'/bin:/usr/local/bin:/usr/bin:/bin',
        ]);
        $process->run();

        return $process;
    }
}
