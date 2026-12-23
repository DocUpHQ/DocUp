<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Readers;

use App\Access\BreakGlass;
use App\Access\ReaderGate;
use App\Access\ReaderPolicies;
use App\Artifacts\Publisher;
use App\Auth\AccessLevel;
use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Auth\SessionStamps;
use App\Models\BreakGlassGrant;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\User;
use App\Readers\Grants\Grant;
use App\Readers\Grants\GrantVerifier;
use App\Readers\ReaderCookies;
use App\Readers\ReaderSessions;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\AbuseCorpus;
use Tests\Support\ArchiveWriter;
use Tests\Support\SeedsKnowledge;
use Tests\TestCase;

/**
 * 🛑 §12.3: what a rule confers on one page stays with that page (RM-425).
 *
 * `restricted` means "only a reader satisfying an explicit allow rule naming
 * this component or version". The first read under such a rule sets a grant,
 * and a browser presents that grant on every later page of the project. So
 * these tests read twice, with the cookies the first response set, because a
 * test that sends only the session cookie never takes the path a browser does.
 */
final class GrantLevelTest extends TestCase
{
    use DatabaseTransactions;
    use SeedsKnowledge;

    private OrganisationContext $context;

    private Organisation $organisation;

    private Project $project;

    private string $host;

    private string $domainId;

    private string $fixtures;

    /** @var array<string, ProjectVersion> by slug */
    private array $versions = [];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('artifacts');
        Cache::flush();

        $this->fixtures = sys_get_temp_dir().'/docup-grantlevel-'.getmypid();

        if (! is_dir($this->fixtures)) {
            mkdir($this->fixtures, 0o755, true);
        }

        $nonce = bin2hex(random_bytes(4));
        $this->host = 'docs-'.$nonce.'.example';

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();
        $this->organisation = Organisation::query()->create(['name' => 'Levels', 'slug' => 'levels-'.$nonce]);
        $this->context->for($this->organisation->id);

        $this->project = Project::query()->create([
            'slug' => 'levels-'.$nonce,
            'name' => 'Levels',
            'visibility' => 'public',
        ]);

        $latest = $this->publish('latest', AccessLevel::Public);
        $this->project->forceFill(['default_version_id' => $latest->id])->save();

        $this->publish('named', AccessLevel::Restricted);
        $this->publish('unnamed', AccessLevel::Restricted);
        $this->publish('team', AccessLevel::Members);

