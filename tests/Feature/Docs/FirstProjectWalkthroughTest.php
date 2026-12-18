<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Docs;

use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Models\User;
use App\Serving\ArtifactHandoff;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * 🛑 The operator guide's "Your first project" page, run as written (RM-271, RM-23).
 *
 * The review found the README's install promise ended at an empty dashboard:
 * no page walked from an installation to a published project, and
 * `FirstRunTest` asserted strings. This test reads the page's own `bash`
 * blocks and executes every line, in order: the Artisan commands through the
 * console kernel, each `curl` through the HTTP kernel with its method, path,
 * headers and body as the page spells them, and the archive line through a
 * real shell. Variables are carried the way the page carries them, through
 * `VAR=$(… | jq -r <path>)`. Then it reads the URL the page tells the reader
 * to open.
 *
 * So the page cannot describe a capability, a body field or an order the
 * application does not accept. Only three things are substituted: the e-mail,
 * the organisation slug and the project slug (to fresh values, so the walk
 * cannot collide with another test's rows), and the two shipped hostnames
 * (to the ones this environment serves).
 *
 * 🛑 What it does not prove is that bytes arrive. As in
 * `ExitCriterionWalkTest`, the application hands the edge a header and there
 * is no edge in a test process.
 */
final class FirstProjectWalkthroughTest extends TestCase
{
    use DatabaseTransactions;

    private const string PAGE = 'docs/operator/docs/first-project.md';

    private string $workdir;

    /** @var array<string, string> */
    private array $variables = [];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('artifacts');
        Cache::flush();

        $this->workdir = sys_get_temp_dir().'/docup-first-project-'.getmypid().'-'.bin2hex(random_bytes(3));
        mkdir($this->workdir, 0o755, true);
    }

    protected function tearDown(): void
    {
        Process::path(sys_get_temp_dir())->run(['rm', '-rf', $this->workdir]);
        app(OrganisationContext::class)->forget();

        parent::tearDown();
    }

    #[Test]
    public function every_command_on_the_page_runs_and_the_page_it_names_is_served(): void
    {
        $suffix = bin2hex(random_bytes(3));
        $email = 'first-'.$suffix.'@example.test';
        $substitutions = [
            'you@example.com' => $email,
            ' acme ' => ' acme'.$suffix.' ',
            '"handbook"' => '"handbook'.$suffix.'"',
            'http://handbook.docup-docs.localhost:8080' => 'http://handbook'.$suffix.'.'.$this->docsApex(),
            'http://docup.localhost:8080' => '',
        ];

        $this->installationOwner($email);

        $page = (string) file_get_contents(base_path(self::PAGE));
        $ran = ['artisan' => 0, 'curl' => 0, 'shell' => 0];

        foreach ($this->bashLines($page) as $line) {
            $line = strtr($line, $substitutions);
            $kind = $this->runLine($line);
            $ran[$kind]++;
        }

        // A parser that silently skipped a step would pass everything below
        // on a page that no longer works, so the count is asserted exactly.
        $this->assertSame(['artisan' => 2, 'curl' => 5, 'shell' => 1], $ran);
        $this->assertSame(['TOKEN', 'PROJECT', 'VERSION'], array_keys($this->variables));

        preg_match('#Open <(http://[^>]+)>#', $page, $open);
        $url = strtr($open[1] ?? '', $substitutions);
        $this->assertStringEndsWith('/en/latest/', $url);

        $served = TestResponse::fromBaseResponse($this->app->handle(Request::create($url, 'GET')));

        $served->assertOk();
        $accel = (string) $served->headers->get('X-Accel-Redirect');
        $this->assertStringStartsWith(ArtifactHandoff::INTERNAL_PREFIX.'/builds/', $accel);
        $this->assertStringEndsWith('/html/index.html', $accel);

        // RM-317: the project's own address leads to the version, because the
        // page made it the default. Before, an upload-only project's `/` was a 404.
        $root = substr($url, 0, -strlen('en/latest/'));
        $landing = TestResponse::fromBaseResponse($this->app->handle(Request::create($root, 'GET')));
        $this->assertContains($landing->getStatusCode(), [301, 302, 307, 308], 'the project address does not redirect');
        $this->assertStringEndsWith('/en/latest/', (string) $landing->headers->get('Location'));
    }

    /**
     * The section the walk cannot run, because it ends in a webhook: every
     * `POST` it names exists, and the capabilities it names, with the walk's
     * token, are every one those routes demand.
     */
    #[Test]
    public function the_repository_section_names_real_routes_and_enough_capabilities(): void
    {
        $page = (string) file_get_contents(base_path(self::PAGE));
        $section = substr($page, (int) strpos($page, '## Then: building from a repository'));

        preg_match_all('/--capability=([a-z.]+)/', $page, $walk);
        preg_match('/the token also needs (.*?)\. Then:/s', $section, $also);
        preg_match_all('/`([a-z]+\.[a-z.]+)`/', $also[1] ?? '', $extra);
        $granted = [...$walk[1], ...$extra[1]];
        $this->assertCount(6, $granted);

        preg_match_all('#`POST (/api/v3/[a-z0-9_/{}.-]+)`#', $section, $named);
        $this->assertCount(5, $named[1]);

        foreach ($named[1] as $path) {
            $route = null;

            foreach (Route::getRoutes()->getRoutes() as $candidate) {
                if ('/'.$candidate->uri() === $path && in_array('POST', $candidate->methods(), true)) {
                    $route = $candidate;
                }
            }

            $this->assertNotNull($route, 'no POST '.$path);

            foreach ($route->gatherMiddleware() as $middleware) {
                if (is_string($middleware) && str_starts_with($middleware, 'token.can:')) {
                    $this->assertContains(substr($middleware, strlen('token.can:')), $granted, 'POST '.$path.' needs it');
                }
            }
        }
    }

    /**
     * Run one line of the page, and record what it assigned.
     *
     * @return 'artisan'|'curl'|'shell'
     */
    private function runLine(string $line): string
    {
        $assign = null;
        $jq = null;

        if (preg_match('/^([A-Z]+)=\$\((.*) \| jq -r (\.[a-z.]+)\)$/', $line, $m) === 1) {
            [, $assign, $line, $jq] = $m;
        }

        $line = preg_replace_callback('/\$([A-Z]+)/', fn (array $v): string => $this->variables[$v[1]] ?? $this->fail('$'.$v[1].' used before the page assigned it'), $line) ?? $line;
        $words = $this->shellWords($line);

        if (array_slice($words, 0, 6) === ['docker', 'compose', 'exec', '-T', 'app', 'php'] && ($words[6] ?? null) === 'artisan') {
            $exit = Artisan::call(implode(' ', array_map(self::quote(...), array_slice($words, 7))));
            $output = Artisan::output();
            $this->assertSame(0, $exit, $line."\n".$output);
            $this->capture($assign, $jq, $output);

            return 'artisan';
        }

        if (($words[0] ?? null) === 'curl') {
            $response = $this->curl(array_slice($words, 1));
            // The token is a throwaway in a rolled-back transaction, but a log is still no place for one.
            $this->assertLessThan(300, $response->getStatusCode(), strtr($line, [$this->variables['TOKEN'] ?? "\0" => '$TOKEN'])."\n".$response->getContent());
            $this->capture($assign, $jq, (string) $response->getContent());

            return 'curl';
        }

        $this->assertNull($assign, 'only artisan and curl lines assign');
        $result = Process::path($this->workdir)->run(['sh', '-c', $line]);
        $this->assertTrue($result->successful(), $line."\n".$result->errorOutput());

        return 'shell';
    }

    /**
     * `curl -s -X METHOD URL -H … -d '…'` or `-F name=@file`, through the HTTP kernel.
     *
     * @param  list<string>  $args
     * @return TestResponse<Response>
     */
    private function curl(array $args): TestResponse
    {
        $method = 'GET';
        $url = '';
        $headers = [];
        $body = null;
        $files = [];

        for ($i = 0; $i < count($args); $i++) {
            $arg = $args[$i];

            match ($arg) {
                '-s' => null,
                '-X' => $method = $args[++$i],
                '-H' => (static function (string $header) use (&$headers): void {
                    [$name, $value] = array_map(trim(...), explode(':', $header, 2));
                    $headers[$name] = $value;
                })($args[++$i]),
                '-d' => $body = $args[++$i],
                '-F' => (function (string $field) use (&$files): void {
                    [$name, $file] = explode('=@', $field, 2);
                    $files[$name] = new UploadedFile($this->workdir.'/'.$file, $file, 'application/gzip', test: true);
                })($args[++$i]),
                default => $url === '' && str_starts_with($arg, '/') ? $url = $arg : $this->fail('the page uses a curl argument this test does not know: '.$arg),
            };
        }

        $server = [];

        foreach ($headers as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }

        if (isset($headers['Content-Type'])) {
            $server['CONTENT_TYPE'] = $headers['Content-Type'];
        }

        return $this->call($method, $url, [], [], $files, $server, $body);
    }

    private function capture(?string $assign, ?string $jq, string $output): void
    {
        if ($assign === null || $jq === null) {
            return;
        }

        $value = json_decode(trim($output), true);

        foreach (explode('.', ltrim($jq, '.')) as $key) {
            $value = is_array($value) ? ($value[$key] ?? null) : null;
        }

        $this->assertIsString($value, $assign.' got nothing at '.$jq.' from: '.$output);
        $this->variables[$assign] = $value;
    }

    /** @return list<string> every line of every fenced `bash` block, in page order */
    private function bashLines(string $markdown): array
    {
        preg_match_all('/^```bash\n(.*?)^```/ms', $markdown, $blocks);

        return array_values(array_filter(
            array_map(trim(...), explode("\n", implode("\n", $blocks[1]))),
            static fn (string $line): bool => $line !== '',
        ));
    }

    /**
     * POSIX word splitting for the two quoting forms the page uses.
     *
     * @return list<string>
     */
    private function shellWords(string $line): array
    {
        preg_match_all('/\'([^\']*)\'|"((?:[^"\\\\]|\\\\.)*)"|(\S+)/', $line, $parts, PREG_SET_ORDER);

        return array_map(static fn (array $p): string => ($p[3] ?? '') !== '' ? $p[3] : (($p[2] ?? '') !== '' ? stripcslashes($p[2]) : ($p[1] ?? '')), $parts);
    }

    private static function quote(string $word): string
    {
        return preg_match('/^[A-Za-z0-9_.@:=\/-]+$/', $word) === 1 ? $word : '"'.addcslashes($word, '"\\').'"';
    }

    /** §12.2's installation owner, which is what `docup:install` makes the first administrator. */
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

    private function docsApex(): string
    {
        $apex = config('docup.origins.docs');

        return is_string($apex) && $apex !== '' ? $apex : 'docup-docs.test';
    }
}
