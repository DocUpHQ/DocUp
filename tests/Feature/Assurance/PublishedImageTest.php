<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Assurance;

use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/**
 * 🛑 An installation runs the published images, locked down (RM-29, RM-38).
 *
 * S2-04: every container ran as root with the project directory mounted over
 * its code. Whoever could write one file through the application could write
 * the code the runner executes beside the Docker socket, which is the host.
 * And because the code came from the directory, nothing that was scanned or
 * signed was ever the thing that ran.
 *
 * These read the files an operator gets. CI's `install` job reads the same
 * promises from running containers.
 */
final class PublishedImageTest extends TestCase
{
    /** The services that run DocUp's own code with its credentials. */
    private const array APPLICATION = ['app', 'worker', 'scheduler', 'containment'];

    /**
     * Settings `.env.example` offers that no container is given, and why.
     *
     * @var array<string, string>
     */
    private const array NOT_CARRIED = [
        'DB_ROOT_PASSWORD' => 'goes to the database alone',
        'DB_MAINTENANCE_PASSWORD' => 'goes to the scheduler alone (§8.22.1)',
        'DB_BUFFER_POOL_SIZE' => 'is the database server\'s own setting',
        'DOCUP_CGROUP_ROOT' => 'is where compose.builds.yaml mounts the cgroups, so that file decides it',
        'MEMCACHED_HOST' => 'names a cache the stack does not have',
        'BROADCAST_CONNECTION' => 'is compose.websocket.yaml\'s, and the core file names none of that profile (§8.5.22)',
    ];

    /** 🛑 No service of the stack mounts the project directory, or reads `.env` whole. */
    public function test_no_service_mounts_the_project_directory(): void
    {
        foreach (self::stack() as $name => $service) {
            $this->assertArrayNotHasKey('env_file', $service, "{$name} is handed every secret in .env");

            foreach (self::mounts($service) as [$source, $target]) {
                $this->assertDoesNotMatchRegularExpression('#^/app/?$#', $target, "{$name} mounts something over its image's code");

                // A path in the checkout may be a file of configuration, and
                // nothing that runs or that holds a secret.
                if (str_starts_with($source, '.')) {
                    $this->assertMatchesRegularExpression('#^\./deploy/[a-z0-9./-]+\.(conf|sql|sh)$|^\./deploy/mysql/(init|entrypoint)$#', $source, "{$name} mounts {$source} from the checkout");
                }
            }
        }
    }

    /**
     * 🛑 No service but the runner starts as root (RM-288).
     *
     * A service says who it is in the compose file, or runs an image of
     * DocUp's whose last `USER` says it. CI's `install` job reads the same
     * from every running container.
     */
    public function test_no_service_but_the_runner_starts_as_root(): void
    {
        $images = [
            'ghcr.io/docuphq/docup:' => 'deploy/Dockerfile',
            'ghcr.io/docuphq/docup-proxy:' => 'deploy/Dockerfile.proxy',
        ];

        foreach (self::stack() as $name => $service) {
            if ($name === 'runner') {
                continue;
            }

            $user = $service['user'] ?? null;

            foreach ($images as $image => $dockerfile) {
                if ($user === null && str_starts_with((string) $service['image'], $image)) {
                    preg_match_all('/^USER (\S+)$/m', (string) file_get_contents(base_path($dockerfile)), $users);
                    $user = end($users[1]);
                }
            }

            $this->assertIsString($user, "{$name} does not say who it runs as, so its image may start it as root");
            $this->assertMatchesRegularExpression('/^[1-9]\d*:[1-9]\d*$/', $user, "{$name} starts as root");
            $this->assertSame(['ALL'], $service['cap_drop'] ?? null, "{$name} keeps Docker's default capabilities");
            $this->assertContains('no-new-privileges:true', $service['security_opt'] ?? [], $name);
        }
    }

