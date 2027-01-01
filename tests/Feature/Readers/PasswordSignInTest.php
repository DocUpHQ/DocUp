<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Readers;

use App\Access\ReaderPolicies;
use App\Artifacts\Publisher;
use App\Auth\OrganisationContext;
use App\Auth\Providers\Bindings;
use App\Auth\Providers\BindingState;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\User;
use App\Readers\PasswordReaders;
use App\Readers\ReaderCookies;
use App\Readers\ReaderSessions;
use App\Readers\SessionRecord;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\AbuseCorpus;
use Tests\Support\ArchiveWriter;
use Tests\TestCase;

/**
 * 🛑 Phase 43's first two exit criteria (RM-25 O-04, RM-51 C-05):
 *
 * > In a browser, an anonymous reader opens a passworded project, gets an
 * > HTML page with a password form, submits it and reads the page; a request
 * > with `Accept: application/json` gets problem+json and no HTML.
 * > After that sign-in, later requests carry no password.
 *
 * 🛑 The password form is one link away, on the dashboard host, and never on
 * the documentation host: §8.14.12 forbids a credential form on a
 * tenant-controlled domain. The 401 page carries the link; the form is
 * `/_/auth/password`. The criterion's wording is amended to say so (§17,
 * Phase 43, 2026-12-12).
 *
 * Driven request by request through the real kernel, across both hosts, with
 * the cookies each response sets carried to the next — the journey a browser
 * makes, with nothing stubbed between the 401 and the page.
 */
final class PasswordSignInTest extends TestCase
{
    use DatabaseTransactions;

    private const string PASSWORD = 'correct horse battery';

    /** What a browser sends on a top-level navigation (§8.12.24's interactive client). */
    private const array BROWSER = [
        'HTTP_ACCEPT' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
        'HTTP_SEC_FETCH_MODE' => 'navigate',
    ];

    private OrganisationContext $context;

    private Organisation $organisation;

    private Project $project;

    private User $operator;

    private string $host;

    private string $bindingId;

    private string $fixtures;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('artifacts');
        Cache::flush();
        $this->withoutVite();

        $this->fixtures = sys_get_temp_dir().'/docup-pwsignin-'.getmypid();

        if (! is_dir($this->fixtures)) {
            mkdir($this->fixtures, 0o755, true);
        }

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $slug = 'pw-'.bin2hex(random_bytes(3));
        $this->host = $slug.'.'.$this->docsApex();

        $this->organisation = Organisation::query()->create([
            'name' => 'Passworded Org '.bin2hex(random_bytes(2)),
            'slug' => 'pworg-'.bin2hex(random_bytes(4)),
        ]);

        $this->context->for($this->organisation->id);

        /*
         * 🛑 Public project and public version, gated by a rule: §8.12.23's
         * case (b), where the existence is public and only the content needs
         * a credential — the one case in which an anonymous reader is
         * challenged rather than told nothing.
         */
        $this->project = Project::query()->create([
            'slug' => $slug,
            'name' => 'The Passworded Manual',
            'visibility' => 'public',
        ]);

        $version = new ProjectVersion;
        $version->forceFill([
            'organisation_id' => $this->organisation->id,
            'project_id' => $this->project->id,
            'slug' => 'latest',
            'kind' => 'channel',
            'language' => 'en',
            'visibility' => 'public',
        ])->save();

        $this->project->forceFill(['default_version_id' => $version->id])->save();

        $this->mount();

        $archive = (new ArchiveWriter)
            ->add('html/index.html', '<!doctype html><html><head></head><body>behind the password</body></html>')
            ->toTarGz($this->fixtures.'/tree.tar.gz');

        app(Publisher::class)->publishUpload($version, $archive);

        $this->operator = User::query()->create([
            'name' => 'Operator',
            'email' => 'op-'.bin2hex(random_bytes(4)).'@example.test',
            'password' => 'x',
        ]);

        $this->context->spanAllOrganisations();

        $bindings = app(Bindings::class);

        $this->bindingId = $bindings->create(
            scopeType: 'project',
            scopeId: $this->project->id,
            type: 'password',
            name: 'The client portal',
            config: ['hint' => 'Ask your account manager.'],
            // The plaintext goes in and only the Argon2id hash is stored (Bindings::secretsFor()).
            secrets: ['password' => self::PASSWORD],
            organisationId: $this->organisation->id,
        );

