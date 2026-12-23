<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Agents;

use App\Artifacts\RejectionCode;
use App\Auth\AccessLevel;
use App\Auth\OrganisationContext;
use App\Auth\PasswordPolicy;
use App\Auth\Role;
use App\Models\Project;
use App\Models\User;
use App\Readers\Grants\Grant;
use App\Readers\ReaderCookies;
use App\Readers\ReaderSessions;
use App\Support\Origins;
use App\Support\Uuid;
use App\Tls\WildcardZones;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * 🛑 The pages an AI agent installs DocUp from say what is true (§8.25).
 *
 * An agent does what the page says. It does not notice that a command looks
 * wrong, and it repeats a mistake on somebody's server. So everything here
 * that can be held to the application is: the commands and settings in
 * `OperatorCommandsTest`, and in this file the order of the install, the
 * hostnames, the API calls, the names a certificate is imported under, and
 * the links between the pages.
 *
 * What a test process cannot show is Docker. The blocks of every page were run
 * unedited on a bare Ubuntu server when they were written, and RM-383 records
 * that run.
 */
final class AgentDocsTest extends TestCase
{
    use DatabaseTransactions;

    private const string SITE = 'https://docup.co.uk/';

    /** Each page in `agents/`, and the entry an agent finds it from. */
    #[Test]
    public function the_index_lists_every_page_and_follows_the_llms_txt_format(): void
    {
        $index = $this->read('agents/llms.txt');
        $lines = explode("\n", $index);

        // llmstxt.org: one H1 first, a block quote, then H2 sections of link lists.
        $this->assertSame('# DocUp', $lines[0]);
        $this->assertStringStartsWith('> ', $lines[2]);
        $this->assertSame(1, preg_match_all('/^# /m', $index));

        $sections = preg_split('/^## .*$/m', $index) ?: [];
        $this->assertGreaterThan(3, count($sections));

        foreach (array_slice($sections, 1) as $section) {
            foreach (array_filter(explode("\n", trim($section))) as $entry) {
                $this->assertMatchesRegularExpression('/^- \[[^\]]+\]\(https:\/\/[^)]+\)(: .+)?$/', $entry);
            }
        }

        foreach ($this->pages() as $page) {
            $this->assertStringContainsString('('.self::SITE.$page.')', $index, "llms.txt does not list {$page}");
            $this->assertStringContainsString('('.$page.')', $this->read('AGENTS.md'), "AGENTS.md does not list {$page}");
        }
    }

    /** A link to another page, and to a heading in it, goes somewhere. */
    #[Test]
    public function every_link_between_the_pages_resolves(): void
    {
        $checked = 0;

        foreach (['AGENTS.md', 'agents/llms.txt', ...$this->pages()] as $page) {
            $text = $this->read($page);
            preg_match_all('/\]\(([^)\s]+)\)/', $text, $links);

            foreach ($links[1] as $link) {
                // The website serves `agents/` and `skills/` under the same names (§8.25).
                $local = str_starts_with($link, self::SITE) ? substr($link, strlen(self::SITE)) : null;

                if ($local === null && str_starts_with($link, 'http')) {
                    continue;
                }

                [$path, $anchor] = [...explode('#', $local ?? $link, 2), ''];
                $target = match (true) {
                    $path === '' => $page,
                    $local !== null || ! str_contains($page, '/') => $path,
                    default => dirname($page).'/'.$path,
                };

                $this->assertFileExists(base_path($target), "{$page} links to {$link}");

                if ($anchor !== '') {
                    $this->assertContains($anchor, $this->anchors($this->read($target)), "{$page} links to {$link}");
                }

                $checked++;
            }
        }

        $this->assertGreaterThan(30, $checked);
    }

    /** A file or directory of the checkout that a page tells an agent to read is there. */
    #[Test]
    public function every_file_the_pages_name_is_in_the_repository(): void
    {
        $checked = 0;

        foreach (['AGENTS.md', ...$this->pages()] as $page) {
            preg_match_all('#(?<![\w/.-])((?:docs(?!/\.vitepress)|deploy|agents|skills|tests)/[\w./-]*\w|compose[\w.]*\.yaml|[A-Z]+\.md)#', $this->read($page), $named);

            foreach (array_unique($named[1]) as $file) {
                $this->assertTrue(file_exists(base_path($file)) || file_exists(base_path('agents/'.$file)), "{$page} names {$file}");
                $checked++;
            }
        }

        $this->assertGreaterThan(10, $checked);
    }