    /** 🛑 Every container with the application's credentials is an ordinary user who can write nothing. */
    public function test_the_application_is_unprivileged_and_read_only(): void
    {
        $services = self::stack();

        foreach (self::APPLICATION as $name) {
            $this->assertHardened($services[$name], $name);
            $this->assertArrayNotHasKey('cap_add', $services[$name], $name);
            $this->assertArrayNotHasKey('user', $services[$name], "{$name}: the image decides, and it says www-data");
            $this->assertStringStartsWith('ghcr.io/docuphq/docup:', (string) $services[$name]['image']);
        }

        $this->assertHardened($services['runner'], 'runner');
        $this->assertSame(['CHOWN', 'DAC_OVERRIDE', 'FOWNER'], $services['runner']['cap_add'] ?? null, 'the runner has a capability SPEC §19 (48) does not give it');
        $this->assertStringStartsWith('ghcr.io/docuphq/docup-runner:', (string) $services['runner']['image']);

        $dockerfile = (string) file_get_contents(base_path('deploy/Dockerfile'));
        $last = substr($dockerfile, (int) strrpos($dockerfile, "\nFROM "));
        $this->assertStringContainsString(' AS app', strtok(trim($last), "\n") ?: '');
        $this->assertMatchesRegularExpression('/^USER 33:33$/m', $last, 'the application image runs as root');
    }

    /**
     * 🛑 The nginx edge's application is www-data too, commands included.
     *
     * RM-295: its image was root, and php-fpm dropped to www-data by itself. A
     * command run with `docker compose exec` did not, so one that wrote the
     * day's first log line left a log file the site could not write, and every
     * request that logs anything answered 500 with nothing logged.
     */
    public function test_the_nginx_edges_application_is_never_root(): void
    {
        $services = self::services('compose.nginx.yaml');
        $dockerfile = (string) file_get_contents(base_path('deploy/Dockerfile.fpm'));

        preg_match_all('/^USER (\S+)$/m', $dockerfile, $users);
        $this->assertSame('33:33', end($users[1]), 'the nginx edge\'s application image runs as root');
        $this->assertArrayNotHasKey('user', $services['app'], 'the image decides, and it says www-data');

        // Root is one container that hands the directories over and exits.
        $this->assertSame('0:0', $services['prepare']['user'] ?? null);
        $this->assertSame(['true'], $services['prepare']['command'] ?? null, 'the root container does something besides its entrypoint');
        $this->assertSame('none', $services['prepare']['network_mode'] ?? null);
        $this->assertSame($services['app']['build'], $services['prepare']['build'], 'the two are not the same image');
        $this->assertSame($services['app']['volumes'], $services['prepare']['volumes'], 'something the application writes is not handed over');
        $this->assertSame('service_completed_successfully', $services['app']['depends_on']['prepare']['condition'] ?? null);
    }

    /** The websocket overlay adds a process that holds the same credentials. */
    public function test_the_websocket_overlay_is_held_to_the_same(): void
    {
        foreach (self::services('compose.websocket.yaml') as $name => $service) {
            if (isset($service['image'])) {
                $this->assertHardened($service, $name);
            }
        }
    }

    /**
     * 🛑 Every setting `.env.example` offers reaches the application.
     *
     * `.env` is no longer in the container, so a setting this list leaves out
     * is one an operator sets and nothing reads: no error, and no effect.
     */
    public function test_every_offered_setting_reaches_the_application(): void
    {
        $environment = self::services('compose.yaml')['worker']['environment'] ?? [];
        $this->assertIsArray($environment);

        preg_match_all('/^#? ?([A-Z][A-Z0-9_]+)=/m', (string) file_get_contents(base_path('.env.example')), $offered);

        // Read by the application, as opposed to by Compose or the front end.
        $read = '';

        foreach (glob(base_path('config/*.php')) ?: [] as $file) {
            $read .= (string) file_get_contents($file);
        }

        $missing = [];

        foreach (array_unique($offered[1]) as $name) {
            if (str_contains($read, "'".$name."'") && ! array_key_exists($name, $environment) && ! isset(self::NOT_CARRIED[$name])) {
                $missing[] = $name;
            }
        }

        $this->assertSame([], $missing, 'an operator can set these in .env and the application never sees them; add them to x-app-environment in compose.yaml');
        $this->assertGreaterThan(100, count($environment));
    }