        $bindings->transition($this->bindingId, BindingState::Verifying);
        $bindings->probe($this->bindingId);
        $bindings->recordTestLogin($this->bindingId, $this->operator->id);
        $bindings->transition($this->bindingId, BindingState::Active);

        $this->context->for($this->organisation->id);

        $policies = app(ReaderPolicies::class);
        $policies->createFor($this->project, allowNetworkOnlyAccess: false);
        $policies->addRule(
            project: $this->project,
            label: 'holders of the password',
            allow: true,
            requirement: ['leaf' => 'binding', 'binding_id' => Uuid::toText($this->bindingId)],
            versionSlugs: ['latest'],
            actorId: $this->operator->id,
        );

        Cache::flush();
        $this->context->forget();
    }

    protected function tearDown(): void
    {
        $this->context->forget();

        foreach ((array) glob($this->fixtures.'/*') as $file) {
            if (is_string($file)) {
                @unlink($file);
            }
        }

        @rmdir($this->fixtures);

        parent::tearDown();
    }

    /** 🛑 Exit criterion 1, first half: the browser gets a page it can act on. */
    public function test_an_anonymous_browser_gets_an_html_401_with_a_way_in(): void
    {
        $page = $this->getExactly("https://{$this->host}/en/latest/", server: self::BROWSER);

        $this->assertSame(401, $page->getStatusCode());
        $this->assertStringStartsWith('text/html', (string) $page->headers->get('Content-Type'));
        $this->assertSame('Bearer realm="docup", scope="docs:read"', $page->headers->get('WWW-Authenticate'));

        $html = (string) $page->getContent();

        $this->assertStringContainsString('lang="en"', $html);
        $this->assertStringContainsString('href="/_/auth/start?return=%2Fen%2Flatest%2F"', $html);

        // 🛑 §8.14.12: the documentation host never presents a credential form.
        $this->assertStringNotContainsString('<form', $html);
        $this->assertStringNotContainsString('type="password"', $html);

        // 🛑 And nothing of the project: the page is DocUp's, not the tenant's.
        $this->assertStringNotContainsString('Passworded Manual', $html);
        $this->assertStringNotContainsString('Passworded Org', $html);

        $this->assertStringContainsString('Accept', (string) $page->headers->get('Vary'));
        $this->assertStringContainsString('no-store', (string) $page->headers->get('Cache-Control'));
    }

    /** 🛑 Exit criterion 1, second half: a program gets problem+json and no HTML. */
    public function test_a_non_interactive_client_gets_problem_json_and_no_html(): void
    {
        $machine = $this->getExactly("https://{$this->host}/en/latest/", server: ['HTTP_ACCEPT' => 'application/json']);
        $browser = $this->getExactly("https://{$this->host}/en/latest/", server: self::BROWSER);

        // §8.12.23: the outcome is the same for both; only the representation differs.
        $this->assertSame($browser->getStatusCode(), $machine->getStatusCode());
        $this->assertSame($browser->headers->get('WWW-Authenticate'), $machine->headers->get('WWW-Authenticate'));

        $this->assertSame((int) AbuseCorpus::expect('reader-019'), $machine->getStatusCode());
        $this->assertSame('application/problem+json', $machine->headers->get('Content-Type'));

        $body = (string) $machine->getContent();
        $this->assertStringNotContainsString('<html', $body);

        $problem = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        $this->assertIsArray($problem);
        $this->assertSame(401, $problem['status'] ?? null);
        $this->assertSame('/_/auth/start?return=%2Fen%2Flatest%2F', $problem['sign_in'] ?? null);

        // §8.12.24: no Sec-Fetch-Mode is a non-interactive client, whatever it accepts.
        $curl = $this->getExactly("https://{$this->host}/en/latest/", server: ['HTTP_ACCEPT' => 'text/html']);
        $this->assertSame('application/problem+json', $curl->headers->get('Content-Type'));
    }

    /**
     * 🛑 Exit criteria 1 and 2 end to end: the link, the form on the
     * dashboard host, the password once, then the page — and every later
     * request carries a session and no password.
     */
    public function test_a_reader_signs_in_once_and_later_requests_carry_no_password(): void
    {
        $cookies = $this->signIn(self::PASSWORD);

        foreach ($cookies as $name => $value) {
            $this->assertStringNotContainsString(self::PASSWORD, $name.'='.$value, '🛑 a cookie must never carry the password');
        }

        $page = $this->getExactly("https://{$this->host}/en/latest/", cookies: $cookies, server: self::BROWSER);

        $this->assertSame(200, $page->getStatusCode(), 'the session must admit the reader with no password on the request');
        $this->assertNull($page->headers->get('WWW-Authenticate'));

        // A second read: still no password anywhere on the request, still admitted.
        $again = $this->getExactly("https://{$this->host}/en/latest/", cookies: array_merge($cookies, self::cookiesOf($page)));
        $this->assertSame(200, $again->getStatusCode());

        // One identity for this sign-in, recording nothing about the reader.
        $identity = DB::table('reader_identities')->where('binding_id', $this->bindingId)->first();
        $this->assertNotNull($identity);
        $this->assertSame(PasswordReaders::LABEL, $identity->display_label);
    }

    /**
     * 🛑 RM-818, §8.12.16: the right password in the address opens nothing.
     * It used to, on every request, which put a shared secret in browser
     * history and every proxy log. It is now answered exactly as a request
     * with no password is, and no session or grant is set.
     */
    public function test_the_password_in_the_address_opens_nothing(): void
    {
        $bare = $this->getExactly("https://{$this->host}/en/latest/", server: self::BROWSER);
        $query = $this->getExactly("https://{$this->host}/en/latest/?docup_password=".rawurlencode(self::PASSWORD), server: self::BROWSER);

        $this->assertNotSame(200, $query->getStatusCode(), '🛑 the password in the address opened the documentation');
        $this->assertSame($bare->getStatusCode(), $query->getStatusCode(), 'the password in the address is answered as no password');
        $this->assertSame($bare->headers->get('WWW-Authenticate'), $query->headers->get('WWW-Authenticate'));
        $this->assertArrayNotHasKey(ReaderCookies::SESSION, self::cookiesOf($query));
        $this->assertSame(0, DB::table('reader_identities')->where('binding_id', $this->bindingId)->count());
    }

    /** 🛑 Two readers do not sign each other out, as one shared identity would. */
    public function test_two_readers_hold_two_sessions(): void
    {
        $first = $this->signIn(self::PASSWORD);
        $second = $this->signIn(self::PASSWORD);

        $this->assertSame(200, $this->getExactly("https://{$this->host}/en/latest/", cookies: $first)->getStatusCode());
        $this->assertSame(200, $this->getExactly("https://{$this->host}/en/latest/", cookies: $second)->getStatusCode());
        $this->assertSame(2, app(PasswordReaders::class)->identitiesFor($this->bindingId));
    }

    /** 🛑 A rotation shuts out the holders of the old password at once. */
    public function test_a_new_password_ends_the_sessions_the_old_one_opened(): void
    {
        $cookies = $this->signIn(self::PASSWORD);
        $this->assertSame(200, $this->getExactly("https://{$this->host}/en/latest/", cookies: $cookies)->getStatusCode());

        $this->context->spanAllOrganisations();
        app(Bindings::class)->setSecrets($this->bindingId, ['password' => 'a new password entirely'], $this->operator->id);
        $this->context->forget();

        $after = $this->getExactly("https://{$this->host}/en/latest/", cookies: $cookies, server: self::BROWSER);

        $this->assertSame((int) AbuseCorpus::expect('reader-020'), $after->getStatusCode(), '🛑 a session opened with the old password must not survive the new one');
        $this->assertDatabaseHas('audit_events', ['action' => 'reader.password.sessions_ended']);
    }

    /**
     * 🛑 §10.8 (RM-430), abuse corpus `reader-024`: the change reaches the next
     * request. The project's methods are cached under its access epoch, and no
     * binding write moved that, so the old password went on opening sessions for
     * five minutes, each good for hours. No cache is cleared here, because
     * nobody clears one for an operator.
     */
    public function test_an_old_password_opens_nothing_once_it_is_replaced(): void
    {
        $this->signIn(self::PASSWORD);
        [, $dashboard] = $this->credentialPage();

        $this->context->spanAllOrganisations();
        app(Bindings::class)->setSecrets($this->bindingId, ['password' => 'a new password entirely'], $this->operator->id);
        $this->context->forget();

        $post = $this->postExactly($this->dashboardUrl('/_/auth/password'), ['password' => self::PASSWORD], $dashboard);
        $this->assertStringNotContainsString('code=', (string) $post->headers->get('Location'), '🛑 the old password still opens a session');

        $page = $this->getExactly("https://{$this->host}/en/latest/", server: self::BROWSER);
        $this->assertSame((int) AbuseCorpus::expect('reader-024'), $page->getStatusCode());
    }

    /** 🛑 The same for a method that is switched off: a reader holding a live grant is refused on the next request. */
    public function test_a_disabled_method_stops_serving_at_once(): void
    {
        $cookies = $this->signIn(self::PASSWORD);
        $page = $this->getExactly("https://{$this->host}/en/latest/", cookies: $cookies);
        $this->assertSame(200, $page->getStatusCode());
        $cookies = array_merge($cookies, self::cookiesOf($page));

        $this->context->spanAllOrganisations();
        app(Bindings::class)->transition($this->bindingId, BindingState::Disabled, $this->operator->id);
        $this->context->forget();

        $this->assertNotSame(200, $this->getExactly("https://{$this->host}/en/latest/", cookies: $cookies, server: self::BROWSER)->getStatusCode());
        $this->assertDatabaseHas('audit_events', ['action' => 'epoch.bumped', 'payload->cause' => 'binding']);
    }

    /**
     * 🛑 RM-484: the session itself reads as anonymous once its sign-in
     * method is disabled, so no rule or level that needs only "signed in"
     * keeps admitting it. The test above passes on its rule naming the
     * binding; this one asks the session directly.
     */
    public function test_a_session_from_a_disabled_method_reads_as_anonymous(): void
    {
        $this->signIn(self::PASSWORD);
        $sessions = app(ReaderSessions::class);
        $row = DB::table('docs_sessions')->where('project_id', $this->project->id)->whereNotNull('reader_identity_id')->sole();
        $record = new SessionRecord(
            id: (string) $row->id,
            organisationId: (string) $row->organisation_id,
            projectId: (string) $row->project_id,
            domainId: (string) $row->domain_id,
            userId: null,
            readerIdentityId: (string) $row->reader_identity_id,
        );
        $this->assertTrue($sessions->contextFor($record, $this->project)->isAuthenticated(), 'the control');

        $this->context->spanAllOrganisations();
        app(Bindings::class)->transition($this->bindingId, BindingState::Disabled, $this->operator->id);
        $this->context->forget();

        $this->assertFalse($sessions->contextFor($record, $this->project)->isAuthenticated());
    }

    /**
     * 🛑 RM-494: a password change ends every session in a fixed number of
     * statements however many readers signed in, and the nightly sweep
     * forgets identities nothing can use again while keeping any a live
     * session holds.
     */
    public function test_password_identities_are_ended_together_and_swept(): void
    {
        $this->signIn(self::PASSWORD);
        $live = DB::table('reader_identities')->where('binding_id', $this->bindingId)->sole();

        $organisationId = (string) $live->organisation_id;
        $old = date('Y-m-d H:i:s.v', time() - 3 * 86_400);
        foreach (range(1, 100) as $n) {
            DB::table('reader_identities')->insert([
                'id' => Uuid::v7(), 'organisation_id' => $organisationId, 'binding_id' => $this->bindingId,
                'subject_hash' => random_bytes(32), 'display_label' => 'Shared password',
                'last_seen_at' => $old, 'created_at' => $old, 'updated_at' => $old,
            ]);
        }

        $statements = 0;
        DB::listen(static function () use (&$statements): void {
            $statements++;
        });
        app(PasswordReaders::class)->endSessions($this->bindingId);
        $this->assertLessThan(20, $statements, 'one statement for every identity is what timed out');
        $this->assertSame(0, DB::table('docs_sessions')->where('reader_identity_id', $live->id)->whereNull('revoked_at')->count());

        $this->signIn(self::PASSWORD);
        DB::table('reader_identities')->where('binding_id', $this->bindingId)->update(['last_seen_at' => $old]);

        $this->assertSame(101, app(PasswordReaders::class)->sweep(), 'every identity with no live session goes');
        $this->assertSame(1, DB::table('reader_identities')->where('binding_id', $this->bindingId)->count(), 'the one with a live session stays');
    }

    /** One sentence for every failure, and the challenge never in the retry URL. */
    public function test_a_wrong_password_returns_to_the_bare_form(): void
    {
        [$form, $dashboard] = $this->credentialPage();

        $post = $this->postExactly($this->dashboardUrl('/_/auth/password'), ['password' => 'wrong'], $dashboard);

        $this->assertSame(302, $post->getStatusCode());
        $this->assertSame($this->dashboardUrl('/_/auth/password'), $post->headers->get('Location'));

        $retry = $this->getExactly($this->dashboardUrl('/_/auth/password'), cookies: array_merge($dashboard, self::cookiesOf($post)));

        $this->assertSame(200, $retry->getStatusCode());
        $this->assertStringContainsString('"failed":true', (string) $retry->getContent());
        $this->assertDatabaseMissing('reader_identities', ['binding_id' => $this->bindingId]);
        $this->assertSame(200, $form->getStatusCode());
    }

    /** 🛑 §8.14.12: the credential page names neither the project nor the organisation. */
    public function test_the_credential_page_carries_no_tenant_branding(): void
    {
        [$form] = $this->credentialPage();

        $html = (string) $form->getContent();

        $this->assertStringContainsString('Auth\/ReaderSignIn', $html);
        $this->assertStringContainsString('"askUsername":false', $html);
        $this->assertStringContainsString('Ask your account manager.', $html, 'the operator\'s hint is shown');
        $this->assertStringNotContainsString('Passworded Manual', $html);
        $this->assertStringNotContainsString('Passworded Org', $html);
        $this->assertStringNotContainsString('The client portal', $html, 'a project-scoped binding\'s label would name the project');
    }

    /** A bare GET confirms nothing about the installation. */
    public function test_a_bare_get_is_not_a_form(): void
    {
        $this->assertSame(404, $this->getExactly($this->dashboardUrl('/_/auth/password'))->getStatusCode());
    }

    /**
     * 🛑 §8.12.23: a value given as a list is read as no value. It is not
     * cast to "Array", which PHP raises as an error and Laravel answers with
     * a 500.
     *
     * Without a domain or a challenge the form has nothing to resolve, so it
     * refuses. A return path given as a list is read as none, as an absent one
     * is, and a password given as a list is a wrong password.
     */
    public function test_a_value_given_as_a_list_is_read_as_none(): void
    {
        $start = $this->getExactly("https://{$this->host}/_/auth/start?return=/en/latest/");
        parse_str((string) parse_url((string) $start->headers->get('Location'), PHP_URL_QUERY), $query);

        foreach (['domain', 'challenge'] as $name) {
            $this->assertSame(
                404,
                $this->getExactly($this->dashboardUrl('/_/auth/password?'.http_build_query([$name => [$query[$name] ?? '']] + $query)))->getStatusCode(),
                "🛑 a {$name} given as a list",
            );
        }

        $form = $this->getExactly($this->dashboardUrl('/_/auth/password?'.http_build_query(['return' => ['/en/latest/']] + $query)));
        $this->assertSame(200, $form->getStatusCode(), '🛑 a return path given as a list');

        $post = TestResponse::fromBaseResponse($this->app->handle(Request::create(
            $this->dashboardUrl('/_/auth/password'),
            'POST',
            ['password' => ['wrong']],
            self::cookiesOf($form),
            [],
            ['REMOTE_ADDR' => '127.0.0.1'],
        )));

        $this->assertSame(302, $post->getStatusCode(), '🛑 a password given as a list');
        $this->assertSame($this->dashboardUrl('/_/auth/password'), $post->headers->get('Location'));
    }

    /**
     * §8.14.12: the form says only what it must. No label, the operator's
     * hint, its own action, no username, and no failure on a first visit;
     * and it carries the shared branding and its own CSRF token for the
     * native post.
     */
    public function test_the_form_carries_its_action_and_hint_and_asks_no_username(): void
    {
        [$form] = $this->credentialPage();

        $form->assertInertia(static fn (AssertableInertia $page): AssertableInertia => $page
            ->component('Auth/ReaderSignIn')
            ->where('label', '')
            ->where('hint', 'Ask your account manager.')
            ->where('action', '/_/auth/password')
            ->where('askUsername', false)
            ->where('failed', false)
            ->where('csrfToken', static fn (mixed $token): bool => is_string($token) && strlen($token) === 40)
            ->has('branding')
            ->has('t')
            ->etc());
    }

    /**
     * 🛑 A reader is not told which protections are off. With an unsafe mode
     * open, the dashboard's pages carry its banner and the reader's sign-in
     * page does not (RM-785, B39-15).
     */
    public function test_the_reader_sign_in_page_carries_no_unsafe_banner(): void
    {
        config(['docup.unsafe.allow_unverified_build_images' => true]);

        [$form] = $this->credentialPage();

        $form->assertInertia(static fn (AssertableInertia $page): AssertableInertia => $page
            ->component('Auth/ReaderSignIn')
            ->where('unsafeBanners', [])
            ->etc());

        $this->get('/login')->assertInertia(static fn (AssertableInertia $page): AssertableInertia => $page
            ->where('unsafeBanners', static fn (mixed $banners): bool => is_iterable($banners) && collect($banners)->isNotEmpty())
            ->etc());
    }

    /**
     * 🛑 A post is checked against a sign-in this browser started. With none
     * it is refused, and a sign-in that succeeded is spent: the same post a
     * second time mints nothing. The redirect that carries the code is
     * private, never stored, and sends no `Referer`.
     */
    public function test_a_post_needs_a_live_pending_sign_in_and_spends_it(): void
    {
        $this->assertSame(404, $this->postExactly($this->dashboardUrl('/_/auth/password'), ['password' => self::PASSWORD], [])->getStatusCode(), '🛑 no pending sign-in');

        [, $dashboard] = $this->credentialPage();
        $post = $this->postExactly($this->dashboardUrl('/_/auth/password'), ['password' => self::PASSWORD], $dashboard);

        $this->assertStringStartsWith("https://{$this->host}/_/auth/callback?code=", (string) $post->headers->get('Location'));
        $this->assertStringContainsString('no-store', (string) $post->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', (string) $post->headers->get('Cache-Control'));
        $this->assertSame('no-referrer', $post->headers->get('Referrer-Policy'));
        $this->assertSame('noindex, nofollow', $post->headers->get('X-Robots-Tag'));

        $again = $this->postExactly($this->dashboardUrl('/_/auth/password'), ['password' => self::PASSWORD], array_merge($dashboard, self::cookiesOf($post)));

        $this->assertSame(404, $again->getStatusCode(), '🛑 a spent sign-in mints nothing');
    }

    /**
     * 🛑 A password is checked only within its bounds. One longer than 1,024
     * bytes is refused before it is hashed, so it is not counted as a guess:
     * after five of them from one address, the right password still works.
     * The five would have held the address, had they been checked.
     */
    public function test_an_over_long_password_is_refused_before_it_counts_as_a_guess(): void
    {
        [, $dashboard] = $this->credentialPage();

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $post = $this->postExactly($this->dashboardUrl('/_/auth/password'), ['password' => str_repeat('p', 1025)], $dashboard);
            $this->assertSame($this->dashboardUrl('/_/auth/password'), $post->headers->get('Location'), "attempt {$attempt}");
        }

        $post = $this->postExactly($this->dashboardUrl('/_/auth/password'), ['password' => self::PASSWORD], $dashboard);

        $this->assertStringStartsWith("https://{$this->host}/_/auth/callback?code=", (string) $post->headers->get('Location'), '🛑 the over-long posts were not guesses');
    }

    /**
     * 🛑 The form and the post each resolve the sign-in from the domain row,
     * and refuse with the same 404 whatever they cannot resolve:
     *
     * - a domain that does not exist, or whose host serves nothing yet;
     * - a path no mount on the domain covers;
     * - a project with no usable password binding, even when another binding
     *   guards it;
     * - a project deleted between the routing snapshot's read and the
     *   page's own, the race the last check closes.
     */
    public function test_a_sign_in_that_does_not_resolve_is_refused(): void
    {
        $unverified = 'unverified-'.bin2hex(random_bytes(3)).'.example';
        $prefixed = 'prefixed-'.bin2hex(random_bytes(3)).'.example';
        $this->domainFor($unverified, '', verified: false);
        $this->domainFor($prefixed, 'manual');
        Cache::flush();

        $form = fn (string $domain, string $return = '/en/latest/'): int => $this->getExactly(
            $this->dashboardUrl('/_/auth/password?'.http_build_query(['domain' => $domain, 'challenge' => str_repeat('a', 43), 'return' => $return])),
        )->getStatusCode();

        $this->assertSame(404, $form(Uuid::toText(Uuid::v7())), '🛑 a domain that does not exist');
        $this->assertSame(404, $form($this->domainIdFor($unverified)), '🛑 a host that serves nothing yet');
        $this->assertSame(404, $form($this->domainIdFor($prefixed), '/elsewhere/'), '🛑 a path no mount covers');
        $this->assertSame(200, $form($this->domainIdFor($prefixed), '/manual/en/latest/'), 'the control');

        $deleted = false;
        DB::connection()->beforeExecuting(function (string $query) use (&$deleted): void {
            if (! $deleted && str_starts_with($query, 'select * from `projects` where `projects`.`id` = ?')) {
                $deleted = true;
                DB::table('projects')->where('id', $this->project->id)->update(['deleted_at' => now()]);
            }
        });

        $this->assertSame(404, $form($this->domainIdFor($this->host)), '🛑 a project deleted in the window');
        $this->assertTrue($deleted, 'the deletion was made in the window');
    }

    /**
     * 🛑 A binding disabled between the form and the post is refused on the
     * post, which is the leg that checks a password against it. Another
     * binding guarding the project does not stand in for it.
     */
    public function test_a_binding_disabled_after_the_form_refuses_the_post(): void
    {
        [, $dashboard] = $this->credentialPage();

        $this->context->spanAllOrganisations();
        $bindings = app(Bindings::class);
        $other = $bindings->create(
            scopeType: 'project',
            scopeId: $this->project->id,
            type: 'ip_allowlist',
            name: 'Office network',
            config: ['ranges' => ['198.51.100.0/24']],
            organisationId: $this->organisation->id,
        );
        DB::table('auth_provider_bindings')->where('id', $other)->update(['state' => BindingState::Active->value]);
        $bindings->transition($this->bindingId, BindingState::Disabled);
        $this->context->forget();
        Cache::flush();

        $post = $this->postExactly($this->dashboardUrl('/_/auth/password'), ['password' => self::PASSWORD], $dashboard);

        $this->assertSame(404, $post->getStatusCode(), '🛑 the disabled binding checked no password');
    }

    /**
     * 🛑 §8.12.10: a handoff is minted only for a domain of the project's own
     * organisation. A host another organisation holds, which mounts this
     * project from before §8.10.20 refused such mounts (RM-249), serves the
     * form and checks the password, and the handoff then refuses it.
     */
    public function test_a_sign_in_through_another_organisations_host_mints_nothing(): void
    {
        $other = Organisation::query()->create([
            'name' => 'Someone Else',
            'slug' => 'else-'.bin2hex(random_bytes(4)),
        ]);
        $host = 'held-'.bin2hex(random_bytes(3)).'.example';
        $this->domainFor($host, '', organisationId: $other->id);
        Cache::flush();

        $form = $this->getExactly($this->dashboardUrl('/_/auth/password?'.http_build_query([
            'domain' => $this->domainIdFor($host),
            'challenge' => str_repeat('a', 43),
            'return' => '/en/latest/',
        ])));
        $this->assertSame(200, $form->getStatusCode(), 'the form is served');

        $post = $this->postExactly($this->dashboardUrl('/_/auth/password'), ['password' => self::PASSWORD], self::cookiesOf($form));

        $this->assertSame(404, $post->getStatusCode(), '🛑 a cross-organisation handoff is refused');
    }

    /**
     * The whole journey; returns the documentation host's cookies.
     *
     * @return array<string, string>
     */
    private function signIn(string $password): array
    {
        $start = $this->getExactly("https://{$this->host}/_/auth/start?return=/en/latest/");
        $state = self::cookiesOf($start)[ReaderCookies::STATE] ?? '';

        $location = (string) $start->headers->get('Location');
        $this->assertStringStartsWith($this->dashboardUrl('/_/auth/password?'), $location, '🛑 the password leg is on the dashboard host');

        $form = $this->getExactly($location);
        $this->assertSame(200, $form->getStatusCode());

        $post = $this->postExactly($this->dashboardUrl('/_/auth/password'), ['password' => $password], self::cookiesOf($form));
        $callback = (string) $post->headers->get('Location');
        $this->assertStringStartsWith("https://{$this->host}/_/auth/callback?code=", $callback);

        // The callback answers with its no-script interstitial (a 200 with a meta refresh), setting the session.
        $landed = $this->getExactly($callback, cookies: [ReaderCookies::STATE => $state]);
        $this->assertSame(200, $landed->getStatusCode());
        $this->assertArrayHasKey(ReaderCookies::SESSION, self::cookiesOf($landed));

        return self::cookiesOf($landed);
    }

    /** @return array{0: TestResponse<Response>, 1: array<string, string>} */
    private function credentialPage(): array
    {
        $start = $this->getExactly("https://{$this->host}/_/auth/start?return=/en/latest/");
        $form = $this->getExactly((string) $start->headers->get('Location'));

        return [$form, self::cookiesOf($form)];
    }

    /**
     * @return non-empty-string
     */
    private function dashboardUrl(string $path): string
    {
        $app = config('docup.origins.app');

        return 'https://'.(is_string($app) ? $app : '').$path;
    }

    /**
     * @param  array<string, string>  $cookies
     * @param  array<string, string>  $server
     * @return TestResponse<Response>
     */
    private function getExactly(string $url, array $cookies = [], array $server = []): TestResponse
    {
        return TestResponse::fromBaseResponse(
            $this->app->handle(Request::create($url, 'GET', [], $cookies, [], $server + ['REMOTE_ADDR' => '127.0.0.1'])),
        );
    }

    /**
     * @param  array<string, string>  $parameters
     * @param  array<string, string>  $cookies
     * @return TestResponse<Response>
     */
    private function postExactly(string $url, array $parameters, array $cookies): TestResponse
    {
        return TestResponse::fromBaseResponse(
            $this->app->handle(Request::create($url, 'POST', $parameters, $cookies, [], ['REMOTE_ADDR' => '127.0.0.1'])),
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
            $value = (string) $cookie->getValue();

            if ($value !== '') {
                $cookies[$cookie->getName()] = $value;
            }
        }

        return $cookies;
    }

    private function mount(): void
    {
        $domainId = Uuid::v7();

        DB::table('domains')->insert([
            'id' => $domainId,
            'organisation_id' => $this->organisation->id,
            'host' => $this->host,
            'kind' => 'default_subdomain',
            'state' => 'active',
            'verified_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('domain_mounts')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'domain_id' => $domainId,
            'project_id' => $this->project->id,
            'path_prefix' => '',
            'mode' => 'canonical',
            'mount_exposure' => 'inherit',
            'position' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * A custom domain for this project at the given prefix: verified unless
     * told otherwise. The domain row is this organisation's unless another is
     * named; the mount is always the project's own.
     */
    private function domainFor(string $host, string $prefix, bool $verified = true, ?string $organisationId = null): void
    {
        $domainId = Uuid::v7();
        DB::table('domains')->insert([
            'id' => $domainId,
            'organisation_id' => $organisationId ?? $this->organisation->id,
            'host' => $host,
            'kind' => 'custom',
            'state' => $verified ? 'active' : 'pending',
            'verified_at' => $verified ? now() : null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('domain_mounts')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'domain_id' => $domainId,
            'project_id' => $this->project->id,
            'path_prefix' => $prefix,
            'mode' => 'serve',
            'mount_exposure' => 'inherit',
            'position' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** The domain row's id for a host, as text. */
    private function domainIdFor(string $host): string
    {
        return Uuid::toText((string) DB::table('domains')->where('host', $host)->value('id'));
    }

    private function docsApex(): string
    {
        $apex = config('docup.origins.docs');

        return is_string($apex) && $apex !== '' ? $apex : 'docup-docs.test';
    }
}