    /**
     * 🛑 The install an agent runs is the one the manual gives a person.
     *
     * The database step is the one whose omission nothing on the surface shows,
     * so its three commands are compared character for character.
     */
    #[Test]
    public function the_install_does_what_the_manual_does(): void
    {
        $agent = $this->read('agents/install.md');
        $manual = $this->read('docs/operator/docs/installing.md');

        $append = static function (string $page): array {
            preg_match_all('/^docker compose exec -T db .*$/m', $page, $lines);

            return $lines[0];
        };

        $this->assertCount(3, $append($manual));
        $this->assertSame($append($manual), $append($agent));

        // Every key and password the manual makes, made the same way.
        preg_match('/^sed -i "(.*)" \.env$/m', $manual, $made);
        $this->assertNotEmpty($made);

        foreach (explode('; ', $made[1] ?? '') as $rule) {
            $this->assertStringContainsString($rule, $agent, 'the agent page makes a secret another way, or not at all');
        }

        // In order, because the append-only step takes away what the migrations need.
        $order = array_map(static fn (string $step): int|false => strpos($agent, $step), [
            '.env.example > .env', 'setting DOCUP_APP_HOST', 'docker compose up -d --quiet-pull', 'docup:install --no-interaction',
            '10-audit-append-only.sql', '30-application-principal.sql', 'ssh -t', 'docup:doctor --json',
        ]);
        $this->assertNotContains(false, $order);
        $sorted = $order;
        sort($sorted);
        $this->assertSame($sorted, $order);
    }

    /**
     * 🛑 RM-757: the upgrade an agent runs does what the manual's does. The
     * agent page never fetched the new release's build images or replaced
     * digest pins, so an installation with building on could not build
     * after an upgrade until somebody noticed.
     */
    #[Test]
    public function the_upgrade_does_what_the_manual_does(): void
    {
        $agent = $this->section('agents/operate.md', 'Upgrade');
        $manual = $this->read('docs/operator/docs/upgrading.md');

        foreach (['release notes', 'docker compose -f compose.images.yaml create', 'DOCUP_IMAGE_', 'build-images.env', 'docup:upgrade'] as $step) {
            $this->assertStringContainsString($step, $manual, 'the manual\'s upgrade no longer has: '.$step);
            $this->assertStringContainsString($step, $agent, 'the agent\'s upgrade leaves out what the manual does: '.$step);
        }

        // The build images before the application starts on the new release.
        $order = array_map(static fn (string $step): int|false => strpos($agent, $step), [
            'docup:backup', 'git checkout', 'compose.images.yaml create', 'docker compose up -d --quiet-pull', 'docup:upgrade </dev/null', 'docup:upgrade --confirm',
        ]);
        $this->assertNotContains(false, $order);
        $sorted = $order;
        sort($sorted);
        $this->assertSame($sorted, $order);
    }

    /**
     * 🛑 RM-758: no certbot hook is executed from `/run`. Debian and Ubuntu
     * mount it `noexec`, certbot refuses a hook it cannot execute, and the
     * installation got no certificate. A hook there is handed to `sh`.
     */
    #[Test]
    public function no_hook_is_executed_from_a_noexec_mount(): void
    {
        preg_match_all('/--manual-(?:auth|cleanup)-hook\s+(?:"([^"]+)"|\'([^\']+)\'|(\S+))/', $this->read('agents/dns-and-tls.md'), $hooks, PREG_SET_ORDER);
        $this->assertNotSame([], $hooks, 'the page has no by-hand hook, so this test checks nothing');

        foreach ($hooks as $hook) {
            $command = implode('', array_slice($hook, 1));
            $this->assertDoesNotMatchRegularExpression('#^(?:/run|/tmp|/dev/shm)/#', $command, 'certbot executes this hook from a noexec mount: '.$command);
        }
    }