    /**
     * 🛑 Every `{$NAME}` the edge's Caddyfile reads reaches the container
     * that runs it. DOCUP_EDGE_ACME_DIRECTORY was named in no Compose file,
     * so an internal certificate authority set in `.env` was never used
     * (RM-778, B43-5).
     */
    public function test_every_setting_the_caddyfile_reads_reaches_the_edge(): void
    {
        $environment = self::services('compose.yaml')['app']['environment'] ?? [];
        $this->assertIsArray($environment);

        preg_match_all('/\{\$([A-Z][A-Z0-9_]*)/', (string) file_get_contents(base_path('deploy/Caddyfile')), $read);
        $this->assertNotSame([], $read[1], 'the Caddyfile reads no setting, so this checked nothing');

        foreach (array_unique($read[1]) as $name) {
            $this->assertArrayHasKey($name, $environment, "deploy/Caddyfile reads {$name}, and compose.yaml does not pass it to app");
            $this->assertStringContainsString($name, (string) file_get_contents(base_path('.env.example')), "{$name} is not offered in .env.example");
        }
    }

    /** The runner is told how to build, and what the application is told agrees with it. */
    public function test_the_runner_and_the_application_agree_about_the_build_images(): void
    {
        $services = self::stack();
        $named = [];

        foreach (self::services('compose.images.yaml') as $key => $service) {
            $setting = 'DOCUP_IMAGE_'.strtoupper($key);
            $image = (string) $service['image'];
            $named[$setting] = $image;

            foreach (['worker', 'runner'] as $reader) {
                $this->assertSame('${'.$setting.':-'.$image.'}', $services[$reader]['environment'][$setting] ?? null, "{$reader} looks for a build image compose.images.yaml does not fetch");
            }

            $this->assertSame('none', $service['network_mode'] ?? null);
        }

        // Every image the configuration knows, and the warden beside them.
        $expected = array_map(static fn (string $key): string => 'DOCUP_IMAGE_'.strtoupper($key), [...array_keys((array) config('builds.images')), 'warden']);
        $this->assertEqualsCanonicalizing($expected, array_keys($named));
    }

    /**
     * 🛑 The release publishes every image the compose files name, and no
     * installation names one it does not.
     */
    public function test_the_release_publishes_what_an_installation_pulls(): void
    {
        $pulled = [];

        foreach (['compose.yaml', 'compose.builds.yaml', 'compose.websocket.yaml', 'compose.images.yaml'] as $file) {
            foreach (self::services($file) as $service) {
                if (preg_match('#^ghcr\.io/docuphq/([a-z-]+):#', (string) ($service['image'] ?? ''), $image) === 1) {
                    $pulled[$image[1]] = true;
                }
            }
        }

        /** @var array{jobs: array{images: array{strategy: array{matrix: array{include: list<array{publish?: string}>}}}}} $release */
        $release = Yaml::parseFile(base_path('.github/workflows/release.yml'));
        $published = array_filter(array_column($release['jobs']['images']['strategy']['matrix']['include'], 'publish'));

        $this->assertEqualsCanonicalizing(array_keys($pulled), array_values($published));
    }

    /**
     * 🛑 A release's tree runs that release's images. The version is written
     * in the compose files and in `RELEASE`, and the two are one number.
     */
    public function test_the_compose_files_name_the_release_the_tree_is(): void
    {
        $release = trim((string) file_get_contents(base_path('RELEASE')));
        $found = 0;

        foreach (glob(base_path('compose*.yaml')) ?: [] as $file) {
            preg_match_all('/\$\{DOCUP_VERSION:-([^}]*)\}/', (string) file_get_contents($file), $defaults);

            foreach ($defaults[1] as $default) {
                $found++;
                $this->assertSame($release, $default, basename($file).' runs the images of another release');
            }
        }

        $this->assertGreaterThan(10, $found);
    }

