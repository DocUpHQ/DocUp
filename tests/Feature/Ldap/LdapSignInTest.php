<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Ldap;

use App\Artifacts\Publisher;
use App\Auth\OrganisationContext;
use App\Auth\Providers\Bindings;
use App\Auth\Providers\Ldap\LdapConnection;
use App\Auth\Providers\Ldap\LdapRejection;
use App\Auth\Providers\Ldap\ReaderDirectory;
use App\Http\Controllers\Readers\LdapSignInController;
use App\Http\Controllers\Readers\SamlAcsController;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Support\Uuid;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\ArchiveWriter;
use Tests\Support\RefusingDirectory;
use Tests\TestCase;

/**
 * §8.12.16's credential page, and what it refuses to tell anybody.
 *
 * 🛑 **No directory is needed for any of this**, which is the point. Every
 * assertion here is about the endpoint rather than about LDAP: what it serves,
 * to whom, on what evidence, and what a failure looks like.
 * {@see LdapDirectoryTest} drives the other half against a real directory.
 *
 * ## 🛑 The question this file exists to answer
 *
 * A credential form is a page that takes a password, on the dashboard origin,
 * reachable without a session. So the interesting assertions are all
 * negative:
 *
 * - it does not render for somebody who has not come from a documentation
 *   origin, because a form that rendered for anybody would confirm that this
 *   installation has LDAP configured at all;
 * - it does not render for a project with no `ldap` binding, for the same
 *   reason one rung down;
 * - it carries **no project or organisation branding** (§8.14.12), so a
 *   tenant-controlled domain can never be the thing that looks like it
 *   collected the password;
 * - it carries no handoff challenge in its own URL;
 * - and the POST is CSRF-protected, unlike the SAML ACS beside it, because
 *   this form is served by DocUp to the origin it posts back to.
 *
 * It drives {@see LdapSignInController} through its routes and names it here,
 * so a change to the controller runs this file in §9.4's mutation gate.
 */
final class LdapSignInTest extends TestCase
{
    use DatabaseTransactions;

    /** 43 base64url characters, the shape `reader_handoff_codes` stores. */
    private const string CHALLENGE = 'Cq8rTQ8h-0VYjJm3tZ9xN2pL7wKdG5sRfBvHcUyAeI4';

    private OrganisationContext $context;

    private Organisation $organisation;

    private Project $project;

    private ProjectVersion $version;

    private string $domainId;

    private string $host;

    private string $fixtures;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('artifacts');
        Cache::flush();

        /*
         * 🛑 No Vite manifest, because these tests are about the CONTROLLER
         * and not the asset pipeline.
         *
         * Rendering a real Inertia page reaches `@vite` in the root view,
         * which throws `ViteManifestNotFoundException` wherever
         * `public/build/manifest.json` has not been built. The `baseline
         * gate` job builds the front end and these passed there; the
         * `LDAP against a real OpenLDAP` job does not, and should not --
         * an integration job for a directory has no business depending on
         * the asset build. Found by CI, which is the only place the two
         * jobs differ.
         *
         * 🛑 And the branding assertion is undiminished:
         * {@see self::test_the_form_carries_no_project_or_organisation_branding()}
         * reads the whole response body, which still carries the page
         * payload Inertia serialises into `data-page`. What goes missing is
         * a script tag.
         */
        $this->withoutVite();

        $this->fixtures = sys_get_temp_dir().'/docup-ldapui-'.getmypid();

        if (! is_dir($this->fixtures)) {
            mkdir($this->fixtures, 0o755, true);
        }

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $slug = 'ldapui-'.bin2hex(random_bytes(3));
        $this->host = $slug.'.'.$this->docsApex();

        $this->organisation = Organisation::query()->create([
            'name' => 'Directory Co',
            'slug' => 'dir-'.bin2hex(random_bytes(4)),
        ]);

        $this->context->for($this->organisation->id);

        $this->project = Project::query()->create([
            'slug' => $slug,
            'name' => 'Guarded',
            'visibility' => 'members',
        ]);

