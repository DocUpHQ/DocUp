<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature;

use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/**
 * 🛑 SPEC 8.1.3: MailPit and phpMyAdmin are absent from the production compose
 * file AS IMAGES, not merely disabled by a profile.
 *
 * The reasoning is in the requirement: a profile can be flipped by an operator
 * in a hurry, and a missing service cannot. This test asserts both halves -
 * absent from production, present in development - because a test that only
 * checked absence would pass just as happily if someone deleted them from both
 * and quietly broke the development experience instead.
 */
final class ComposeFilesTest extends TestCase
{
    private function compose(string $file): string
    {
        $path = base_path($file);

        $this->assertFileExists($path, "{$file} is a Phase 01 deliverable");

        return (string) file_get_contents($path);
    }

    public function test_the_production_compose_file_contains_no_development_images(): void
    {
        $production = $this->compose('compose.yaml');

        // Assert against STRUCTURE, not prose: compose.yaml carries a comment
        // explaining this very requirement, and a whole-file grep would fail on
        // its own documentation.
        foreach (['mailpit', 'phpmyadmin', 'adminer'] as $forbidden) {
            $this->assertDoesNotMatchRegularExpression(
                '/^\s{2}'.preg_quote($forbidden, '/').'\s*:/mi',
                $production,
                "compose.yaml declares a [{$forbidden}] service (SPEC 8.1.3): a profile can be "
                .'flipped, a missing service cannot.',
            );

            $this->assertDoesNotMatchRegularExpression(
                '/^\s*image:\s*\S*'.preg_quote($forbidden, '/').'/mi',
                $production,
                "compose.yaml references a [{$forbidden}] image (SPEC 8.1.3)",
            );
        }
    }

    public function test_the_development_overlay_provides_them_on_loopback_only(): void
    {
        $dev = $this->compose('compose.dev.yaml');

        $this->assertStringContainsString('mailpit', $dev);
        $this->assertStringContainsString('phpmyadmin', $dev);

        // SPEC 8.1.2: bound to 127.0.0.1, never 0.0.0.0. A development mail
        // catcher reachable from the network is an open relay and a mailbox.
        foreach (['127.0.0.1:1025:1025', '127.0.0.1:8025:8025', '127.0.0.1:8081:80'] as $binding) {
            $this->assertStringContainsString(
                $binding,
                $dev,
                "development services must bind to loopback only; expected [{$binding}]",
            );
        }
    }

    /**
     * The EXACT service set, each mapped to the component of SPEC 8.1.1 it
     * implements (RM-158). A new service fails here until somebody decides
     * which component it belongs to, and a new component needs the amendment
     * to §8.1.1 that says why.
     */
    public function test_the_production_stack_is_the_components_the_spec_names(): void
    {
        $production = $this->compose('compose.yaml');
        $builds = $this->compose('compose.builds.yaml');

        /*
         * 🛑 `worker` is the queue worker in SPEC 11.2's app zone, and holds
         * the database credentials. `runner` is the sandbox broker, and holds
         * the container-runtime socket and no credential at all. They are two
         * services because no process may hold both.
         *
         * `scheduler` is here because its ABSENCE once went unnoticed, and
         * with it the daily audit anchor (§8.22.1) and the hard purge
         * (§8.22.6). A scheduler that is absent looks exactly like one with
         * nothing due.
         */
        $components = [
            'app' => 'the application',
            'scheduler' => 'the application',
            'containment' => 'the application',
            'db' => 'MySQL',
            'cache' => 'Valkey',
            'worker' => 'a queue worker',
        ];

        $this->assertEqualsCanonicalizing(
            array_keys($components),
            array_keys($this->services($production)),
            'compose.yaml defines a service §8.1.1 does not account for, or lost one',
        );

        // 🛑 §8.1.7: the build runner comes with building, and from one file.
        $this->assertEqualsCanonicalizing(
            ['app', 'worker', 'scheduler', 'runner', 'proxy'],
            array_keys($this->services($builds)),
            'compose.builds.yaml adds a service §8.1.1 does not account for',
        );
        $this->assertStringContainsString('# Six services and no external account', $production, 'the header states the count this test asserts');

        $this->assertStringContainsString(
            'schedule:work',
            $production,
            '🛑 the scheduler service must actually run the scheduler; a container that boots and waits is the bug this caught',
        );

        $this->assertStringContainsString('mysql:8.4', $production, 'SPEC 11.1: MySQL 8.4 LTS; 8.0 is EOL');
        $this->assertStringContainsString('valkey', $production, 'SPEC 11.1: Valkey, not Redis');
    }