    /** The settings the page writes are in the file it writes them to, and DocUp starts with its hostnames. */
    #[Test]
    public function the_example_settings_are_ones_docup_starts_with(): void
    {
        preg_match_all('/^setting (DOCUP_[A-Z_]+) (\S+)$/m', $this->read('agents/install.md'), $pairs);
        $settings = array_map(static fn (string $value): string => trim($value, '"'), array_combine($pairs[1], $pairs[2]));

        $this->assertSame(['DOCUP_APP_HOST', 'DOCUP_DOCS_APEX', 'DOCUP_ASSET_HOST', 'DOCUP_PREVIEW_APEX'], array_keys($settings));
        Origins::assert($settings['DOCUP_APP_HOST'], $settings['DOCUP_DOCS_APEX'], $settings['DOCUP_PREVIEW_APEX'], false);

        // `sed` changes a line and never adds one, so the line has to be there.
        $example = $this->read('.env.example');
        preg_match_all('/s.\^([A-Z_]+)=/', $this->read('agents/install.md').$this->read('agents/dns-and-tls.md'), $edited);
        $this->assertGreaterThan(5, count(array_unique($edited[1])));

        foreach (array_unique($edited[1]) as $setting) {
            $this->assertMatchesRegularExpression('/^'.$setting.'=/m', $example, "{$setting} has no line in .env.example to change");
        }

        // 🛑 Every name that needs a certificate is imported, or a wildcard answers for it.
        config(['docup.origins' => [
            'app' => $settings['DOCUP_APP_HOST'], 'docs' => $settings['DOCUP_DOCS_APEX'],
            'assets' => $settings['DOCUP_ASSET_HOST'], 'preview' => $settings['DOCUP_PREVIEW_APEX'],
        ]]);
        preg_match('/^for name in (.*); do\n +docker compose exec -T app php artisan docup:tls:certificate/m', $this->read('agents/dns-and-tls.md'), $loop);
        $imported = array_map(static fn (string $name): string => trim($name, "'"), explode(' ', $loop[1] ?? ''));

        foreach (WildcardZones::certificateNames() as $name) {
            $this->assertTrue(
                in_array($name, $imported, true) || in_array(WildcardZones::wildcardFor($name), $imported, true),
                "{$name} is served and the page imports no certificate for it",
            );
        }
    }

    /**
     * 🛑 §8.25.3: no command shows a secret, asks for one, switches off a
     * protection, or deletes what cannot come back.
     *
     * A block an agent runs is one whose output it reads, so a secret printed
     * there is in somebody's chat history.
     */
    #[Test]
    public function no_command_shows_a_secret_or_deletes_data(): void
    {
        $blocks = [];

        foreach ($this->pages() as $page) {
            foreach ($this->blocks($this->read($page)) as $block) {
                $blocks[] = [$page, $block];
            }
        }

        $this->assertGreaterThan(20, count($blocks));

        foreach ($blocks as [$page, $block]) {
            $this->assertDoesNotMatchRegularExpression('/\bcat \.env\b(?!\.)|\bprintenv\b(?! MYSQL_ROOT_PASSWORD <)|^env$|docker compose config(?! --quiet)/m', $block, $page);
            $this->assertDoesNotMatchRegularExpression('/down\s+(-v|--volumes)|volume\s+(rm|prune)|system\s+prune|--admin-password|keys:export --/', $block, $page);
            $this->assertDoesNotMatchRegularExpression('/curl\b.*(\s-k\b|--insecure)/', $block, $page);
            $this->assertDoesNotMatchRegularExpression('/DOCUP_(UNSAFE|ALLOW|ACKNOWLEDGE|DANGEROUSLY)_/', $block, $page);
        }

        // Where the token is made, it goes to a file only its owner reads.
        $this->assertMatchesRegularExpression('/\( umask 077; .*docup:tokens:create .* > ~\/docup-token \)/', $this->read('agents/publish.md'));
    }

    /** Bash reads every block, so a page cannot carry a quoting mistake. */
    #[Test]
    public function every_block_is_valid_shell(): void
    {
        $checked = 0;

        foreach ($this->pages() as $page) {
            foreach ($this->blocks($this->read($page)) as $block) {
                $result = Process::input($block)->run(['bash', '-n']);
                $this->assertTrue($result->successful(), $page."\n".$block."\n".$result->errorOutput());
                $checked++;
            }
        }

        $this->assertGreaterThan(20, $checked);
    }

