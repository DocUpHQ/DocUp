<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Builds;

use App\Builds\Sandbox\EgressAllowlist;
use Illuminate\Support\Facades\Process;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * 🛑 The application never reads a line of the egress allowlist as a permitted
 * host when the proxy does not (§8.5.9, RM-264).
 *
 * `deploy/egress-allowlist.conf` has two readers, and each parses it itself:
 * `deploy/proxy-entrypoint.sh`, which renders squid's ACL from it at start-up,
 * and {@see EgressAllowlist}, which answers `docup:doctor` and the §8.5.12
 * self-test. A host the application reads and the proxy refuses is a host an
 * operator is told is allowed while every build that needs it fails.
 *
 * So every line shape goes through both readers: the entrypoint's own loop,
 * cut from the shipped script where it stops parsing, and the class. The
 * script is run rather than restated, because a copy of its `case` in this
 * file would agree with the class whatever the script said.
 */
final class EgressAllowlistTest extends TestCase
{
    /** The line after the entrypoint's parsing loop, where it starts rendering squid's configuration. */
    private const string END_OF_PARSING = 'if [ -z "$HOSTS" ]; then';

    /** @var list<string> */
    private array $temporary = [];

    protected function tearDown(): void
    {
        foreach ($this->temporary as $path) {
            @unlink($path);
        }

        parent::tearDown();
    }

    /**
     * Each line, with what the application reads and what the proxy reads: a
     * list of hosts, or null where the proxy refuses to start.
     *
     * The last three are the safe direction, where the application is the
     * stricter reader: it refuses a name the proxy passes to squid. They are
     * asserted so that a change on either side is seen, not because the
     * difference is wanted.
     *
     * @return iterable<string, array{string, list<string>, list<string>|null}>
     */
    public static function lines(): iterable
    {
        yield 'an exact host' => ['pypi.org', ['pypi.org'], ['pypi.org']];
        yield 'an exact host and a comment' => ['pypi.org # the index', ['pypi.org'], ['pypi.org']];
        yield 'upper case' => ['PyPI.org', ['pypi.org'], ['PyPI.org']];
        yield 'a leading-dot wildcard' => ['.pythonhosted.org', [], null];
        yield 'a star wildcard' => ['*.pythonhosted.org', [], null];
        yield 'a star inside a label' => ['files*.pythonhosted.org', [], null];
        yield 'an underscore' => ['pypi_mirror.example', [], null];
        yield 'the port every host has' => ['pypi.org:443', ['pypi.org'], ['pypi.org']];
        yield 'a port of its own' => ['Git.example.org:8443 # ours', ['git.example.org:8443'], ['Git.example.org:8443']];
        yield 'the highest port' => ['git.example.org:65535', ['git.example.org:65535'], ['git.example.org:65535']];
        yield 'past the highest port' => ['git.example.org:65536', [], null];
        yield 'a port of six digits' => ['git.example.org:100000', [], null];
        yield 'port nought' => ['git.example.org:0', [], null];
        yield 'a port with a leading nought' => ['git.example.org:0443', [], null];
        yield 'a colon and no port' => ['git.example.org:', [], null];
        yield 'two ports' => ['git.example.org:8443:22', [], null];
        yield 'a port and no host' => [':8443', [], null];
        yield 'a wildcard with a port' => ['.example.org:8443', [], null];
        yield 'a scheme' => ['https://pypi.org', [], null];
        yield 'a leading hyphen' => ['-pypi.org', [], ['-pypi.org']];
        yield 'an empty label' => ['pypi..org', [], ['pypi..org']];
        yield 'a space inside the name' => ['pypi. org', [], ['pypi.org']];
    }

    /**
     * 🛑 Both readers on one line, and the rule between them.
     *
     * @param  list<string>  $application  the hosts {@see EgressAllowlist} reads
     * @param  list<string>|null  $proxy  the hosts the entrypoint renders, or null when it refuses to start
     */
    #[DataProvider('lines')]
    public function test_the_application_reads_no_host_the_proxy_refuses(string $line, array $application, ?array $proxy): void
    {
        $file = $this->allowlist($line."\n");

        $read = $this->applicationReads($file);
        $rendered = $this->proxyReads($file);

        $this->assertSame($application, $read, "the application's reading of '{$line}'");
        $this->assertSame($proxy, $rendered, "the proxy's reading of '{$line}'");

        foreach ($read as $host) {
            $this->assertContains($host, array_map(strtolower(...), $rendered ?? []), "the application permits {$host} and the proxy refuses it");
        }
    }

    /**
     * The cut is taken from the shipped script and still parses.
     *
     * A refactor that moved the marker would otherwise make every case above
     * fail with a message about squid rather than about this test.
     */
    public function test_the_entrypoint_still_has_the_line_the_parsing_ends_at(): void
    {
        $script = (string) file_get_contents(base_path('deploy/proxy-entrypoint.sh'));

        $this->assertSame(1, substr_count($script, self::END_OF_PARSING), 'deploy/proxy-entrypoint.sh no longer ends its parsing loop where this test cuts it');
        $this->assertSame(['pypi.org', 'files.pythonhosted.org'], $this->proxyReads($this->allowlist("pypi.org\nfiles.pythonhosted.org\n")));
    }

    /** @return list<string> */
    private function applicationReads(string $file): array
    {
        config(['builds.sandbox.allowlist_file' => $file]);

        return EgressAllowlist::load()->hosts;
    }

    /**
     * The entrypoint up to the end of its parsing loop, then the hosts it
     * collected, one a line.
     *
     * @return list<string>|null null when the entrypoint refuses to start
     */
    private function proxyReads(string $file): ?array
    {
        $script = (string) file_get_contents(base_path('deploy/proxy-entrypoint.sh'));
        $cut = strpos($script, self::END_OF_PARSING);

        if ($cut === false) {
            $this->fail('deploy/proxy-entrypoint.sh no longer ends its parsing loop where this test cuts it');
        }

        $parser = $this->temporary(substr($script, 0, $cut)."printf '%s\\n' \$HOSTS\n");
        $result = Process::env(['DOCUP_EGRESS_ALLOWLIST' => $file])->run(['sh', $parser]);

        if (! $result->successful()) {
            $this->assertStringContainsString('docup-proxy:', $result->errorOutput(), 'the entrypoint failed for a reason of its own: '.$result->errorOutput());

            return null;
        }

        return array_values(array_filter(
            explode("\n", $result->output()),
            static fn (string $host): bool => $host !== '',
        ));
    }

    private function allowlist(string $contents): string
    {
        return $this->temporary($contents);
    }

    private function temporary(string $contents): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'docup-egress-');
        file_put_contents($path, $contents);
        $this->temporary[] = $path;

        return $path;
    }
}