    /**
     * 🛑 §8.12.22's "boot-time **and** CI check" has its boot-time half (C-06).
     *
     * `deploy/containment-self-test.sh` once ran only in CI, while two
     * docblocks said it ran at start-up. The service is a one-shot that waits
     * for the app, and the app never waits for it: the edge the probe goes
     * through IS the app container, so the other dependency could never be
     * satisfied, and a cold start must not be held up by its own proof.
     */
    public function test_the_stack_runs_the_containment_self_test_once_per_start(): void
    {
        /** @var array{services: array<string, array<string, mixed>>} $production */
        $production = Yaml::parseFile(base_path('compose.yaml'));
        $service = $production['services']['containment'] ?? null;

        $this->assertIsArray($service, '🛑 §8.12.22: no service runs the containment self-test at start-up');
        $this->assertSame(['sh', 'deploy/containment-self-test.sh'], $service['command'] ?? null);
        $this->assertSame('no', $service['restart'] ?? null, 'a one-shot proof must not loop');

        $dependsOn = is_array($service['depends_on'] ?? null) ? $service['depends_on'] : [];
        $this->assertArrayHasKey('app', $dependsOn, 'the probe goes through the app container\'s edge');
        $this->assertArrayHasKey('db', $dependsOn, 'the plan is read from the database');

        $environment = is_array($service['environment'] ?? null) ? $service['environment'] : [];
        // RM-722: from .env, so a proxy that ends TLS can be probed through; an empty edge stays empty (`-`, not `:-`).
        $this->assertSame('${DOCUP_CONTAINMENT_EDGE-app}', $environment['DOCUP_CONTAINMENT_EDGE'] ?? null);
        $this->assertSame('${DOCUP_CONTAINMENT_SCHEME:-auto}', $environment['DOCUP_CONTAINMENT_SCHEME'] ?? null);
        $this->assertArrayHasKey('APP_KEY', $environment, 'it boots the application, as the app does');

        foreach ($production['services'] as $name => $other) {
            $theirs = is_array($other['depends_on'] ?? null) ? $other['depends_on'] : [];

            $this->assertArrayNotHasKey(
                'containment',
                $theirs,
                $name.' waits for the containment proof, which waits for the app: a start that cannot finish',
            );
        }
    }

    /**
     * 🛑 RM-723 (§8.5.9, §8.5.18): a setting offered in .env reaches every
     * service that uses it. Four reached half the stack: a changed workspace
     * root, proxy port or sandbox network stopped every build, and a Redis
     * password made every request's cache and rate limiter fail.
     */
    public function test_each_offered_setting_reaches_every_service_that_uses_it(): void
    {
        $builds = Yaml::parseFile(base_path('compose.builds.yaml'));
        $main = Yaml::parseFile(base_path('compose.yaml'));
        $runner = $builds['services']['runner'] ?? [];
        $root = '${DOCUP_WORKSPACE_ROOT:-/var/lib/docup/workspaces}';

        $this->assertContains($root.':'.$root, $runner['volumes'] ?? [], 'the workspace is not at the same path on both sides');
        $this->assertArrayHasKey('DOCUP_WORKSPACE_ROOT', $runner['environment'] ?? [], 'the runner is not told the workspace root');

        $this->assertArrayHasKey('DOCUP_PROXY_PORT', $runner['environment'] ?? []);
        $this->assertArrayHasKey('DOCUP_PROXY_PORT', $builds['services']['proxy']['environment'] ?? [], 'squid is not told the port the builds use');

        $this->assertArrayHasKey('DOCUP_SANDBOX_NETWORK', $runner['environment'] ?? []);
        $this->assertSame('${DOCUP_SANDBOX_NETWORK:-docup_sandboxes}', $builds['networks']['sandboxes']['name'] ?? null, 'the network is not named from the setting the runner reads');

        $cache = $main['services']['cache'] ?? [];
        $this->assertArrayHasKey('REDIS_PASSWORD', $cache['environment'] ?? [], 'Valkey is not told the password the application sends');
        $this->assertStringContainsString('--requirepass "$$REDIS_PASSWORD"', implode(' ', (array) ($cache['command'] ?? [])));
    }

    /**
     * 🛑 RM-724 (§11.3): the nginx stack the TLS guide sends operators to is
     * an installation. It had no worker and no scheduler, so no build,
     * publish, email, purge or audit anchor ever ran, and its database was
     * in an anonymous volume that `docker compose down` threw away.
     */
    public function test_the_nginx_stack_runs_everything_an_installation_needs(): void
    {
        $nginx = Yaml::parseFile(base_path('compose.nginx.yaml'));
        $services = $nginx['services'] ?? [];

        foreach (['app', 'db', 'cache', 'worker', 'scheduler'] as $name) {
            $this->assertArrayHasKey($name, $services, "compose.nginx.yaml has no {$name}");
        }

        $this->assertSame(['php', 'artisan', 'queue:work', '--tries=1', '--max-time=3600'], $services['worker']['command'] ?? null);
        $this->assertSame(['php', 'artisan', 'schedule:work'], $services['scheduler']['command'] ?? null);
        $this->assertContains('db:/var/lib/mysql', $services['db']['volumes'] ?? [], 'the database is in an anonymous volume');
        $this->assertArrayHasKey('db', $nginx['volumes'] ?? []);
        $this->assertStringContainsString('compose.nginx.yaml', (string) file_get_contents(base_path('docs/operator/docs/tls.md')));
    }