        $this->serveAt($this->host);
    }

    protected function tearDown(): void
    {
        $this->context->forget();

        foreach (glob($this->fixtures.'/*') ?: [] as $file) {
            @unlink($file);
        }

        @rmdir($this->fixtures);

        parent::tearDown();
    }

    /**
     * The two wildcard rules an operator writes after the specific one: any
     * signed-in reader, and "let the levels decide".
     *
     * @return array<string, array{0: array<string, string>}>
     */
    public static function wildcardRequirements(): array
    {
        return [
            'any signed-in reader' => [['leaf' => 'binding']],
            'everyone, so the levels decide' => [['leaf' => 'public']],
        ];
    }

    /**
     * 🛑 Abuse corpus `authz-034`: one page a rule names does not open the
     * versions no rule names.
     *
     * @param  array<string, string>  $wildcard
     */
    #[DataProvider('wildcardRequirements')]
    public function test_a_grant_from_a_named_version_opens_no_other_version(array $wildcard): void
    {
        $this->policy(['versionSlugs' => ['named']], $wildcard);

        $this->assertTheGrantOpensNothingElse('/en/named/');
    }

    /**
     * 🛑 The same through a page's Markdown (§8.24.16), which sets the same
     * grant and is decided from it: neither that page's Markdown nor its HTML
     * opens another version, in either form.
     *
     * @param  array<string, string>  $wildcard
     */
    #[DataProvider('wildcardRequirements')]
    public function test_a_grant_from_a_named_versions_markdown_opens_no_other_version(array $wildcard): void
    {
        foreach (['named', 'unnamed', 'team'] as $slug) {
            $this->seedKnowledge($this->versions[$slug], 'index.html', "# {$slug}");
        }

        $this->policy(['versionSlugs' => ['named']], $wildcard);

        $this->assertTheGrantOpensNothingElse('/_/md/en/named/');
    }

    /**
     * 🛑 The same by a path: a partner's pages inside a public version do not
     * open the team's version or a draft.
     *
     * @param  array<string, string>  $wildcard
     */
    #[DataProvider('wildcardRequirements')]
    public function test_a_grant_from_a_named_path_opens_no_other_version(array $wildcard): void
    {
        $this->policy(['pathPatterns' => ['/partners']], $wildcard);

        $this->assertTheGrantOpensNothingElse('/en/latest/partners/');
    }

    /**
     * 🛑 §8.12.20 (RM-425, RM-428): a break-glass read sets no grant, so every
     * read in the window is recorded as one, and closing the window ends it.
     *
     * With a grant, the owner's second request was decided without the window.
     */
    public function test_a_break_glass_read_sets_no_grant_and_ends_with_its_window(): void
    {
        $owner = $this->user(Role::InstallationOwner);
        $cookies = [ReaderCookies::SESSION => $this->sessionFor($owner)];

        $this->get404('/en/unnamed/', $cookies, 'an owner is refused with no window open');

        $window = new BreakGlassGrant;
        $window->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'project_id' => $this->project->id,
            'user_id' => $owner->id,
            'reason' => 'the on-call page needs checking',
            'opened_at' => now(),
            'expires_at' => now()->addMinutes(BreakGlass::WINDOW_MINUTES),
        ])->save();

        foreach (['first', 'second'] as $read) {
            $response = $this->visit('/en/unnamed/', $cookies);

            $response->assertOk();
            $response->assertHeader(ReaderGate::DECISION_HEADER, 'allow:break_glass');

            $set = self::cookiesOf($response);
            $this->assertArrayNotHasKey(ReaderCookies::GRANT, $set, "🛑 the {$read} override set a grant");

            $cookies = array_merge($cookies, $set);
        }

        app(BreakGlass::class)->close($window, $owner);

        $this->get404('/en/unnamed/', $cookies, '🛑 the override outlived its window');
    }

    /**
     * 🛑 The window reaches an owner who was already reading (RM-428): opening
     * one refuses the grant in their browser, and closing it takes effect on
     * the next request whatever they hold.
     */
    public function test_opening_and_closing_a_window_refuses_the_grants_already_out(): void
    {
        $this->policy(['versionSlugs' => ['named']], ['leaf' => 'public']);

        $owner = $this->user(Role::InstallationOwner);
        $owner->forceFill(['two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now()])->save();
        session([SessionStamps::SECOND_FACTOR_AT => time(), SessionStamps::CONFIRMED_AT => time()]);

        $cookies = [ReaderCookies::SESSION => $this->sessionFor($owner)];
        $cookies = array_merge($cookies, self::cookiesOf($this->visit('/en/named/', $cookies)));
        $this->assertArrayHasKey(ReaderCookies::GRANT, $cookies, 'the owner is reading on a grant, or this test proves nothing');
        $this->get404('/en/unnamed/', $cookies, 'no window is open');

        $window = app(BreakGlass::class)->open($owner, $this->project, 'the on-call runbook is needed for tonight\'s outage');

        $inside = $this->visit('/en/unnamed/', $cookies);
        $inside->assertOk();
        $inside->assertHeader(ReaderGate::DECISION_HEADER, 'allow:break_glass;rule=2');

        app(BreakGlass::class)->close($window, $owner);

        $this->get404('/en/unnamed/', $cookies, '🛑 the override outlived its window');
        $this->visit('/en/named/', $cookies)->assertOk();
    }

    /**
     * 🛑 A grant remembers that the reader signed in, not what let them into
     * the first page (RM-429). An open page came first here, and the page that
     * asks for a sign-in was then refused for the life of the grant.
     */
    public function test_a_grant_from_an_open_page_still_knows_the_reader_signed_in(): void
    {
        $this->policy(['pathPatterns' => ['/partners']], ['leaf' => 'public']);

        $cookies = [ReaderCookies::SESSION => $this->sessionFor($this->user())];
        $open = $this->visit('/en/latest/', $cookies);
        $open->assertOk();
        $cookies = array_merge($cookies, self::cookiesOf($open));
        $this->assertArrayHasKey(ReaderCookies::GRANT, $cookies, 'the open page set a grant, or this test proves nothing');

        $this->visit('/en/latest/partners/', $cookies)->assertOk();
    }

    /**
     * 🛑 §9.3.2 (RM-436), abuse corpus `cache_deception-007`: no response a shared cache
     * may keep carries a grant, on the 200 or the 304.
     *
     * RFC 9111 §7.3 lets a cache store a response with its `Set-Cookie`. One
     * that does would hand this reader's grant to everybody after them.
     */
    public function test_a_page_a_shared_cache_may_keep_sets_no_grant(): void
    {
        $this->seedKnowledge($this->versions['latest'], 'index.html', '# latest');
        $cookies = [ReaderCookies::SESSION => $this->sessionFor($this->user(Role::InstallationOwner))];

        foreach (['/en/latest/', '/_/md/en/latest/'] as $path) {
            $read = $this->visit($path, $cookies);
            $read->assertOk();

            $again = TestResponse::fromBaseResponse($this->app->handle(Request::create(
                "https://{$this->host}{$path}",
                'GET',
                [],
                $cookies,
                [],
                ['HTTP_IF_NONE_MATCH' => (string) $read->headers->get('ETag')],
            )));
            $this->assertSame(304, $again->getStatusCode(), $path);

            foreach (['200' => $read, '304' => $again] as $status => $response) {
                $this->assertStringContainsString('public', (string) $response->headers->get('CDN-Cache-Control'), "{$path} {$status} is publicly cacheable, or this test proves nothing");
                $this->assertSame(AbuseCorpus::expect('cache_deception-007'), implode(',', array_keys(self::cookiesOf($response))) ?: 'no cookie', "🛑 {$path} {$status} set a cookie a shared cache would replay");
            }
        }

        /* A page that is not public still sets one, so the reader is not slower where it matters. */
        $this->assertArrayHasKey(ReaderCookies::GRANT, self::cookiesOf($this->visit('/en/team/', $cookies)));
    }

    /** Read a page a rule names, then ask for what no rule names. */
    private function assertTheGrantOpensNothingElse(string $namedPage): void
    {
        $cookies = [ReaderCookies::SESSION => $this->sessionFor($this->user())];

        /* What the session alone is told, before any grant exists. */
        $this->get404('/en/unnamed/', $cookies, 'the session alone');
        $this->get404('/en/team/', $cookies, 'the session alone');

        $read = $this->visit($namedPage, $cookies);
        $read->assertOk();

        $set = self::cookiesOf($read);
        $this->assertArrayHasKey(ReaderCookies::GRANT, $set, 'the read set a grant, or this test proves nothing');
        $cookies = array_merge($cookies, $set);

        foreach (['', '/_/md'] as $form) {
            $this->get404($form.'/en/unnamed/', $cookies, '🛑 the grant opened a restricted version no rule names');
            $this->get404($form.'/en/team/', $cookies, '🛑 the grant opened a members version to a reader with no role');
        }

        $project = Project::query()->findOrFail($this->project->id);
        $grant = app(GrantVerifier::class)->grantFor($set[ReaderCookies::GRANT], $this->domainId, self::epochOf($project));

        $this->assertNotNull($grant, 'the grant is usable, so the next requests are decided from it');
        $this->assertSame(AccessLevel::Authenticated, $grant->level, "🛑 the grant carries the reader's own level");

        /* Nothing legitimate is lost: the rule is met again, from the grant. */
        $again = $this->visit($namedPage, $cookies);
        $again->assertOk();
        $this->assertArrayNotHasKey(ReaderCookies::GRANT, self::cookiesOf($again), 'decided from the grant it already had');
    }

    /** @param  array<string, string>  $cookies */
    private function get404(string $path, array $cookies, string $why): void
    {
        $this->assertSame(
            (int) AbuseCorpus::expect('authz-034'),
            $this->visit($path, $cookies)->getStatusCode(),
            "{$why}: {$path}",
        );
    }

    /**
     * @param  array<string, string>  $cookies
     * @return TestResponse<Response>
     */
    private function visit(string $path, array $cookies): TestResponse
    {
        return TestResponse::fromBaseResponse(
            $this->app->handle(Request::create("https://{$this->host}{$path}", 'GET', [], $cookies)),
        );
    }

    /**
     * @param  TestResponse<Response>  $response
     * @return array<string, string>
     */
    private static function cookiesOf(TestResponse $response): array
    {
        $cookies = [];

        foreach ($response->baseResponse->headers->getCookies() as $cookie) {
            if ((string) $cookie->getValue() !== '') {
                $cookies[$cookie->getName()] = (string) $cookie->getValue();
            }
        }

        return $cookies;
    }

    /**
     * One rule that names something, then one that names nothing.
     *
     * @param  array{versionSlugs?: list<string>, pathPatterns?: list<string>}  $selector
     * @param  array<string, string>  $wildcard
     */
    private function policy(array $selector, array $wildcard): void
    {
        $policies = app(ReaderPolicies::class);
        $policies->createFor($this->project);

        $policies->addRule(
            $this->project,
            label: 'signed-in readers, here',
            allow: true,
            requirement: ['leaf' => 'binding'],
            versionSlugs: $selector['versionSlugs'] ?? [],
            pathPatterns: $selector['pathPatterns'] ?? [],
        );

        $policies->addRule($this->project, label: 'everything else', allow: true, requirement: $wildcard);
    }

    private function user(?Role $role = null): User
    {
        $user = User::query()->create([
            'name' => 'Reader',
            'email' => 'reader-'.bin2hex(random_bytes(5)).'@example.test',
            'password' => 'x',
        ]);

        if ($role !== null) {
            DB::table('role_assignments')->insert([
                'id' => Uuid::v7(),
                'organisation_id' => null,
                'subject_type' => 'user',
                'subject_id' => $user->id,
                'scope_type' => 'installation',
                'scope_id' => null,
                'role' => $role->value,
                'source' => 'manual',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return $user;
    }

    /** A session minted last, because every policy write moves the epochs it is stamped with. */
    private function sessionFor(User $user): string
    {
        $project = Project::query()->findOrFail($this->project->id);

        return app(ReaderSessions::class)->establish(
            project: $project,
            domainId: $this->domainId,
            subject: $user,
            combinedEpoch: self::epochOf($project),
        )['handle'];
    }

    private static function epochOf(Project $project): int
    {
        return Grant::combinedEpoch(
            (int) $project->authz_epoch,
            (int) $project->identity_epoch,
            (int) $project->permission_epoch,
        );
    }

    private function publish(string $slug, AccessLevel $visibility): ProjectVersion
    {
        $version = new ProjectVersion;
        $version->forceFill([
            'organisation_id' => $this->organisation->id,
            'project_id' => $this->project->id,
            'slug' => $slug,
            'kind' => 'channel',
            'language' => 'en',
            'visibility' => $visibility->value,
        ])->save();

        $page = "<!doctype html><html><head></head><body>{$slug}</body></html>\n";

        app(Publisher::class)->publishUpload($version, (new ArchiveWriter)
            ->add('html/index.html', $page)
            ->add('html/partners/index.html', $page)
            ->toTarGz($this->fixtures.'/'.$slug.'.tar.gz'));

        return $this->versions[$slug] = $version;
    }

    private function serveAt(string $host): void
    {
        $this->domainId = Uuid::v7();

        DB::table('domains')->insert([
            'id' => $this->domainId,
            'organisation_id' => $this->organisation->id,
            'host' => $host,
            'kind' => 'custom',
            'state' => 'active',
            'verified_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('domain_mounts')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'domain_id' => $this->domainId,
            'project_id' => $this->project->id,
            'path_prefix' => '',
            'mode' => 'serve',
            'mount_exposure' => 'inherit',
            'position' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
