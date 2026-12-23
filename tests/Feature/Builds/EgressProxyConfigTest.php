<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Builds;

use App\Egress\IpAddressClassifier;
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

    /**
     * RM-287: a git server that answers HTTPS on another port. 🛑 The port is
     * opened for that host alone, after the private addresses are refused and
     * before every other port is.
     */
    public function test_a_port_is_opened_for_the_host_it_was_listed_with(): void
    {
        $conf = $this->render("pypi.org\ngit.example.org:8443\ngithub.com:443\ncode-1.example.org:3000\n");

        $this->assertMatchesRegularExpression('/^acl docup_allowed dstdomain -n pypi\.org github\.com$/m', $conf);

        $rules = <<<'CONF'
            acl docup_host_git_example_org_8443 dstdomain -n git.example.org
            acl docup_port_git_example_org_8443 port 8443
            http_access allow CONNECT docup_host_git_example_org_8443 docup_port_git_example_org_8443
            acl docup_host_code_1_example_org_3000 dstdomain -n code-1.example.org
            acl docup_port_code_1_example_org_3000 port 3000
            http_access allow CONNECT docup_host_code_1_example_org_3000 docup_port_code_1_example_org_3000
            CONF;
        $this->assertStringContainsString($rules, $conf);

        /*
         * Present first, then in order: strpos() gives false for a missing
         * line, and false < int is true, so the order checks alone passed
         * with the deny rule deleted (RM-762, B54-3).
         */
        $this->assertMatchesRegularExpression('/^acl docup_forbidden_dst dst /m', $conf, 'the private destinations are not declared');
        $this->assertMatchesRegularExpression('/^http_access deny docup_forbidden_dst$/m', $conf, 'a private address is not refused');
        $this->assertMatchesRegularExpression('/^http_access deny CONNECT !TLS_port$/m', $conf, 'other ports are not refused');

        $this->assertLessThan(strpos($conf, $rules), strpos($conf, 'http_access deny docup_forbidden_dst'), 'a private address is refused first');
        $this->assertLessThan(strpos($conf, 'http_access deny CONNECT !TLS_port'), strpos($conf, $rules), 'and every other port is refused after');
    }

    /**
     * 🛑 A name on no line is refused first, by name, before the address
     * rule that makes squid resolve it: otherwise a build's query for
     * <secret>.attacker.example reaches the attacker's name server
     * (RM-779, B14-17).
     */
    public function test_an_unlisted_name_is_refused_before_anything_resolves_it(): void
    {
        $conf = $this->render("pypi.org\ngit.example.org:8443\n");

        $this->assertMatchesRegularExpression('/^acl docup_listed dstdomain -n pypi\.org git\.example\.org$/m', $conf);
        $this->assertMatchesRegularExpression('/^http_access deny !docup_listed$/m', $conf);
        $this->assertLessThan(strpos($conf, 'http_access deny docup_forbidden_dst'), strpos($conf, 'http_access deny !docup_listed'));
        $this->assertSame(0, preg_match('/^http_access.*$/m', substr($conf, 0, (int) strpos($conf, 'http_access deny !docup_listed'))), 'no rule comes before it');
        $this->assertStringNotContainsString('dns_v4_first', $conf, 'Squid 5 removed it');
    }

    /**
     * 🛑 The proxy refuses every address the application refuses: each of
     * IpAddressClassifier's prefixes is inside one the configuration denies
     * (RM-779, B44-9).
     */
    public function test_the_proxy_refuses_every_address_the_application_refuses(): void
    {
        $conf = $this->render("pypi.org\n");
        preg_match_all('/^acl docup_forbidden_dst dst (\S+)$/m', $conf, $denied);

        /** @var list<array{0: string, 1: mixed, 2: string}> $prefixes */
        $prefixes = (new \ReflectionClassConstant(IpAddressClassifier::class, 'PREFIXES'))->getValue();
        $this->assertNotSame([], $prefixes);

        foreach ($prefixes as [$cidr]) {
            $covered = array_filter($denied[1], static fn (string $deny): bool => self::within($cidr, $deny));
            $this->assertNotSame([], $covered, "{$cidr} is refused by the application and not by the build proxy");
        }
    }

    /** Whether one prefix lies inside another of the same family. */
    private static function within(string $inner, string $outer): bool
    {
        [$innerNet, $innerBits] = explode('/', $inner);
        [$outerNet, $outerBits] = explode('/', $outer);
        $a = (string) inet_pton($innerNet);
        $b = (string) inet_pton($outerNet);

        if (strlen($a) !== strlen($b) || (int) $innerBits < (int) $outerBits) {
            return false;
        }

        $bits = (int) $outerBits;
        $whole = intdiv($bits, 8);

        if (substr($a, 0, $whole) !== substr($b, 0, $whole)) {
            return false;
        }

        $rest = $bits % 8;

        return $rest === 0 || ((ord($a[$whole]) ^ ord($b[$whole])) & (0xFF << (8 - $rest)) & 0xFF) === 0;
    }

    /** A list of nothing but hosts with ports is a list, and admits nothing else. */
    public function test_a_list_of_hosts_with_ports_admits_no_other(): void
    {
        $conf = $this->render("git.example.org:8443\n");

        $this->assertSame(1, preg_match_all('/^http_access allow/m', $conf));
        $this->assertStringNotContainsString('docup_allowed', $conf);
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