    /**
     * 🛑 What enters an image is a list of what may, never of what may not.
     * A published image is public for ever, and the files beside a Dockerfile
     * are `.env`, keys and database dumps.
     */
    public function test_the_build_context_is_an_allowlist(): void
    {
        $lines = array_values(array_filter(
            array_map(trim(...), explode("\n", (string) file_get_contents(base_path('.dockerignore')))),
            static fn (string $line): bool => $line !== '' && ! str_starts_with($line, '#'),
        ));

        $this->assertSame('*', $lines[0], 'the first rule has to refuse everything');

        foreach ($lines as $line) {
            $this->assertDoesNotMatchRegularExpression('#^!(\*|\.|/)?$|^!(\.env|\.git|_docs|tests|vendor|node_modules|CLAUDE\.md|\.claude|storage)/?$#', $line, "{$line} lets something in that no image may hold");
        }

        // Refused again, after the directories are let in.
        foreach (['**/.env', '**/*.key', '**/*.pem', '**/auth.json', '**/node_modules'] as $refused) {
            $at = array_search($refused, $lines, true);
            $this->assertNotFalse($at, "{$refused} can be copied in with a directory");
            $this->assertSame([], preg_grep('/^!/', array_slice($lines, (int) $at)), 'a later rule lets files back in');
        }
    }

    /** 🛑 The overlay that mounts the checkout says it is not for an installation, and no operator document names it. */
    public function test_no_operator_document_tells_anybody_to_mount_the_checkout(): void
    {
        foreach (['compose.source.yaml', 'compose.builds-source.yaml'] as $overlay) {
            $this->assertStringContainsString('NEVER for an installation', (string) file_get_contents(base_path($overlay)));
        }

        foreach (glob(base_path('docs/operator/docs/*.md')) ?: [] as $page) {
            $this->assertDoesNotMatchRegularExpression('/compose\.(builds-)?source\.yaml/', (string) file_get_contents($page), basename($page));
        }
    }

    /** @param  array<string, mixed>  $service */
    private function assertHardened(array $service, string $name): void
    {
        $this->assertTrue($service['read_only'] ?? false, "{$name} can write to its own filesystem");
        $this->assertSame(['ALL'], $service['cap_drop'] ?? null, "{$name} keeps a capability");
        $this->assertContains('no-new-privileges:true', (array) ($service['security_opt'] ?? []), "{$name} can gain a privilege");
        $this->assertNotTrue($service['privileged'] ?? false, $name);
    }

    /** @return array<string, array<string, mixed>> */
    private static function services(string $file): array
    {
        /** @var array{services: array<string, array<string, mixed>>} $parsed */
        $parsed = Yaml::parseFile(base_path($file), Yaml::PARSE_CUSTOM_TAGS);

        return $parsed['services'];
    }

    /**
     * 🛑 §4.1 G1, RM-292: one command starts a clean host.
     *
     * Docker fills a new volume from the image while it creates a container.
     * Containers that share one and are created together copy over each other,
     * and Docker refuses one of them with "file exists". Compose creates a
     * service after those it depends on, which is the order this asserts.
     */
    public function test_the_application_fills_the_storage_volume_before_anything_else_mounts_it(): void
    {
        $sharers = [];

        foreach (['compose.yaml', 'compose.builds.yaml', 'compose.websocket.yaml'] as $file) {
            foreach (self::services($file) as $name => $service) {
                if ($name === 'app' || ! in_array('storage', array_column(self::mounts($service), 0), true)) {
                    continue;
                }

                $sharers[] = $name;
                $this->assertIsArray($service['depends_on'] ?? null, $name);
                $this->assertArrayHasKey('app', $service['depends_on'], "{$name} is created at the same moment as the application");
            }
        }

        $this->assertSame(['worker', 'scheduler', 'containment', 'websocket'], $sharers);
    }

    /**
     * Every service an installation can run: the stack, and what building adds.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function stack(): array
    {
        return self::services('compose.yaml') + self::services('compose.builds.yaml');
    }

    /**
     * @param  array<string, mixed>  $service
     * @return list<array{0: string, 1: string}> what is mounted, and where
     */
    private static function mounts(array $service): array
    {
        $mounts = [];

        foreach ((array) ($service['volumes'] ?? []) as $volume) {
            if (is_string($volume)) {
                // `${NAME:-/default}:/target`: the colon in the braces is not the separator.
                $parts = explode(':', (string) preg_replace('/\$\{[^}]*\}/', '/host', $volume));
                $mounts[] = [$parts[0], $parts[1] ?? $parts[0]];
            }
        }

        return $mounts;
    }
}