    /** The values stated as facts, each from where the application holds it. */
    #[Test]
    public function the_facts_the_pages_state_are_the_applications(): void
    {
        $this->assertStringContainsString('at least '.PasswordPolicy::MINIMUM_LENGTH.' characters', $this->read('agents/install.md'));

        $operate = $this->read('agents/operate.md');

        foreach (Role::cases() as $role) {
            if (! str_starts_with($role->value, 'installation_')) {
                $this->assertStringContainsString('`'.$role->value.'`', $operate, 'a role somebody can be invited with is missing');
            }
        }

        preg_match_all('/`(contract\.[a-z_]+)`/', $this->read('agents/troubleshoot.md').$this->read('agents/publish.md'), $codes);
        $this->assertNotEmpty($codes[1]);

        foreach ($codes[1] as $code) {
            $this->assertNotNull(RejectionCode::tryFrom($code), "{$code} is not a refusal DocUp gives");
        }

        // Every toolchain, by the name people know it by.
        foreach (glob(resource_path('toolchains/*.yaml')) ?: [] as $preset) {
            preg_match('/^name: (.+)$/m', (string) file_get_contents($preset), $name);
            $this->assertNotEmpty($name);
            $this->assertStringContainsString($name[1] ?? "\0", $this->read('agents/llms.txt'));
            $this->assertStringContainsString('| '.($name[1] ?? "\0").' |', $this->read('agents/publish.md'));
        }
    }

    /** 🛑 The publish page's API calls, made in order through the application, publish a site. */
    #[Test]
    public function the_publish_page_publishes(): void
    {
        ['host' => $host] = $this->publish('public');

        // By its file name: the test client drops a trailing slash, which DocUp answers with a redirect.
        $this->get('http://'.$host.'/en/latest/index.html')->assertOk();
    }

    /**
     * 🛑 And a private site, published the way the page says, can be read by
     * its people and by nobody else.
     *
     * The page once said to leave the version's visibility alone for a private
     * project. A new version is `restricted`, so that published a site its own
     * owner could not open, with no error anywhere (§18.37's trial).
     */
    #[Test]
    public function a_private_site_is_read_by_its_people_only(): void
    {
        $page = $this->read('agents/publish.md');
        $this->assertStringContainsString('send `"visibility":"members"` in both the first and the third command', $page);

        foreach (AccessLevel::cases() as $level) {
            $this->assertMatchesRegularExpression('/^\| `'.$level->value.'` \|/m', $page, 'a visibility is missing from the table');
        }

        ['host' => $host, 'slug' => $slug, 'email' => $email] = $this->publish('members');
        $address = 'https://'.$host.'/en/latest/index.html';

        $this->get($address)->assertNotFound();

        $owner = User::query()->where('email', $email)->sole();
        $domain = DB::table('domains')->where('host', $host)->value('id');
        $this->assertIsString($domain);
        $session = app(OrganisationContext::class)->acrossAllOrganisations(static function () use ($slug, $owner, $domain): array {
            $project = Project::query()->where('slug', $slug)->sole();

            return app(ReaderSessions::class)->establish(
                project: $project,
                domainId: $domain,
                subject: $owner,
                combinedEpoch: Grant::combinedEpoch((int) $project->authz_epoch, (int) $project->identity_epoch, (int) $project->permission_epoch),
            );
        });

        $this->withUnencryptedCookie(ReaderCookies::SESSION, (string) $session['handle'])->get($address)->assertOk();
    }

    /**
     * 🛑 Letting assistants read is on once the page's commands have run, and
     * its check tells that apart from off (§8.24.2, §8.25).
     *
     * The check is how an agent finds a gateway standing in front of DocUp,
     * which `docup:doctor` cannot see from inside. It is worth having only if
     * the codes it says to expect are the ones DocUp gives.
     */
    #[Test]
    public function letting_assistants_read_works_as_the_page_says(): void
    {
        config(['docup.mcp.enabled' => false, 'docup.mcp.anonymous' => false, 'docup.origins.app' => null]);
        ['slug' => $slug, 'email' => $email] = $this->publish('public');
        $organisation = 'acme'.substr($slug, strlen('handbook'));
        $page = strtr($this->section('agents/operate.md', 'Let AI assistants read the documentation'), [
            'grace@example.com' => $email,
            'docup:agents acme' => 'docup:agents '.$organisation,
            '--project=handbook' => '--project='.$slug,
            '/mcp/acme' => '/mcp/'.$organisation,
        ]);

        preg_match_all('/^curl .* -w \'(\w+) %\{http_code\}\\\\n\'(?: -X (POST))?(?: -d (\S+))? "\$DOCUP(\/[^"]+)"$/m', $page, $calls, PREG_SET_ORDER);
        preg_match_all('/^\| `(\w+)` \| `(\d{3})` \|/m', $page, $rows);
        $expected = array_combine($rows[1], array_map(intval(...), $rows[2]));
        $this->assertCount(5, $calls);
        $this->assertSame(array_column($calls, 1), array_keys($expected));

        $answers = function () use ($calls): array {
            $codes = [];

            foreach ($calls as [, $label, $method, $form, $path]) {
                parse_str($form, $fields);
                $server = $form === '' ? [] : ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'];
                $codes[$label] = $this->call($method !== '' || $form !== '' ? 'POST' : 'GET', $path, $fields, [], [], $server, $form)->getStatusCode();
            }

            return $codes;
        };

        // Off, as it is installed: what the page says a `404` means.
        $this->assertSame([404, 404, 404], array_values(array_intersect_key($answers(), ['server' => 0, 'organisation' => 0, 'endpoint' => 0])));

        preg_match_all('/php artisan (docup:(?:mcp|agents) .*?) <\/dev\/null/', $page, $commands);
        $this->assertCount(3, $commands[1]);

        foreach ($commands[1] as $i => $command) {
            $exit = Artisan::call($command);
            $output = Artisan::output();
            $this->assertSame(0, $exit, $command."\n".$output);
            $i === 0 && $this->assertMatchesRegularExpression('/enabled +on/', $output);
        }

        $this->assertSame($expected, $answers());
    }