        $this->version = new ProjectVersion;
        $this->version->forceFill([
            'organisation_id' => $this->organisation->id,
            'project_id' => $this->project->id,
            'slug' => 'latest',
            'kind' => 'channel',
            'language' => 'en',
            'visibility' => 'members',
        ])->save();

        $this->project->forceFill(['default_version_id' => $this->version->id])->save();

        $this->mountTheProject($slug);

        /*
         * 🛑 A PUBLISHED revision, because the routing snapshot is not
         * servable without one -- and the controller resolves the project
         * through `$snapshot->matchFor($returnPath)` exactly as §8.9.4
         * requires. Without this the positive case is a 404 and every negative
         * case passes for the wrong reason, which is how this file first ran.
         */
        $this->publish();
    }

    protected function tearDown(): void
    {
        $this->context->forget();

        if (is_dir($this->fixtures)) {
            foreach ((array) glob($this->fixtures.'/*') as $file) {
                if (is_string($file)) {
                    @unlink($file);
                }
            }

            @rmdir($this->fixtures);
        }

        parent::tearDown();
    }

    // ------------------------------------------------------- the ordinary case

    /**
     * 🛑 The positive case first, because every refusal below is only
     * meaningful if the page renders at all.
     */
    public function test_the_form_renders_for_a_reader_arriving_from_a_guarded_project(): void
    {
        $this->bindAnLdapProvider();

        $this->get($this->startUrl())
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Auth/ReaderSignIn')
                ->where('label', 'Corporate directory'));
    }

    /**
     * 🛑 §8.14.12: "Pages that accept credentials MUST carry **no project or
     * organisation branding**."
     *
     * Asserted over the whole response rather than over the props, because the
     * requirement is about what reaches the reader's browser — a project name
     * in a shared Inertia prop, a page title or a layout would all satisfy a
     * props-only check and violate the requirement.
     *
     * `CredentialBrandingRefusalTest` holds this rule for the login page and
     * the reader credential page (§17's "the credential-page branding
     * refusal"); this test holds it for the LDAP form.
     */
    public function test_the_form_carries_no_project_or_organisation_branding(): void
    {
        $this->bindAnLdapProvider();

        $body = $this->get($this->startUrl())->assertOk()->getContent();

        $this->assertIsString($body);
        $this->assertStringNotContainsString($this->project->name, $body, 'the project name reached a credential page');
        $this->assertStringNotContainsString((string) $this->project->slug, $body, 'the project slug reached a credential page');
        $this->assertStringNotContainsString($this->organisation->name, $body, 'the organisation name reached a credential page');
        $this->assertStringNotContainsString($this->host, $body, 'the documentation host reached a credential page');
    }

    // ------------------------------------------------------------- the refusals

    /**
     * 🛑 A bare GET is a 404, not an empty form.
     *
     * A form that rendered for anybody would confirm that this installation
     * has an `ldap` binding, which is a fact about the operator's internal
     * network. §8.9.4 resolves a project from the host precisely so that
     * reader-visible surfaces do not answer questions about the
     * installation's shape.
     */
    public function test_a_bare_get_is_not_a_form(): void
    {
        $this->bindAnLdapProvider();

        $this->get('/_/auth/ldap')->assertNotFound();
    }

    /** A challenge of the wrong shape is refused before anything is stored. */
    public function test_a_malformed_challenge_is_refused(): void
    {
        $this->bindAnLdapProvider();

        $this->get($this->startUrl(challenge: 'too-short'))->assertNotFound();
    }

    /** A domain that is not a domain is refused. */
    public function test_an_unknown_domain_is_refused(): void
    {
        $this->bindAnLdapProvider();

        $this->get($this->startUrl(domainId: Uuid::toText(Uuid::v7())))->assertNotFound();
    }

    /**
     * 🛑 And a project with **no** `ldap` binding is a 404 rather than an
     * empty form or an error.
     *
     * The reader learns nothing about which provider guards this project —
     * §8.12.3 resolves that server-side exactly so that they cannot name one,
     * and the absence of one is the same class of fact.
     */
    public function test_a_project_with_no_ldap_binding_is_refused(): void
    {
        $this->get($this->startUrl())->assertNotFound();
    }

    /**
     * 🛑 A binding that is not `active` is refused — §8.12.19's progression,
     * which `BindingContext::isUsable()` is the whole of.
     *
     * `verifying` specifically, because that is the state a binding sits in
     * before an operator has completed a test login: a form served from it
     * would collect real passwords for a directory nobody had proven DocUp
     * can reach.
     */
    public function test_a_binding_that_is_not_active_is_refused(): void
    {
        $this->bindAnLdapProvider(state: 'verifying');

        $this->get($this->startUrl())->assertNotFound();
    }

    // ---------------------------------------------------------------- the POST

    /** A POST with no pending sign-in is a 404, whatever it carries. */
    public function test_a_post_without_a_pending_sign_in_is_refused(): void
    {
        $this->bindAnLdapProvider();

        $this->post('/_/auth/ldap', ['username' => 'dana', 'password' => 'anything'])
            ->assertNotFound();
    }

    /**
     * 🛑 The POST keeps CSRF, unlike the SAML ACS beside it.
     *
     * That exemption exists because an assertion arrives as a cross-origin form
     * an identity provider auto-submits, with no DocUp token to present. This
     * form is served by DocUp to the same origin it posts back to, so the token
     * is both available and load-bearing: without it a third-party page could
     * post a reader's cached credentials into a flow whose handoff challenge
     * the attacker chose.
     *
     * 🛑 **Asserted over the route table, not over a status code**, and that
     * is not a weaker test -- it is the only honest one.
     * `ValidateCsrfToken::handle()` skips validation outright when
     * `runningUnitTests()` is true, which it is for the whole suite, so a 419
     * can never be produced here and `withMiddleware()` cannot bring it back. A
     * test asserting the status would pass whether the route were protected or
     * not, which is the shape of defect this phase keeps finding.
     *
     * So both halves are asserted together: this route carries the middleware
     * and the ACS beside it does not. The contrast is the requirement -- an
     * 🛑 **This test found the exemption was naming the wrong class.** The ACS
     * read `withoutMiddleware(ValidateCsrfToken::class)` while the `web` group
     * runs `PreventRequestForgery`, and `ValidateCsrfToken` EXTENDS it -- so the
     * exclusion named the subclass, the gathered list kept the parent, and the
     * ACS would have refused every genuine identity provider's POST in
     * production. Which is why the assertion is on `PreventRequestForgery`: the
     * class the group actually runs, not the one an exemption happens to name.
     *
     * An exemption that silently spread to a credential form is exactly what
     * {@see SamlAcsController}'s route comment
     * warns about when it says an `except` list "is a pattern list that grows".
     */
    public function test_the_post_keeps_csrf_and_the_saml_acs_does_not(): void
    {
        $this->assertContains(
            PreventRequestForgery::class,
            $this->middlewareFor('reader.ldap.store'),
            'the credential POST is exempt from CSRF',
        );

        $this->assertNotContains(
            PreventRequestForgery::class,
            $this->middlewareFor('reader.saml.acs'),
            'the SAML ACS is no longer exempt, which would refuse every genuine login',
        );

        /*
         * 🛑 Nor does it start a session. The identity provider's post is
         * cross-site, so the dashboard's Lax cookie is not sent; a session
         * started here was a new, empty one whose cookie replaced the
         * person's own and signed them out of the dashboard (RM-361; RM-807,
         * B21-9). A refused assertion sets no session cookie either.
         */
        $this->assertNotContains(StartSession::class, $this->middlewareFor('reader.saml.acs'));

        $refused = $this->post('/_/auth/saml/acs', ['SAMLResponse' => base64_encode('<not-saml/>'), 'RelayState' => 'nothing']);
        $this->assertNotContains(
            (string) config('session.cookie'),
            array_map(static fn ($cookie): string => $cookie->getName(), $refused->headers->getCookies()),
            'the ACS answered with a session cookie',
        );
    }

    /**
     * 🛑 A failed attempt goes back to a URL carrying **no challenge**.
     *
     * The pending sign-in holds the domain, the challenge and the return path
     * server-side, so a retry needs none of them in a URL — which keeps a
     * handoff challenge out of the reader's history and out of any proxy log
     * on the dashboard origin.
     */
    public function test_a_failed_attempt_retries_without_the_challenge_in_the_url(): void
    {
        $this->bindAnLdapProvider();
        $this->get($this->startUrl())->assertOk();

        /*
         * An empty username, which is refused before the directory is reached
         * — so this test needs no directory and still exercises the refusal
         * path the form uses.
         */
        $response = $this->post('/_/auth/ldap', ['username' => '', 'password' => '']);

        $response->assertRedirect();
        $location = (string) $response->headers->get('Location');

        $this->assertStringNotContainsString(self::CHALLENGE, $location);
        $this->assertStringNotContainsString('challenge', $location);
        $this->assertStringEndsWith('/_/auth/ldap', $location);
    }

    /** And the retry renders the form again, with the failure said once. */
    public function test_the_retry_renders_the_form_with_a_single_message(): void
    {
        $this->bindAnLdapProvider();
        $this->get($this->startUrl())->assertOk();
        $this->post('/_/auth/ldap', ['username' => '', 'password' => ''])->assertRedirect();

        $this->get('/_/auth/ldap')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Auth/ReaderSignIn')
                ->where('failed', true));
    }

    /**
     * 🛑 An over-long username is refused without reaching the directory.
     *
     * A megabyte of username is a megabyte the directory parses, and
     * `LdapFilter::build()` would escape it faithfully all the way there.
     */
    public function test_an_over_long_username_is_refused(): void
    {
        $this->bindAnLdapProvider();
        $this->get($this->startUrl())->assertOk();

        // Counted, as below: a redirect follows a directory refusal too (RM-764, B58-2).
        $refusals = static fn (): int => DB::table('audit_events')->where('action', 'like', '%.refused')->count();
        $before = $refusals();

        $this->post('/_/auth/ldap', [
            'username' => str_repeat('a', 257),
            'password' => 'anything',
        ])->assertRedirect();

        $this->assertSame($before, $refusals(), '🛑 a 257-character username reached the directory');

        $this->post('/_/auth/ldap', ['username' => str_repeat('a', 256), 'password' => 'anything'])->assertRedirect();
        $this->assertSame($before + 1, $refusals(), 'the control: 256 characters do reach it');
    }

    /**
     * 🛑 §8.12.23: a value given as a list is read as no value, on both legs.
     * It is not cast to "Array", which PHP raises as an error and Laravel
     * answers with a 500.
     *
     * Without a domain or a challenge the form has nothing to resolve, so it
     * refuses. A return path given as a list is read as none, as an absent one
     * is. On the post, a username or a password given as a list gets the one
     * refusal every failure gets.
     */
    public function test_a_value_given_as_a_list_is_read_as_none(): void
    {
        $this->bindAnLdapProvider();

        $query = ['domain' => Uuid::toText($this->domainId), 'challenge' => self::CHALLENGE, 'return' => '/en/latest/'];

        foreach (['domain', 'challenge'] as $name) {
            $this->get('/_/auth/ldap?'.http_build_query([$name => [$query[$name]]] + $query))->assertNotFound();
        }

        $this->get('/_/auth/ldap?'.http_build_query(['return' => ['/en/latest/']] + $query))->assertOk();

        foreach (['username' => ['username' => ['alice'], 'password' => 'secret'], 'password' => ['username' => 'alice', 'password' => ['secret']]] as $name => $fields) {
            $response = $this->post('/_/auth/ldap', $fields);

            $this->assertSame(302, $response->getStatusCode(), "🛑 a {$name} given as a list");
            $this->assertStringEndsWith('/_/auth/ldap', (string) $response->headers->get('Location'));
        }
    }

    /**
     * 🛑 No username never reaches the directory. It is refused before the
     * throttle and before any bind, so nothing is audited as a directory
     * refusal and nothing counts towards the hold.
     *
     * The response cannot show this: a refusal before the directory and a
     * refusal from it answer alike, on purpose. The audit log can. The control
     * is a username that does reach the directory. This binding's host does
     * not resolve, so the directory refuses it, and that refusal is audited.
     */
    public function test_no_username_is_refused_before_the_directory(): void
    {
        $this->bindAnLdapProvider();
        $this->get($this->startUrl())->assertOk();

        $refusals = static fn (): int => DB::table('audit_events')->where('action', 'like', '%.refused')->count();
        $before = $refusals();

        foreach (['an empty username' => '', 'a username given as a list' => ['alice']] as $case => $username) {
            $this->post('/_/auth/ldap', ['username' => $username, 'password' => 'secret'])->assertRedirect();
            $this->assertSame($before, $refusals(), "🛑 {$case} reached the directory");
        }

        $this->post('/_/auth/ldap', ['username' => 'alice', 'password' => 'secret'])->assertRedirect();

        $this->assertSame($before + 1, $refusals(), 'the control: a username reaches the directory');
    }

    /**
     * §8.14.12: the form carries the binding's label, the branding every
     * credential page shares, its own CSRF token for the native post, and no
     * failure on a first visit.
     */
    public function test_the_form_carries_what_a_native_post_needs(): void
    {
        $this->bindAnLdapProvider();

        $this->get($this->startUrl())
            ->assertOk()
            ->assertInertia(static fn (AssertableInertia $page): AssertableInertia => $page
                ->component('Auth/ReaderSignIn')
                ->where('label', 'Corporate directory')
                ->where('failed', false)
                ->where('csrfToken', static fn (mixed $token): bool => is_string($token) && strlen($token) === 40)
                ->has('branding')
                ->has('t')
                ->etc());
    }

    /**
     * 🛑 §8.12.16's throttle on the bind. Five refusals from one address hold
     * it: the sixth attempt is refused before the directory is asked, and the
     * hold is audited, so an operator hears of the attack from the log rather
     * than from the account's owner.
     *
     * The username is the longest allowed, 256 characters, so each attempt
     * also shows that the bound lets it reach the directory.
     */
    public function test_five_refusals_hold_the_address_and_the_hold_is_audited(): void
    {
        $this->directoryRefusing(LdapRejection::CredentialsRejected);
        $this->bindAnLdapProvider();
        $this->get($this->startUrl())->assertOk();
        $username = str_repeat('a', 256);

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->post('/_/auth/ldap', ['username' => $username, 'password' => 'not-it'])->assertRedirect();
        }

        $this->assertDatabaseMissing('audit_events', ['action' => 'ldap.login.throttled']);

        $this->post('/_/auth/ldap', ['username' => $username, 'password' => 'not-it'])->assertRedirect();

        $this->assertDatabaseHas('audit_events', ['action' => 'ldap.login.throttled']);
    }

    /**
     * 🛑 A directory that is down holds nobody. Its refusals counted as wrong
     * passwords, so a reader who tried five times during an outage was
     * refused their correct password for fifteen minutes after it ended
     * (RM-807, B05-15). Every attempt here still reaches the directory.
     */
    public function test_a_directory_outage_does_not_hold_the_reader(): void
    {
        // A fresh address and username, because the limiter's store outlives a test.
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.'.random_int(1, 254)]);
        $username = 'dana-'.bin2hex(random_bytes(4));
        $directory = $this->directoryRefusing(LdapRejection::Unreachable);
        $this->bindAnLdapProvider();
        $this->get($this->startUrl())->assertOk();

        for ($attempt = 1; $attempt <= 7; $attempt++) {
            $this->post('/_/auth/ldap', ['username' => $username, 'password' => 'dana-password'])->assertRedirect();
        }

        $this->assertSame(7, $directory->attempts, 'an outage held the reader before the directory');
        $this->assertDatabaseMissing('audit_events', ['action' => 'ldap.login.throttled']);
    }

    /**
     * 🛑 RM-511: every reader sign-in page on the dashboard host shares one
     * per-address limit, checked before the controller, so a refused callback
     * past it costs no audit row and no lock. A fresh address, because the
     * limiter's store outlives a test.
     */
    public function test_the_sign_in_pages_share_a_limit_per_address(): void
    {
        config(['docup.limits.reader_sign_in' => '2']);
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.'.random_int(1, 254)]);
        $this->bindAnLdapProvider();

        $this->get($this->startUrl())->assertOk();
        $before = DB::table('audit_events')->count();

        // Under the limit, and still nothing written: the state names nothing DocUp opened.
        $this->get('/_/auth/oidc/callback?state=made-up&code=made-up')->assertNotFound();
        $this->assertSame($before, DB::table('audit_events')->count(), '🛑 a made-up OIDC state wrote an audit row');

        $refused = $this->get('/_/auth/saml/start?domain=x&challenge=y&return=%2F')->assertStatus(429);
        $this->assertGreaterThan(0, (int) $refused->headers->get('Retry-After'));
        $this->post('/_/auth/ldap', ['username' => 'someone', 'password' => 'x'])->assertStatus(429);
        $this->assertSame($before, DB::table('audit_events')->count());
    }

    /**
     * 🛑 RM-511: one address trying a password against username after
     * username. Each username fails once, so neither username-keyed bucket
     * fills; the twenty-first is held all the same, before the directory.
     */
    public function test_one_address_cannot_try_every_username(): void
    {
        $this->directoryRefusing(LdapRejection::CredentialsRejected);
        $this->bindAnLdapProvider();
        $this->get($this->startUrl())->assertOk();
        $prefix = 'spray-'.bin2hex(random_bytes(4)).'-';

        for ($username = 1; $username <= 20; $username++) {
            $this->post('/_/auth/ldap', ['username' => $prefix.$username, 'password' => 'Summer2026!'])->assertRedirect();
        }

        $this->assertDatabaseMissing('audit_events', ['action' => 'ldap.login.throttled']);

        $this->post('/_/auth/ldap', ['username' => $prefix.'21', 'password' => 'Summer2026!'])->assertRedirect();

        $this->assertDatabaseHas('audit_events', ['action' => 'ldap.login.throttled']);
    }

    /**
     * 🛑 The form and the post each resolve the sign-in from the domain row,
     * and refuse with the same 404 whatever they cannot resolve:
     *
     * - a host that serves nothing yet;
     * - a path no mount on the domain covers;
     * - on the post, a binding disabled since the form, because the post is
     *   the leg that would check a password against it;
     * - a project deleted between the routing snapshot's read and the page's
     *   own, the race the last check closes.
     */
    public function test_a_sign_in_that_does_not_resolve_is_refused(): void
    {
        $this->bindAnLdapProvider();
        $unverified = 'unverified-'.bin2hex(random_bytes(3)).'.example';
        $prefixed = 'prefixed-'.bin2hex(random_bytes(3)).'.example';
        $this->domainFor($unverified, '', verified: false);
        $this->domainFor($prefixed, 'manual');
        Cache::flush();

        $this->get($this->formFor($this->domainIdFor($unverified), '/en/latest/'))->assertNotFound();
        $this->get($this->formFor($this->domainIdFor($prefixed), '/elsewhere/'))->assertNotFound();
        $this->get($this->formFor($this->domainIdFor($prefixed), '/manual/en/latest/'))->assertOk();

        DB::table('auth_provider_bindings')->where('type', 'ldap')->update(['state' => 'disabled']);
        Cache::flush();

        $this->post('/_/auth/ldap', ['username' => 'alice', 'password' => 'not-it'])->assertNotFound();

        DB::table('auth_provider_bindings')->where('type', 'ldap')->update(['state' => 'active']);
        Cache::flush();

        $deleted = false;
        DB::connection()->beforeExecuting(function (string $query) use (&$deleted): void {
            if (! $deleted && str_starts_with($query, 'select * from `projects` where `projects`.`id` = ?')) {
                $deleted = true;
                DB::table('projects')->where('id', $this->project->id)->update(['deleted_at' => now()]);
            }
        });

        $this->get($this->startUrl())->assertNotFound();
        $this->assertTrue($deleted, 'the deletion was made in the window');
    }

    /**
     * 🛑 The whole sign-in through this controller, against a real
     * directory. The post binds, the success is audited, and §8.12.10's
     * handoff takes the reader back to the documentation host with headers
     * that keep the code out of every cache and every `Referer`. The pending
     * sign-in is then spent: the same post again mints nothing.
     *
     * `LdapDirectoryTest` proves the bind by calling the authenticator. This
     * is the only test of what the controller does once a bind succeeds. It
     * needs the directory, so it runs in the LDAP job, which sets
     * `DOCUP_LDAP_E2E=1`, and is skipped everywhere else.
     */
    public function test_a_reader_signs_in_through_the_form_against_a_real_directory(): void
    {
        if (! LdapConnection::available() || getenv('DOCUP_LDAP_E2E') !== '1') {
            $this->markTestSkipped('no directory: the LDAP job runs this with DOCUP_LDAP_E2E=1');
        }

        $this->bindTheRealDirectory();
        $this->get($this->startUrl())->assertOk();

        $post = $this->post('/_/auth/ldap', ['username' => 'dana', 'password' => 'dana-password-for-tests-only']);

        $this->assertStringStartsWith("https://{$this->host}/_/auth/callback?code=", (string) $post->headers->get('Location'));
        $this->assertStringContainsString('no-store', (string) $post->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', (string) $post->headers->get('Cache-Control'));
        $this->assertSame('no-referrer', $post->headers->get('Referrer-Policy'));
        $this->assertSame('noindex, nofollow', $post->headers->get('X-Robots-Tag'));
        $this->assertDatabaseHas('audit_events', ['action' => 'ldap.login.succeeded']);

        $this->post('/_/auth/ldap', ['username' => 'dana', 'password' => 'dana-password-for-tests-only'])
            ->assertNotFound();
    }

    // ------------------------------------------------------------- the plumbing

    /** A directory that refuses every sign-in for one reason, standing in for the real one. */
    private function directoryRefusing(LdapRejection $rejection): RefusingDirectory
    {
        $directory = new RefusingDirectory($rejection);
        $this->app->instance(ReaderDirectory::class, $directory);

        return $directory;
    }

    /**
     * The middleware a named route actually runs, as the router gathers it.
     *
     * @return list<string>
     */
    private function middlewareFor(string $name): array
    {
        /*
         * 🛑 The HTTP kernel, made explicitly, because it is what
         * registers the `web` group from `bootstrap/app.php`. Without it the
         * group is EMPTY and `gatherRouteMiddleware()` returns only the
         * route's own middleware -- so every assertion here would be about
         * nothing, and the two halves of this test would both pass on a
         * route table that ran no middleware at all. Measured: two probes
         * of the same route disagreed until this line existed.
         */
        $this->app->make(HttpKernel::class);

        $route = Route::getRoutes()->getByName($name);

        $this->assertNotNull($route, 'no route named '.$name);

        return array_values(app('router')->gatherRouteMiddleware($route));
    }

    /** The form's URL for a domain and a return path, over a well-formed challenge. */
    private function formFor(string $domainId, string $returnPath): string
    {
        return '/_/auth/ldap?'.http_build_query([
            'domain' => $domainId,
            'challenge' => self::CHALLENGE,
            'return' => $returnPath,
        ]);
    }

    /** A custom domain for this project at the given prefix, verified unless told otherwise. */
    private function domainFor(string $host, string $prefix, bool $verified = true): void
    {
        $domainId = Uuid::v7();
        DB::table('domains')->insert([
            'id' => $domainId,
            'organisation_id' => $this->organisation->id,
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

    /**
     * An installation-scoped `ldap` binding to the directory the LDAP job
     * runs, configured as `LdapDirectoryTest` configures it, with the service
     * account's password sealed the way an operator sets it.
     */
    private function bindTheRealDirectory(): void
    {
        $bindingId = Uuid::v7();

        DB::table('auth_provider_bindings')->insert([
            'id' => $bindingId,
            'organisation_id' => null,
            'scope_type' => 'installation',
            'scope_id' => null,
            'type' => 'ldap',
            'name' => 'Corporate directory',
            'config' => json_encode([
                'uri' => self::env('DOCUP_LDAP_URI', 'ldap://openldap:389'),
                'base_dn' => self::env('DOCUP_LDAP_BASE_DN', 'dc=docup,dc=test'),
                'user_filter' => '(&(objectClass=inetOrgPerson)(uid={username}))',
                'bind_dn' => self::env('DOCUP_LDAP_BIND_DN', 'cn=svc-docup,dc=docup,dc=test'),
                'subject_attribute' => 'uid',
                'groups_attribute' => 'memberOf',
                'display_attribute' => 'cn',
                'provisioning' => 'create_reader_and_map_groups',
            ], JSON_THROW_ON_ERROR),
            'state' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        app(Bindings::class)->setSecrets($bindingId, [
            'bind_password' => self::env('DOCUP_LDAP_BIND_PASSWORD', 'svc-password-for-tests-only'),
        ]);

        Cache::flush();
    }

    /** An environment value, or the LDAP job's default for it. */
    private static function env(string $name, string $fallback): string
    {
        $value = getenv($name);

        return is_string($value) && $value !== '' ? $value : $fallback;
    }

    private function startUrl(?string $domainId = null, ?string $challenge = null): string
    {
        return '/_/auth/ldap?'.http_build_query([
            'domain' => $domainId ?? Uuid::toText($this->domainId),
            'challenge' => $challenge ?? self::CHALLENGE,
            'return' => '/en/latest/',
        ]);
    }

    /**
     * An installation-scoped `ldap` binding, which is the only scope §8.12.4
     * permits for this driver.
     */
    private function bindAnLdapProvider(string $state = 'active'): void
    {
        DB::table('auth_provider_bindings')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => null,
            'scope_type' => 'installation',
            'scope_id' => null,
            'type' => 'ldap',
            'name' => 'Corporate directory',
            'config' => json_encode([
                'uri' => 'ldaps://directory.invalid:636',
                'base_dn' => 'dc=example,dc=test',
                'user_filter' => '(&(objectClass=inetOrgPerson)(uid={username}))',
                'bind_dn' => 'cn=svc,dc=example,dc=test',
                'subject_attribute' => 'uid',
                'groups_attribute' => 'memberOf',
                'display_attribute' => 'cn',
                'provisioning' => 'create_reader_and_map_groups',
            ], JSON_THROW_ON_ERROR),
            'state' => $state,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        /*
         * The snapshot is cached per host and was built before the binding
         * existed. Flushed rather than waited out, because §8.12.3's
         * resolution reads bindings live and only the ROUTING snapshot is
         * cached — a stale one here would make the binding look absent.
         */
        Cache::flush();
    }

    private function mountTheProject(string $slug): void
    {
        $this->domainId = Uuid::v7();

        DB::table('domains')->insert([
            'id' => $this->domainId,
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
            'domain_id' => $this->domainId,
            'project_id' => $this->project->id,
            'path_prefix' => '',
            'mode' => 'canonical',
            'mount_exposure' => 'inherit',
            'position' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function publish(): void
    {
        $archive = (new ArchiveWriter)
            ->add('html/index.html', '<!doctype html><html><head></head><body>guarded</body></html>')
            ->toTarGz($this->fixtures.'/tree.tar.gz');

        $this->context->for($this->organisation->id);

        app(Publisher::class)->publishUpload($this->version, $archive);

        $this->context->forget();
    }

    /**
     * 🛑 `docup.origins.docs`, which is the key the snapshot loader reads.
     *
     * A `docup.docs_apex` here resolved to null, so the fallback applied and
     * the fixture built a host under `docup-docs.test` while the loader was
     * deriving candidates from `docup-docs.localhost`. The domain row then
     * matched no candidate kind, the snapshot came back `servable: false`,
     * and the positive case was a 404 while every refusal passed -- for the
     * wrong reason.
     */
    private function docsApex(): string
    {
        $apex = config('docup.origins.docs');

        return is_string($apex) && $apex !== '' ? $apex : 'docup-docs.test';
    }
}