    /**
     * 🛑 The runner must declare its own healthcheck.
     *
     * The FrankenPHP base image ships a HEALTHCHECK that curls Caddy's admin
     * API on port 2019. The runner is a queue worker and serves no HTTP, so
     * inheriting it leaves the container permanently unhealthy - which is the
     * state it was once found in.
     *
     * That matters beyond tidiness: anything gated on
     * `condition: service_healthy` for the runner would wait for ever, and
     * once a container is permanently unhealthy a genuine failure looks
     * exactly like the standing one. Asserted here because the symptom is
     * invisible unless somebody happens to read `docker compose ps`.
     */
    public function test_the_runner_overrides_the_inherited_http_healthcheck(): void
    {
        $production = $this->compose('compose.builds.yaml');

        $runnerAt = strpos($production, "\n  runner:");
        $this->assertNotFalse($runnerAt);

        // The runner's block ends where the proxy's begins.
        $proxyAt = strpos($production, "\n  proxy:", $runnerAt);
        $runner = substr(
            $production,
            $runnerAt,
            ($proxyAt === false ? strlen($production) : $proxyAt) - $runnerAt,
        );

        $this->assertStringContainsString(
            'healthcheck:',
            $runner,
            'the runner inherits the base image HTTP healthcheck unless it declares its own',
        );

        // Comments stripped before the negative assertion, for the third time
        // in this codebase: ArchitectureTest::code() does the same for PHP
        // because two of its tests failed on their own documentation. The
        // comment beside this healthcheck explains what port 2019 is, and a
        // plain search would therefore match the explanation of the rule
        // rather than a violation of it.
        $this->assertStringNotContainsString(
            '2019',
            $this->withoutComments($runner),
            'port 2019 is Caddy\'s admin API; the runner serves no HTTP',
        );
    }

    /**
     * 🛑 RM-113 (A-15): a published port is reachable only from a network
     * Docker publishes from, and it publishes nothing from an `internal`
     * one. phpMyAdmin sat on `data` alone, so its loopback binding was dead
     * and nothing said so. Every service with `ports`, in either file, joins
     * at least one network that is not internal.
     */
    public function test_every_published_port_is_on_a_network_docker_publishes_from(): void
    {
        $internal = [];
        $services = [];

        foreach (['compose.yaml', 'compose.builds.yaml', 'compose.dev.yaml'] as $file) {
            /** @var array{services?: array<string, array<string, mixed>>, networks?: array<string, mixed>} $parsed */
            $parsed = Yaml::parse($this->compose($file));

            foreach ($parsed['networks'] ?? [] as $name => $network) {
                $internal[$name] = is_array($network) && ($network['internal'] ?? false) === true;
            }

            foreach ($parsed['services'] ?? [] as $name => $service) {
                $services[$name] = array_merge($services[$name] ?? [], $service);
            }
        }

        $published = 0;

        foreach ($services as $name => $service) {
            if (empty($service['ports'])) {
                continue;
            }

            $published++;
            $networks = $service['networks'] ?? ['default'];
            $networks = array_is_list($networks) ? $networks : array_keys($networks);
            $routable = array_filter($networks, static fn (string $n): bool => ! ($internal[$n] ?? false));

            $this->assertNotEmpty($routable, "{$name} publishes a port but joins only internal networks");
        }

        $this->assertGreaterThanOrEqual(3, $published, 'app, MailPit and phpMyAdmin all publish');
    }

    /** @return array<string, mixed> the services one compose file defines */
    private function services(string $yaml): array
    {
        /** @var array{services: array<string, mixed>} $parsed */
        $parsed = Yaml::parse($yaml);

        return $parsed['services'];
    }

    /**
     * Strip whole-line YAML comments.
     *
     * Whole-line only, deliberately: an inline `#` can legitimately appear
     * inside a quoted scalar such as a password, and a parser clever enough to
     * tell the two apart is a parser that can be wrong. Assertions that need
     * this helper should be written against whole-line comments.
     */
    private function withoutComments(string $yaml): string
    {
        $kept = array_filter(
            preg_split('/\R/', $yaml) ?: [],
            static fn (string $line): bool => ! str_starts_with(ltrim($line), '#'),
        );

        return implode("\n", $kept);
    }
}