    /**
     * 🛑 The paths a person lets past their gateway are exactly the ones an
     * application calls: one too few and nothing connects, one too many and
     * the gateway is open where it need not be.
     */
    #[Test]
    public function the_paths_for_a_gateway_are_the_ones_an_application_calls(): void
    {
        config(['docup.mcp.enabled' => true, 'docup.origins.app' => null]);
        $rows = static function (string $section): array {
            preg_match_all('/^\| (`\/.*) \|$/m', $section, $rows);

            return $rows[1];
        };
        $agent = $rows($this->section('agents/dns-and-tls.md', 'When a gateway asks people to sign in'));

        $this->assertSame($rows($this->section('docs/operator/docs/agents.md', 'Turn it on for the installation')), $agent, 'the two guides give different paths');
        $listed = array_map(static fn (string $row): string => explode('`', $row)[1], $agent);

        // Every address DocUp gives an application, but the one a browser opens.
        $metadata = $this->getJson('/.well-known/oauth-authorization-server')->assertOk()->json();
        $this->assertIsArray($metadata);
        $called = ['/mcp/acme', '/.well-known/oauth-authorization-server', '/.well-known/oauth-protected-resource/mcp/acme'];

        foreach ($metadata as $name => $address) {
            if (str_ends_with((string) $name, '_endpoint') && $name !== 'authorization_endpoint') {
                $this->assertIsString($address);
                $called[] = (string) parse_url($address, PHP_URL_PATH);
            }
        }

        $matches = static fn (string $pattern, string $path): bool => str_ends_with($pattern, '*')
            ? str_starts_with($path, substr($pattern, 0, -1))
            : $path === $pattern;

        foreach ($called as $path) {
            $this->assertNotEmpty(array_filter($listed, static fn (string $pattern): bool => $matches($pattern, $path)), "{$path} is not let past the gateway");
        }

        foreach ($listed as $pattern) {
            $this->assertNotEmpty(array_filter($called, static fn (string $path): bool => $matches($pattern, $path)), "{$pattern} is let past the gateway and nothing calls it");

            foreach (['/oauth/authorize', '/login', '/api/v3/projects'] as $kept) {
                $this->assertFalse($matches($pattern, $kept), "{$pattern} opens {$kept}");
            }
        }
    }

    // ------------------------------------------------------------- helpers

    /** One `##` section of a page, to the next. */
    private function section(string $page, string $heading): string
    {
        $found = preg_match('/^## '.preg_quote($heading, '/').'\n(.*?)(?=^## |\z)/ms', str_replace("\r\n", "\n", $this->read($page)), $section);
        $this->assertSame(1, $found, "{$page} has no section '{$heading}'");

        return $section[1];
    }

    /**
     * Do what the publish page says, call by call, with its project for `$visibility`.
     *
     * @return array{host: string, slug: string, email: string}
     */
    private function publish(string $visibility): array
    {
        Storage::fake('artifacts');
        Cache::flush();
        $this->beforeApplicationDestroyed(static fn () => app(OrganisationContext::class)->forget());

        $suffix = bin2hex(random_bytes(3));
        $email = 'agent-'.$suffix.'@example.test';
        $this->installationOwner($email);
        $page = strtr($this->read('agents/publish.md'), [
            'grace@example.com' => $email,
            'organisations:create acme' => 'organisations:create acme'.$suffix,
            'grace@example.com acme' => $email.' acme'.$suffix,
            '"slug":"handbook"' => '"slug":"handbook'.$suffix.'"',
            '/projects/handbook/' => '/projects/handbook'.$suffix.'/',
            '"visibility":"public"' => '"visibility":"'.$visibility.'"',
        ]);

        // The organisation and the token, as the page's Artisan commands make them.
        preg_match_all('/php artisan (docup:(?:organisations|tokens):create .*?) <\/dev\/null/', $page, $commands);
        $this->assertCount(2, $commands[1]);
        $token = '';

        foreach ($commands[1] as $command) {
            $exit = Artisan::call($command);
            $output = Artisan::output();
            $this->assertSame(0, $exit, $command."\n".$output);
            $made = json_decode(trim($output), true);
            $token = is_array($made) && is_string($made['token'] ?? null) ? $made['token'] : $token;
        }

        $this->assertNotSame('', $token);

        // Then every curl that calls the API with the token file.
        preg_match_all('/^curl .*? -X (POST|PUT) "\$DOCUP(\/api\/v3\/[^"]+)" -H @"\$HOME\/docup-token"(.*)$/m', $page, $calls, PREG_SET_ORDER);
        $this->assertCount(5, $calls);

        foreach ($calls as [, $method, $path, $rest]) {
            $body = preg_match("/-d '([^']+)'/", $rest, $data) === 1 ? $data[1] : null;
            $files = str_contains($rest, '-F archive=@site.tar.gz') ? ['archive' => $this->site()] : [];
            $server = ['HTTP_AUTHORIZATION' => 'Bearer '.$token] + ($body === null ? [] : ['CONTENT_TYPE' => 'application/json']);
            $response = $this->call($method, $path, [], [], $files, $server, $body);

            $this->assertLessThan(300, $response->getStatusCode(), $method.' '.$path."\n".$response->getContent());
        }

        $apex = config('docup.origins.docs');
        $this->assertIsString($apex);

        return ['host' => 'handbook'.$suffix.'.'.$apex, 'slug' => 'handbook'.$suffix, 'email' => $email];
    }

    /** The archive the page's own packing command makes. */
    private function site(): UploadedFile
    {
        $page = $this->read('agents/publish.md');
        $this->assertSame(1, preg_match('/^STAGE=.*$/m', $page, $pack));

        $directory = sys_get_temp_dir().'/docup-agent-'.bin2hex(random_bytes(4));
        mkdir($directory.'/site', 0o755, true);
        file_put_contents($directory.'/site/index.html', '<h1>Hello</h1>');
        $this->beforeApplicationDestroyed(static fn () => Process::run(['rm', '-rf', $directory]));

        $packed = Process::path($directory)->run(['bash', '-c', 'SITE=site; '.($pack[0] ?? 'false')]);
        $this->assertTrue($packed->successful(), $packed->errorOutput());

        return new UploadedFile($directory.'/site.tar.gz', 'site.tar.gz', 'application/gzip', test: true);
    }

    private function installationOwner(string $email): void
    {
        $user = User::query()->create(['name' => 'First', 'email' => $email, 'password' => 'x']);

        DB::table('role_assignments')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => null,
            'subject_type' => 'user',
            'subject_id' => $user->id,
            'scope_type' => 'installation',
            'scope_id' => null,
            'role' => Role::InstallationOwner->value,
            'source' => 'manual',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** @return list<string> the agent pages, by path from the repository's root */
    private function pages(): array
    {
        $pages = array_map(static fn (string $file): string => 'agents/'.basename($file), glob(base_path('agents/*.md')) ?: []);
        $this->assertGreaterThanOrEqual(5, count($pages));

        return $pages;
    }

    /** @return list<string> every shell block of a page */
    private function blocks(string $markdown): array
    {
        preg_match_all('/^```(?:bash|sh)\n(.*?)^```/ms', $markdown, $blocks);

        return $blocks[1];
    }

    /** @return list<string> a page's headings, as GitHub and the website anchor them */
    private function anchors(string $markdown): array
    {
        preg_match_all('/^#{1,6} (.+)$/m', (string) preg_replace('/^```.*?^```/ms', '', $markdown), $headings);

        return array_map(
            static fn (string $heading): string => str_replace(' ', '-', (string) preg_replace('/[^\w\s-]/u', '', mb_strtolower($heading))),
            $headings[1],
        );
    }

    private function read(string $path): string
    {
        $this->assertFileExists(base_path($path));

        return (string) file_get_contents(base_path($path));
    }
}
