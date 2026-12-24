<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Readers;

use App\Access\EffectiveAccess;
use App\Access\ReaderGate;
use App\Access\ReaderPolicies;
use App\Artifacts\Publisher;
use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Auth\RoleAssignments;
use App\Http\Controllers\Readers\HandoffController;
use App\Models\Domain;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\RoleAssignment;
use App\Models\User;
use App\Readers\Grants\Grant;
use App\Readers\HandoffRefused;
use App\Readers\HandoffRejection;
use App\Readers\PkceChallenge;
use App\Readers\ReaderCookies;
use App\Readers\ReaderHandoff;
use App\Readers\ReaderHandoffState;
use App\Readers\ReaderSessions;
use App\Support\Epoch;
use App\Support\Invalidation;
use App\Support\SecretToken;
use App\Support\Uuid;
use App\Unsafe\UnsafeMode;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\AbuseCorpus;
use Tests\Support\ArchiveWriter;
use Tests\Support\CookieTable;
use Tests\TestCase;

/**
 * 🛑 §17's Phase 22 exit criteria, over the **real** HTTP path.
 *
 * > "One dashboard login authorises two unrelated custom domains of one project
 * > **with no shared cookie**. A grant minted for domain A is refused on domain
 * > B. A sibling-subdomain cookie-tossing fixture fails. Revoking a session,
 * > editing a policy or bumping an epoch stops service within one subsequent
 * > request. Logging out of project A leaves project B signed in. 🛑 A return
 * > URL supplied as a request parameter is ignored in favour of the domain row."
 *
 * Every one of those is a statement about the wiring rather than about a
 * function, which is why they are here and not in a unit test: §8.12.10's
 * handoff is three requests across two registrable domains, and the only way to
 * be sure it works is to make the three requests.
 *
 * 🛑 **Two custom domains for one project, which is the case §8.12.10 exists
 * for.** A default subdomain would have proved nothing: both origins would
 * share a registrable domain and a single cookie could have covered them, which
 * is exactly the design §8.1.4 forbids and §12.4's `__Host-` prefix makes
 * impossible.
 */
final class ReaderSessionTest extends TestCase
{
    use DatabaseTransactions;

    private OrganisationContext $context;

    private Organisation $organisation;

    private Project $alpha;

    private Project $beta;

    private ProjectVersion $alphaVersion;

    private ProjectVersion $betaVersion;

    private User $member;

    /** Two unrelated registrable domains, both serving project alpha. */
    private string $alphaOne;

    private string $alphaTwo;

    /** One domain serving project beta. */
    private string $betaHost;

    private string $fixtures;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('artifacts');
        Cache::flush();

        $this->fixtures = sys_get_temp_dir().'/docup-rsess-'.getmypid();

        if (! is_dir($this->fixtures)) {
            mkdir($this->fixtures, 0o755, true);
        }

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $nonce = bin2hex(random_bytes(3));

        /*
         * 🛑 Three hostnames on **three different registrable domains**. The
         * exit criterion says "two unrelated custom domains", and "unrelated"
         * is load-bearing: `a.example.com` and `b.example.com` share a
         * registrable domain, so a cookie with a `Domain` attribute could span
         * them and the test would pass while proving nothing.
         */
        $this->alphaOne = 'docs-'.$nonce.'-one.example';
        $this->alphaTwo = 'manual-'.$nonce.'-two.example';
        $this->betaHost = 'beta-'.$nonce.'.example';

        $this->organisation = Organisation::query()->create([
            'name' => 'Reader Co',
            'slug' => 'reader-'.$nonce,
        ]);

        $this->context->for($this->organisation->id);

        [$this->alpha, $this->alphaVersion] = $this->makeProject('alpha-'.$nonce);
        [$this->beta, $this->betaVersion] = $this->makeProject('beta-'.$nonce);

        $this->customDomain($this->alphaOne, $this->alpha);
        $this->customDomain($this->alphaTwo, $this->alpha);
        $this->customDomain($this->betaHost, $this->beta);

        $this->member = User::query()->create([
            'name' => 'Reader',
            'email' => 'reader-'.$nonce.'@example.test',
            'password' => 'x',
        ]);

        /*
         * 🛑 A role on **each** project, because §12.3's `members` rung is
         * per-target: `RoleResolver::rolesFor()` resolves against one project,
         * and a reader who is a member of alpha is deliberately not a member of
         * beta. The "logging out of A leaves B signed in" criterion needs both.
         */
        $this->grant($this->member, $this->alpha, Role::ProjectAdmin);
        $this->grant($this->member, $this->beta, Role::ProjectAdmin);

        /* Private, so only a member may read and the test has something to prove. */
        $this->alphaVersion->forceFill(['visibility' => 'members'])->save();
        $this->betaVersion->forceFill(['visibility' => 'members'])->save();

        Cache::flush();
        $this->context->forget();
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

    // ------------------------------------------------------- the exit criteria

    /**
     * 🛑 "One dashboard login authorises two unrelated custom domains of one
     * project **with no shared cookie**."
     *
     * One `actingAs`, two handoffs, two sessions, two reads. And the assertion
     * that makes it mean something: neither session cookie carries a `Domain`
     * attribute, so there is no cookie that could have spanned the two origins
     * — the authorisation on the second domain came from its own session, not
     * from the first one's credential.
     */
    public function test_one_login_authorises_two_unrelated_custom_domains(): void
    {
        $this->assertNotFound($this->read($this->alphaOne));
        $this->assertNotFound($this->read($this->alphaTwo));

        $this->actingAs($this->member);

        $first = $this->signIn($this->alphaOne);
        $second = $this->signIn($this->alphaTwo);

        $this->read($this->alphaOne, $first)->assertOk();
        $this->read($this->alphaTwo, $second)->assertOk();

        /*
         * 🛑 Two different handles. If one cookie had spanned both origins they
         * would be equal, and the test above would have passed for the wrong
         * reason.
         */
        $this->assertNotSame(
            $first[ReaderCookies::SESSION],
            $second[ReaderCookies::SESSION],
            '🛑 each origin must establish its own session (§8.12.10)',
        );

        /* And two rows, on two domains, for one user. */
        $sessions = DB::table('docs_sessions')
            ->where('user_id', $this->member->id)
            ->whereNull('revoked_at')
            ->get(['domain_id', 'project_id']);

        $this->assertCount(2, $sessions);
        $this->assertSame(
            [$this->alpha->id, $this->alpha->id],
            $sessions->pluck('project_id')->all(),
            'both sessions belong to the same project',
        );
    }

    /**
     * 🛑 §12.4's rule, asserted on the wire: "Every cookie is `__Host-`
     * prefixed, Secure, HttpOnly, `SameSite=Lax`" with "**no** `Domain`
     * attribute and **`Path=/`**".
     *
     * The failure this guards is silent. A browser does not report a `__Host-`
     * cookie with a `Domain` attribute — it simply does not store it, the next
     * request arrives with no session, and the reader loops through the handoff
     * with nothing in any log.
     */
    public function test_every_reader_cookie_satisfies_the_host_prefix_rules(): void
    {
        $this->actingAs($this->member);

        $callback = $this->completeHandoff($this->alphaOne);

        $names = [];

        foreach ($callback->headers->getCookies() as $cookie) {
            $names[] = $cookie->getName();

            $this->assertStringStartsWith('__Host-', $cookie->getName());
            $this->assertNull($cookie->getDomain(), '🛑 __Host- forbids a Domain attribute');
            $this->assertSame('/', $cookie->getPath(), '🛑 __Host- requires Path=/');
            $this->assertTrue($cookie->isSecure(), '🛑 __Host- requires Secure');
            $this->assertTrue($cookie->isHttpOnly(), '🛑 §12.4: HttpOnly, so the documentation it guards cannot read it');
            $this->assertSame('lax', $cookie->getSameSite());
        }

        $this->assertContains(ReaderCookies::SESSION, $names);
    }

    /**
     * 🛑 A documentation origin sets §12.4's cookies and no others.
     *
     * Every response a reader's browser receives from the origin across one
     * session — the handoff's start and callback, a read that mints a grant, a
     * read with no credential and the logout — with every `Set-Cookie` on each
     * checked against the table as {@see CookieTable} writes it out. A cookie
     * added anywhere on this path without a row fails here, including the
     * framework's own session and `XSRF-TOKEN` cookies, which a documentation
     * route would start setting the day it joined the `web` group.
     */
    public function test_the_reader_origin_sets_no_cookie_section_12_4_does_not_list(): void
    {
        $this->actingAs($this->member);

        $start = $this->getExactly("https://{$this->alphaOne}/_/auth/start?return=/en/latest/");

        /*
         * The middle step is answered by the dashboard, a different origin
         * with a row of its own, so it is followed and not checked.
         */
        $handoff = $this->getExactly((string) $start->headers->get('Location'));

        $callback = TestResponse::fromBaseResponse($this->app->handle(self::requestFor(
            (string) $handoff->headers->get('Location'),
            'GET',
            [ReaderCookies::STATE => self::cookiesOf($start)[ReaderCookies::STATE] ?? ''],
        )));

        $held = self::cookiesOf($callback);
        $read = $this->read($this->alphaOne, $held);
        $held = array_merge($held, self::cookiesOf($read));

        /* Not vacuous: the session and its grant were set along the way. */
        $this->assertArrayHasKey(ReaderCookies::SESSION, $held);
        $this->assertArrayHasKey(ReaderCookies::GRANT, $held, 'the read minted a grant');

        $anonymous = $this->read($this->alphaOne);
        $logout = $this->postExactly("https://{$this->alphaOne}/_/auth/logout", $held);

        $responses = [
            'the handoff start' => $start,
            'the callback' => $callback,
            'a read' => $read,
            'a read with no credential' => $anonymous,
            'the logout' => $logout,
        ];

        foreach ($responses as $step => $response) {
            foreach ($response->baseResponse->headers->getCookies() as $cookie) {
                $this->assertContains(
                    $cookie->getName(),
                    CookieTable::DOCUMENTATION_ORIGIN,
                    "🛑 §12.4: {$step} set {$cookie->getName()}, which the table does not list",
                );
            }
        }

        /*
         * 🛑 And the logout expires every row, the share cookie included
         * (C-09). A sign-out that leaves one behind leaves a credential in a
         * browser its reader has just walked away from.
         */
        $expired = [];

        foreach ($logout->baseResponse->headers->getCookies() as $cookie) {
            if ($cookie->isCleared()) {
                $expired[] = $cookie->getName();
            }
        }

        $this->assertEqualsCanonicalizing(CookieTable::DOCUMENTATION_ORIGIN, $expired);
    }

    /**
     * 🛑 A refused mint is audited with its reason. All four callers drop the
     * refusal and answer the default, and nothing was recorded, so a reader
     * who could not sign in left an operator nothing to find (RM-789,
     * B03-13).
     */
    public function test_a_refused_mint_is_audited_with_its_reason(): void
    {
        $host = 'unready-'.bin2hex(random_bytes(3)).'.example';
        $this->customDomain($host, $this->alpha, verified: false);
        $domain = $this->context->acrossAllOrganisations(fn () => Domain::query()->whereKey($this->domainIdFor($host))->firstOrFail());

        try {
            app(ReaderHandoff::class)->mint($this->member, $domain, $this->alpha, str_repeat('a', 43), '/');
            $this->fail('an unverified domain was minted for');
        } catch (HandoffRefused $refused) {
            $this->assertSame(HandoffRejection::DomainNotServable, $refused->rejection);
        }

        $this->assertSame(1, DB::table('audit_events')
            ->where('action', 'reader.handoff.refused')
            ->where('reason_code', HandoffRejection::DomainNotServable->value)
            ->where('subject_id', $domain->id)
            ->count());
    }

    /**
     * 🛑 "A grant minted for domain A is refused on domain B."
     *
     * This is §8.12.11's audience binding, and it is the assertion that would
     * fail if the grant were bound to the project instead of the domain — which
     * reads just as naturally and would let one grant work on every domain a
     * project serves.
     */
    public function test_a_grant_minted_for_one_domain_is_refused_on_another(): void
    {
        $this->actingAs($this->member);

        $onDomainOne = $this->signIn($this->alphaOne);

        $this->assertArrayHasKey(ReaderCookies::GRANT, $onDomainOne, 'the read minted a grant');

        /*
         * The grant alone, carried to the other domain of the **same project**.
         * Same project, same reader, same organisation — only the origin
         * differs, which is precisely the variable §8.12.11 binds.
         */
        $tossed = $this->read($this->alphaTwo, [
            ReaderCookies::GRANT => $onDomainOne[ReaderCookies::GRANT],
        ]);

        $this->assertNotFound($tossed);
    }

    /**
     * 🛑 "A sibling-subdomain cookie-tossing fixture fails."
     *
     * The attack §14.1/2 and §8.1.4 are both about: documentation is
     * attacker-controlled JavaScript, and on a shared parent domain it can set
     * a cookie the sibling will send. `__Host-` is what stops the browser doing
     * it — but a test cannot assert what a browser refuses, so this asserts the
     * half the **server** owns: a session handle presented on an origin it was
     * not established for resolves to nothing.
     *
     * That is defence the browser's rules do not provide. If `__Host-` were
     * dropped tomorrow the tossed handle would still be refused, because
     * {@see ReaderSessions::resolve()} matches the row's own
     * `domain_id`.
     */
    public function test_a_tossed_session_handle_is_refused_on_a_sibling_origin(): void
    {
        $this->assertSame('404', AbuseCorpus::expect('reader-005'), 'RM-738: the corpus case this test proves');

        $this->actingAs($this->member);

        $onAlpha = $this->signIn($this->alphaOne);

        /* The handle, tossed at an unrelated project's origin. */
        $this->assertNotFound($this->read($this->betaHost, [
            ReaderCookies::SESSION => $onAlpha[ReaderCookies::SESSION],
        ]));

        /* And at the other domain of its own project, which is also not its origin. */
        $this->assertNotFound($this->read($this->alphaTwo, [
            ReaderCookies::SESSION => $onAlpha[ReaderCookies::SESSION],
        ]));
    }

    /**
     * 🛑 RM-222's existence boundary: a session cookie this project never
     * issued is not a refused credential. A 401 for any cookie value, where a
     * path nothing serves answers 404, would tell anybody which private
     * projects exist. The tossed handle above is the same boundary for a real
     * handle of another origin.
     */
    public function test_a_session_cookie_this_project_never_issued_is_the_404(): void
    {
        $response = $this->read($this->alphaOne, [ReaderCookies::SESSION => str_repeat('n', 43)]);

        $this->assertSame((int) AbuseCorpus::expect('reader-022'), $response->getStatusCode());
        $this->assertNull($response->headers->get('WWW-Authenticate'), '🛑 no challenge for a credential this project never issued');
    }

    /**
     * 🛑 RM-222 on the session leg alone: a revoked handle this project
     * issued, presented with no grant beside it, is challenged.
     *
     * The revocation test below also carries the grant, whose refusal is
     * challenged on its own, so it would pass with the session leg answering
     * 404. This one presents nothing else.
     */
    public function test_a_revoked_session_handle_alone_is_challenged(): void
    {
        $this->actingAs($this->member);

        $handle = $this->signIn($this->alphaOne)[ReaderCookies::SESSION];

        DB::table('docs_sessions')
            ->where('user_id', $this->member->id)
            ->update(['revoked_at' => now(), 'revoked_reason' => 'test']);

        $this->assertChallenged($this->read($this->alphaOne, [ReaderCookies::SESSION => $handle]));
    }

    /**
     * 🛑 A row found by the handle's prefix is not the handle (RM-222).
     *
     * The lookup is by an indexed prefix of the hash, so a row can share it
     * with a handle it was never issued for. Only the constant-time match of
     * the whole hash says the project issued this one; without it, a value
     * that collides on the prefix would be answered as a refused credential
     * of this project.
     */
    public function test_a_handle_that_shares_only_a_prefix_was_never_issued(): void
    {
        $this->actingAs($this->member);
        $this->signIn($this->alphaOne);

        $stranger = str_repeat('s', 43);

        DB::table('docs_sessions')
            ->where('user_id', $this->member->id)
            ->update([
                'handle_hash_prefix' => SecretToken::prefix($stranger),
                'revoked_at' => now(),
                'revoked_reason' => 'test',
            ]);

        $response = $this->read($this->alphaOne, [ReaderCookies::SESSION => $stranger]);

        $this->assertSame((int) AbuseCorpus::expect('reader-022'), $response->getStatusCode());
        $this->assertNull($response->headers->get('WWW-Authenticate'));
    }

    /**
     * 🛑 "Revoking a session … stops service within one subsequent request."
     *
     * §8.12.15's bound, and the mechanism is what makes it exact: the revoke
     * bumps `identity_epoch`, the grant in the reader's cookie carries the
     * combined epoch it was minted under, and the comparison happens on the
     * next request. Nothing is purged.
     */
    public function test_revoking_a_session_stops_service_on_the_next_request(): void
    {
        $this->actingAs($this->member);

        $cookies = $this->signIn($this->alphaOne);
        $this->read($this->alphaOne, $cookies)->assertOk();

        DB::table('docs_sessions')
            ->where('user_id', $this->member->id)
            ->update(['revoked_at' => now(), 'revoked_reason' => 'test']);

        Invalidation::bumpIdentity(
            projectId: $this->alpha->id,
            cause: 'session revoke',
            organisationId: $this->organisation->id,
        );

        /*
         * 🛑 The **same cookies**, including the still-unexpired grant. The
         * grant's signature is as valid as it was a moment ago; what changed is
         * one integer in one row.
         *
         * 🛑 And the refusal is §8.12.23 case (a)'s challenge, not the 404: the
         * handle was this project's, so the reader is asked to sign in again
         * rather than told the project vanished (RM-222).
         */
        $this->assertChallenged($this->read($this->alphaOne, $cookies));
    }

    /**
     * 🛑 RM-747 (§8.12.15): the same bound through the operator's command
     * rather than a hand-made bump. The revocation tests counted session rows
     * only, so the command could stop moving the epoch and the grant already
     * in the reader's cookie would go on verifying.
     */
    public function test_the_revoke_command_stops_service_on_the_next_request(): void
    {
        $this->actingAs($this->member);

        $cookies = $this->signIn($this->alphaOne);
        $this->read($this->alphaOne, $cookies)->assertOk();

        $this->assertSame(0, Artisan::call('docup:readers:revoke', ['--user' => $this->member->email]));

        $this->assertChallenged($this->read($this->alphaOne, $cookies));
    }

    /**
     * 🛑 "editing a policy … stops service within one subsequent request."
     *
     * The same mechanism from the other epoch. `authz_epoch` and
     * `identity_epoch` are summed into the grant's one `ep` claim, so either
     * one moving is enough — which is the property
     * {@see Grant::combinedEpoch()} argues for.
     */
    public function test_bumping_the_authz_epoch_stops_service_on_the_next_request(): void
    {
        $this->actingAs($this->member);

        $cookies = $this->signIn($this->alphaOne);
        $this->read($this->alphaOne, $cookies)->assertOk();

        Invalidation::bumpAuthz(
            projectId: $this->alpha->id,
            cause: 'policy change',
            organisationId: $this->organisation->id,
        );

        Cache::flush();

        /*
         * 🛑 The grant is refused, and then the **session** re-establishes the
         * reader and a fresh grant is minted — so the read still succeeds. That
         * is the correct behaviour and the subtler half of §8.12.15: an epoch
         * bump invalidates the cheap credential, not the revocable one. A test
         * asserting a 404 here would be asserting that a policy edit signs
         * every reader out, which §8.12.15 does not say and operators would
         * not tolerate.
         */
        $second = $this->read($this->alphaOne, $cookies);
        $second->assertOk();

        $this->assertNotSame(
            $cookies[ReaderCookies::GRANT],
            self::cookiesOf($second)[ReaderCookies::GRANT] ?? null,
            '🛑 the stale grant was replaced rather than honoured',
        );
    }

    /**
     * 🛑 And the case that distinguishes the two: a visibility flip, where the
     * session is live and the answer is still no.
     *
     * §8.12.14's "no public fast path" has a mirror image. A reader holding a
     * valid grant and a live session must still be refused when the resource
     * stops admitting them, which only happens because
     * {@see EffectiveAccess} runs on every request.
     */
    public function test_a_live_session_is_refused_when_the_project_turns_private(): void
    {
        $this->actingAs($this->member);

        $cookies = $this->signIn($this->alphaOne);
        $this->read($this->alphaOne, $cookies)->assertOk();

        /* `restricted` demands a rule naming the resource; no policy exists. */
        $this->alphaVersion->forceFill(['visibility' => 'restricted'])->save();

        Invalidation::bumpAuthz(
            projectId: $this->alpha->id,
            cause: 'visibility change',
            organisationId: $this->organisation->id,
        );

        Cache::flush();

        $this->assertNotFound($this->read($this->alphaOne, $cookies));
    }

    /**
     * 🛑 Phase 40's exit criterion (RM-79): "A dashboard role revoked
     * mid-session denies on the reader's next request, not at grant expiry."
     *
     * §12.3 puts this reader at `members` because of their role on alpha, and
     * the grant in their cookie carries that level so that Tier A reads
     * nothing. If nothing told the grant the role had gone, it would be
     * honoured for the rest of its lifetime. So the revoke bumps alpha's
     * `permission_epoch`, the grant's third term: the next request refuses the
     * grant, reads the session, re-derives the level from `role_assignments`,
     * finds `authenticated`, and a `members` version does not admit that.
     *
     * Also §10.8's proving test for `permission_epoch`
     * ({@see Epoch::provenBy()}).
     */
    /**
     * 🛑 §8.1.5 (A-01): under single-origin mode no grant is minted, even
     * for a signed-in reader on a page the public may read. Every decision
     * there is the public's, so a grant would record a session the decision
     * ignored, for the edge to honour later.
     */
    public function test_single_origin_mode_mints_no_grant_for_a_signed_in_reader(): void
    {
        $this->actingAs($this->member);
        $session = array_intersect_key($this->signIn($this->alphaOne), [ReaderCookies::SESSION => true]);
        $this->assertNotSame([], $session, 'the sign-in left a session');

        $this->alphaVersion->forceFill(['visibility' => 'public'])->save();
        Invalidation::bumpAuthz(projectId: $this->alpha->id, cause: 'visibility change', organisationId: $this->organisation->id);

        /* Open to everybody, and not to a shared cache: the one kind of public page that sets a grant (RM-436). */
        $policies = app(ReaderPolicies::class);
        $policies->createFor($this->alpha);
        $policies->addRule($this->alpha, label: 'everybody', allow: true, requirement: ['leaf' => 'public']);
        Cache::flush();

        $control = $this->read($this->alphaOne, $session);
        $control->assertOk();
        $this->assertArrayHasKey(ReaderCookies::GRANT, self::cookiesOf($control), 'the control: a session on a public page is granted');

        config()->set(UnsafeMode::SingleOrigin->configKey(), true);

        $read = $this->read($this->alphaOne, $session);
        $read->assertOk();
        $this->assertArrayNotHasKey(ReaderCookies::GRANT, self::cookiesOf($read), '🛑 no grant under single-origin mode');
    }

    public function test_a_dashboard_role_revoked_mid_session_denies_on_the_next_request(): void
    {
        $this->actingAs($this->member);

        $onAlpha = $this->signIn($this->alphaOne);
        $onBeta = $this->signIn($this->betaHost);

        $this->read($this->alphaOne, $onAlpha)->assertOk();

        $assignment = RoleAssignment::query()
            ->where('subject_id', $this->member->id)
            ->where('scope_id', $this->alpha->id)
            ->firstOrFail();

        app(RoleAssignments::class)->revoke($assignment);

        /*
         * 🛑 No session was revoked, so the refusal below is the role's
         * absence and not §8.12.15's revocation, which
         * test_revoking_a_session_stops_service_on_the_next_request() covers.
         */
        $this->assertSame(
            0,
            DB::table('docs_sessions')
                ->where('user_id', $this->member->id)
                ->whereNotNull('revoked_at')
                ->count(),
        );

        /*
         * 🛑 The **same cookies**, including the grant, whose signature and
         * expiry are as good as they were a moment ago.
         */
        $this->assertSame(
            (int) AbuseCorpus::expect('reader-012'),
            $this->read($this->alphaOne, $onAlpha)->getStatusCode(),
            '🛑 §'.AbuseCorpus::defends('reader-012').': the grant outlived the role it was minted for',
        );

        /*
         * And only alpha: the role on beta is untouched, so is beta's counter,
         * and beta's grant is honoured as it was.
         */
        $this->read($this->betaHost, $onBeta)->assertOk();
    }

    /**
     * 🛑 "Logging out of project A leaves project B signed in."
     *
     * The per-origin design, observed from the reader's side. There is no
     * global reader logout and there cannot be one — which is the same fact
     * that made §8.12.10's handoff necessary.
     */
    public function test_logging_out_of_one_project_leaves_the_other_signed_in(): void
    {
        $this->actingAs($this->member);

        $onAlpha = $this->signIn($this->alphaOne);
        $onBeta = $this->signIn($this->betaHost);

        $this->read($this->alphaOne, $onAlpha)->assertOk();
        $this->read($this->betaHost, $onBeta)->assertOk();

        $logout = $this->postExactly("https://{$this->alphaOne}/_/auth/logout", $onAlpha);
        $logout->assertRedirect('/');

        /* Alpha is out… */
        $this->assertChallenged($this->read($this->alphaOne, $onAlpha));

        /* …and beta has not noticed. */
        $this->read($this->betaHost, $onBeta)->assertOk();
    }

    /**
     * 🛑 Signing out ends the session on a host served under a path, with no
     * `return`. The session was looked up through the mount `return`
     * matched, and `/` matches none there, so the cookie was cleared and the
     * handle went on reading for anyone who had copied it (RM-807, B21-8).
     */
    public function test_signing_out_on_a_prefixed_host_ends_the_session(): void
    {
        $this->actingAs($this->member);
        $prefixed = 'prefixed-'.bin2hex(random_bytes(3)).'.example';
        $this->customDomain($prefixed, $this->alpha, 'manual');
        Cache::flush();

        $cookies = self::cookiesOf(TestResponse::fromBaseResponse($this->completeHandoff($prefixed, '/manual/en/latest/')));
        $handle = [ReaderCookies::SESSION => $cookies[ReaderCookies::SESSION]];
        $this->assertSame(200, $this->getExactly("https://{$prefixed}/manual/en/latest/", $handle)->getStatusCode(), 'the control: the handle reads');

        $this->postExactly("https://{$prefixed}/_/auth/logout", $handle)->assertRedirect('/');

        $this->assertChallenged($this->getExactly("https://{$prefixed}/manual/en/latest/", $handle));
    }

    /**
     * 🛑 "A return URL supplied as a request parameter is ignored in favour of
     * the domain row."
     *
     * §8.12.10's one hard rule. The handoff endpoint is the only place in the
     * product that sends a reader from one registrable domain to another, so a
     * `return` parameter that could carry an origin would be an open redirect
     * with the dashboard's own authority behind it.
     */
    public function test_the_return_url_comes_from_the_domain_row(): void
    {
        $this->actingAs($this->member);

        $hostile = [
            'https://evil.example/',
            '//evil.example/',
            '/\\evil.example',
            'http://'.$this->alphaOne.'.evil.example/',
        ];

        foreach ($hostile as $attempt) {
            $response = $this->getExactly(
                'https://'.config('docup.origins.app').'/reader/handoff?'.http_build_query([
                    'domain' => Uuid::toText($this->domainIdFor($this->alphaOne)),
                    'challenge' => str_repeat('a', 43),
                    'return' => $attempt,
                ]),
            );

            $location = (string) $response->headers->get('Location');

            /*
             * 🛑 The origin is the domain row's, always. Asserted as a prefix
             * rather than by parsing, because what matters is the literal bytes
             * a browser will read as the origin.
             */
            $this->assertStringStartsWith(
                'https://'.$this->alphaOne.'/_/auth/callback?code=',
                $location,
                "🛑 a hostile return ({$attempt}) must not reach the Location header",
            );

            $this->assertStringNotContainsString('evil.example', $location);
        }
    }

    /**
     * 🛑 §8.12.23: a value given as a list is read as no value, on every leg
     * of the handoff that reads one. It is not cast to "Array", which PHP
     * raises as an error and Laravel answers with a 500.
     *
     * Without a domain or a challenge the handoff has nothing to mint for, so
     * it refuses. A return path given as a list is read as none, as an absent
     * one is: the reader goes back to the root.
     */
    public function test_a_value_given_as_a_list_is_read_as_none_on_every_leg(): void
    {
        $this->actingAs($this->member);

        $query = [
            'domain' => Uuid::toText($this->domainIdFor($this->alphaOne)),
            'challenge' => str_repeat('a', 43),
            'return' => '/en/latest/',
        ];
        $handoff = 'https://'.config('docup.origins.app').'/reader/handoff?';

        foreach (['domain', 'challenge'] as $name) {
            $this->assertNotFound($this->getExactly($handoff.http_build_query([$name => [$query[$name]]] + $query)));
        }

        $this->assertStringStartsWith(
            'https://'.$this->alphaOne.'/_/auth/callback?code=',
            (string) $this->getExactly($handoff.http_build_query(['return' => ['/en/latest/']] + $query))->headers->get('Location'),
            '🛑 the handoff, with a return path given as a list',
        );

        $start = $this->getExactly('https://'.$this->alphaOne.'/_/auth/start?'.http_build_query(['return' => ['/en/latest/']]));
        $this->assertSame(302, $start->getStatusCode(), '🛑 the start, with a return path given as a list');
        parse_str((string) parse_url((string) $start->headers->get('Location'), PHP_URL_QUERY), $next);
        $this->assertSame('/', $next['return'] ?? null);

        $signedIn = $this->signIn($this->alphaOne);
        $logout = TestResponse::fromBaseResponse($this->app->handle(
            Request::create("https://{$this->alphaOne}/_/auth/logout", 'POST', ['return' => ['/en/latest/']], $signedIn),
        ));

        $logout->assertRedirect('/');
        $this->assertChallenged($this->read($this->alphaOne, $signedIn));
    }

    /**
     * 🛑 The page the reader started from chooses the project. On a domain
     * with alpha at its root and beta under `/manual/`, a start from a beta
     * page is handed off for beta, and the callback signs the reader in to
     * beta.
     *
     * Every other domain here has one mount, so the root and the page the
     * reader started from resolve to the same project, and a handoff that
     * resolved the root instead would pass every other test. The callback
     * redeems the code against the project its own return path resolves to,
     * so a code minted for the root's project is refused there.
     */
    public function test_the_return_path_chooses_the_project_on_a_shared_domain(): void
    {
        $shared = 'shared-'.bin2hex(random_bytes(3)).'.example';
        $this->customDomain($shared, $this->alpha);

        DB::table('domain_mounts')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'domain_id' => $this->domainIdFor($shared),
            'project_id' => $this->beta->id,
            'path_prefix' => 'manual',
            'mode' => 'serve',
            'mount_exposure' => 'inherit',
            'position' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        Cache::flush();

        $this->actingAs($this->member);

        $callback = $this->completeHandoff($shared, '/manual/en/latest/');

        $this->assertSame(200, $callback->getStatusCode(), '🛑 the callback refused the code the handoff minted');
        $this->assertSame(
            $this->beta->id,
            DB::table('reader_handoff_codes')->where('domain_id', $this->domainIdFor($shared))->value('project_id'),
            '🛑 the handoff minted for the root project, not the page the reader started from',
        );
    }

    /**
     * 🛑 §8.9.3's hard 404 on the documentation origin's own endpoints. A host
     * the installation does not serve, or a path no mount on it covers, has
     * no session to start or end, and answering anything else would make
     * them a probe for which hostnames and paths exist.
     *
     * A logout naming a path no mount covers still clears every cookie and
     * goes where it was told: there is no session to end, and nothing to say.
     */
    public function test_the_start_and_logout_legs_refuse_what_no_mount_serves(): void
    {
        $unknown = 'nowhere-'.bin2hex(random_bytes(3)).'.example';
        $prefixed = 'prefixed-'.bin2hex(random_bytes(3)).'.example';
        $this->customDomain($prefixed, $this->alpha, 'manual');
        Cache::flush();

        $this->assertNotFound($this->getExactly("https://{$unknown}/_/auth/start?return=/en/latest/"));
        $this->assertNotFound($this->postExactly("https://{$unknown}/_/auth/logout"));
        $this->assertNotFound($this->getExactly("https://{$prefixed}/_/auth/start?return=/elsewhere/"));
        $this->assertSame(302, $this->getExactly("https://{$prefixed}/_/auth/start?return=/manual/en/latest/")->getStatusCode(), 'the control');

        $logout = $this->postExactly("https://{$prefixed}/_/auth/logout?return=/elsewhere/", [ReaderCookies::SESSION => 'a-handle-for-nothing']);

        $logout->assertRedirect('/elsewhere/');
        $this->assertEqualsCanonicalizing(
            ReaderCookies::documentationOrigin(),
            array_map(static fn (Cookie $cookie): string => $cookie->getName(), $logout->baseResponse->headers->getCookies()),
        );
    }

    /**
     * 🛑 A logout with no session, or one this origin does not know, is still
     * a logout: every cookie of §12.4 is expired, and the response is never
     * stored. Only a session the handle resolves is revoked.
     */
    public function test_a_logout_without_a_known_session_clears_every_cookie(): void
    {
        foreach (['no session cookie' => [], 'an unknown handle' => [ReaderCookies::SESSION => 'a-handle-for-nothing']] as $case => $cookies) {
            $logout = $this->postExactly("https://{$this->alphaOne}/_/auth/logout", $cookies);

            $this->assertSame(302, $logout->getStatusCode(), $case);
            $this->assertSame('/', $logout->headers->get('Location'), $case);
            $this->assertStringContainsString('no-store', (string) $logout->headers->get('Cache-Control'), $case);
            $this->assertStringContainsString('private', (string) $logout->headers->get('Cache-Control'), $case);
            $this->assertSame('Cookie', $logout->headers->get('Vary'), $case);
            $this->assertSame('noindex, nofollow', $logout->headers->get('X-Robots-Tag'), $case);

            foreach ($logout->baseResponse->headers->getCookies() as $cookie) {
                $this->assertTrue($cookie->isCleared(), "{$case}: {$cookie->getName()} is expired");
            }

            $this->assertCount(count(ReaderCookies::documentationOrigin()), $logout->baseResponse->headers->getCookies(), $case);
        }
    }

    /**
     * 🛑 RM-402: a 404 page's "Sign in" link carries no path, so that every
     * 404 page is the same bytes. The start leg then returns the reader to
     * the page the click came from, read from `Referer`, and only from this
     * origin's: another origin's page has no say in where a sign-in here
     * returns. A `return` given still wins.
     */
    public function test_with_no_return_the_start_leg_returns_to_the_page_on_this_origin_it_was_left_from(): void
    {
        $prefixed = 'prefixed-'.bin2hex(random_bytes(3)).'.example';
        $this->customDomain($prefixed, $this->alpha, 'manual');
        Cache::flush();

        $start = $this->startFrom("https://{$prefixed}/_/auth/start", "https://{$prefixed}/manual/en/latest/guide.html");

        $this->assertSame(302, $start->getStatusCode());
        $this->assertSame(
            '/manual/en/latest/guide.html',
            ReaderHandoffState::fromCookie(self::cookiesOf($start)[ReaderCookies::STATE] ?? '')?->returnPath,
        );

        // Another origin, another scheme or another port is no referrer: the
        // start leg falls back to `/`, which nothing on this host serves.
        foreach ([
            "https://{$this->alphaOne}/manual/en/latest/guide.html",
            "http://{$prefixed}/manual/en/latest/guide.html",
            "https://{$prefixed}:8443/manual/en/latest/guide.html",
            'not a url',
        ] as $elsewhere) {
            $this->assertNotFound($this->startFrom("https://{$prefixed}/_/auth/start", $elsewhere));
        }

        // A `return` given wins over the referrer.
        $this->assertNotFound(
            $this->startFrom("https://{$prefixed}/_/auth/start?return=/elsewhere/", "https://{$prefixed}/manual/en/latest/"),
        );
    }

    /**
     * 🛑 RM-496: starting sign-in again and again is ordinary (a reader goes
     * back to find a password, or opens three private tabs), so every start
     * redirects, and none is told its cookies are blocked. Every start is
     * private and never stored.
     */
    public function test_every_start_redirects_however_often_it_is_repeated(): void
    {
        $url = "https://{$this->alphaOne}/_/auth/start?return=/en/latest/";
        $cookies = [];

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $start = $this->getExactly($url, $cookies);

            $this->assertSame(302, $start->getStatusCode(), "attempt {$attempt}");
            $this->assertStringContainsString('no-store', (string) $start->headers->get('Cache-Control'));
            $this->assertStringContainsString('private', (string) $start->headers->get('Cache-Control'));
            $this->assertSame('Cookie', $start->headers->get('Vary'));
            $this->assertSame('noindex, nofollow', $start->headers->get('X-Robots-Tag'));

            $cookies = [ReaderCookies::STATE => self::cookiesOf($start)[ReaderCookies::STATE] ?? ''];
            $this->assertNotNull(ReaderHandoffState::fromCookie($cookies[ReaderCookies::STATE]));
        }
    }

    /**
     * 🛑 The handoff refuses with §8.12.23's 404 whatever it cannot resolve
     * to one project on one serving domain:
     *
     * - no signed-in user, which the `auth` middleware owns, so the
     *   controller is asked directly;
     * - a domain that does not exist, or whose host serves nothing yet;
     * - a path no mount on the domain covers;
     * - a project deleted between the routing snapshot's read and the
     *   handoff's own, the race its last check closes. The snapshot is read
     *   per request, so the deletion is made in that window.
     *
     * A minted redirect is private, never stored, and sends no `Referer`.
     */
    public function test_the_handoff_refuses_what_it_cannot_resolve(): void
    {
        $alphaOne = Uuid::toText($this->domainIdFor($this->alphaOne));

        $this->assertNotFound(TestResponse::fromBaseResponse(
            $this->app->make(HandoffController::class)(Request::create('/reader/handoff', 'GET', ['domain' => $alphaOne, 'challenge' => str_repeat('a', 43)])),
        ));

        $this->actingAs($this->member);

        $unverified = 'unverified-'.bin2hex(random_bytes(3)).'.example';
        $prefixed = 'prefixed-'.bin2hex(random_bytes(3)).'.example';
        $this->customDomain($unverified, $this->alpha, verified: false);
        $this->customDomain($prefixed, $this->alpha, 'manual');
        Cache::flush();

        $this->assertNotFound($this->handoff(['domain' => Uuid::toText(Uuid::v7())]));
        $this->assertNotFound($this->handoff(['domain' => Uuid::toText($this->domainIdFor($unverified))]));
        $this->assertNotFound($this->handoff(['domain' => Uuid::toText($this->domainIdFor($prefixed)), 'return' => '/elsewhere/']));

        $minted = $this->handoff(['domain' => $alphaOne]);

        $this->assertSame(302, $minted->getStatusCode(), 'the control');
        $this->assertStringContainsString('no-store', (string) $minted->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', (string) $minted->headers->get('Cache-Control'));
        // The dashboard's Inertia middleware adds its own name to the list.
        $this->assertContains('Cookie', array_map('trim', explode(',', (string) $minted->headers->get('Vary'))));
        $this->assertSame('noindex, nofollow', $minted->headers->get('X-Robots-Tag'));
        $this->assertSame('no-referrer', $minted->headers->get('Referrer-Policy'));

        $deleted = false;
        DB::connection()->beforeExecuting(function (string $query) use (&$deleted): void {
            if (! $deleted && str_starts_with($query, 'select * from `projects` where `projects`.`id` = ?')) {
                $deleted = true;
                DB::table('projects')->where('id', $this->alpha->id)->update(['deleted_at' => now()]);
            }
        });

        $this->assertNotFound($this->handoff(['domain' => $alphaOne]));
        $this->assertTrue($deleted, 'the deletion was made in the window');
    }

    /**
     * 🛑 A handoff code is single-use, and the second attempt is refused.
     *
     * §8.12.10's "single-use handoff code", which is what stops a code leaked
     * through a `Referer`, a browser history or a proxy log from being a
     * session. The latch is one atomic `UPDATE`; this is the test that it is
     * one and not a read followed by a write.
     */
    public function test_a_handoff_code_cannot_be_redeemed_twice(): void
    {
        $this->assertSame('already_used', AbuseCorpus::expect('reader-001'), 'RM-738: the corpus case this test proves');

        $this->actingAs($this->member);

        $handoff = $this->getExactly(
            'https://'.config('docup.origins.app').'/reader/handoff?'.http_build_query([
                'domain' => Uuid::toText($this->domainIdFor($this->alphaOne)),
                'challenge' => PkceChallenge::challengeFor($verifier = str_repeat('v', 43)),
                'return' => '/en/latest/',
            ]),
        );

        $callbackUrl = (string) $handoff->headers->get('Location');

        $state = (new ReaderHandoffState($verifier, '/en/latest/'))->toCookie();

        $first = $this->getExactly($callbackUrl, cookies: [ReaderCookies::STATE => $state]);
        $first->assertOk();

        /* The same code, the same verifier, a moment later. */
        $second = $this->getExactly($callbackUrl, cookies: [ReaderCookies::STATE => $state]);
        $this->assertNotFound($second);
    }

    /**
     * 🛑 The PKCE verifier is what binds a code to a browser, and a code
     * redeemed without it is refused.
     *
     * Without this, a leaked callback URL is a session. With it, the leak is
     * worthless to anybody who does not also hold the `__Host-` cookie on the
     * origin that started the handoff — which is the whole argument in
     * {@see PkceChallenge}.
     */
    public function test_a_code_without_its_verifier_is_refused(): void
    {
        $this->actingAs($this->member);

        $handoff = $this->getExactly(
            'https://'.config('docup.origins.app').'/reader/handoff?'.http_build_query([
                'domain' => Uuid::toText($this->domainIdFor($this->alphaOne)),
                'challenge' => PkceChallenge::challengeFor(str_repeat('v', 43)),
                'return' => '/en/latest/',
            ]),
        );

        $callbackUrl = (string) $handoff->headers->get('Location');

        /* Somebody else's verifier, correctly shaped. */
        $wrong = (new ReaderHandoffState(str_repeat('w', 43), '/en/latest/'))->toCookie();

        $this->assertNotFound(
            $this->getExactly($callbackUrl, cookies: [ReaderCookies::STATE => $wrong]),
        );

        /*
         * 🛑 And the code is spent (RM-490, reader-002 as amended). PKCE
         * protects a code only while the challenge is the reader's own, and
         * script on the documentation host can choose it, so a code in the
         * wrong browser is dead before that script can use it.
         */
        $right = (new ReaderHandoffState(str_repeat('v', 43), '/en/latest/'))->toCookie();

        $this->assertNotFound($this->getExactly($callbackUrl, cookies: [ReaderCookies::STATE => $right]));
    }

    /**
     * 🛑 RM-511: a code that matches nothing writes nothing. A made-up code
     * with a home-made state cookie wrote a permanent row into the
     * organisation's own audit chain on every request; a real code refused is
     * still recorded.
     */
    public function test_a_made_up_code_writes_no_audit_row(): void
    {
        $this->actingAs($this->member);

        $handoff = $this->getExactly(
            'https://'.config('docup.origins.app').'/reader/handoff?'.http_build_query([
                'domain' => Uuid::toText($this->domainIdFor($this->alphaOne)),
                'challenge' => PkceChallenge::challengeFor(str_repeat('v', 43)),
                'return' => '/en/latest/',
            ]),
        );
        $callbackUrl = (string) $handoff->headers->get('Location');
        $madeUp = (string) preg_replace('/([?&]code=)[^&]+/', '${1}'.str_repeat('m', 43), $callbackUrl);
        $this->assertNotSame($callbackUrl, $madeUp, 'the callback carries its code in the query');
        $cookie = (new ReaderHandoffState(str_repeat('v', 43), '/en/latest/'))->toCookie();

        $before = DB::table('audit_events')->where('action', 'reader.handoff.refused')->count();

        $this->assertNotFound($this->getExactly($madeUp, cookies: [ReaderCookies::STATE => $cookie]));
        $this->assertSame($before, DB::table('audit_events')->where('action', 'reader.handoff.refused')->count());

        $wrong = (new ReaderHandoffState(str_repeat('w', 43), '/en/latest/'))->toCookie();
        $this->assertNotFound($this->getExactly($callbackUrl, cookies: [ReaderCookies::STATE => $wrong]));
        $this->assertSame($before + 1, DB::table('audit_events')->where('action', 'reader.handoff.refused')->count());
    }

    /**
     * 🛑 reader-025 (RM-490): a code that reaches the callback with no state
     * cookie is spent there, and every step of the handoff tells the browser
     * to drop the window's opener.
     */
    public function test_a_code_without_a_state_cookie_is_spent(): void
    {
        $this->actingAs($this->member);

        $handoff = $this->getExactly(
            'https://'.config('docup.origins.app').'/reader/handoff?'.http_build_query([
                'domain' => Uuid::toText($this->domainIdFor($this->alphaOne)),
                'challenge' => PkceChallenge::challengeFor(str_repeat('v', 43)),
                'return' => '/en/latest/',
            ]),
        );
        $this->assertSame('same-origin', $handoff->headers->get('Cross-Origin-Opener-Policy'));

        $callbackUrl = (string) $handoff->headers->get('Location');
        $bare = $this->getExactly($callbackUrl);
        $this->assertSame('same-origin', $bare->headers->get('Cross-Origin-Opener-Policy'));

        $right = (new ReaderHandoffState(str_repeat('v', 43), '/en/latest/'))->toCookie();
        $this->assertSame(
            (int) AbuseCorpus::expect('reader-025'),
            $this->getExactly($callbackUrl, cookies: [ReaderCookies::STATE => $right])->getStatusCode(),
        );
    }

    /**
     * 🛑 The decision header says a member was admitted, not that the project
     * was public.
     *
     * §20.3's log and §8.12.25's simulator both key off *why* a reader was
     * admitted, and the header is how that is observable from outside — the
     * only way the wiring can be checked in production.
     */
    public function test_a_member_read_is_recorded_as_a_member_read(): void
    {
        $this->actingAs($this->member);

        $cookies = $this->signIn($this->alphaOne);
        $response = $this->read($this->alphaOne, $cookies);

        $response->assertOk();
        $response->assertHeader(ReaderGate::DECISION_HEADER, 'allow:allowed;by=binding');

        /* 🛑 And privately cached, because the reader needed a credential. */
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertNull($response->headers->get('Cache-Tag'));
    }

    // ---------------------------------------------------------------- fixtures

    /**
     * Run §8.12.10's three requests and return the cookies the reader ends up
     * with.
     *
     * @return array<string, string>
     */
    private function signIn(string $host): array
    {
        $callback = $this->completeHandoff($host);

        $cookies = self::cookiesOf(TestResponse::fromBaseResponse($callback));

        /* One read, so a grant is minted and the caller holds the full set. */
        $read = $this->read($host, $cookies);

        return array_merge($cookies, self::cookiesOf($read));
    }

    /** Steps 1–3 of the handoff, returning the callback's raw response. */
    private function completeHandoff(string $host, string $returnPath = '/en/latest/'): Response
    {
        $start = $this->getExactly("https://{$host}/_/auth/start?return={$returnPath}");

        $location = (string) $start->headers->get('Location');
        $state = self::cookiesOf($start)[ReaderCookies::STATE] ?? '';

        $handoff = $this->getExactly($location);

        return $this->app->handle(self::requestFor(
            (string) $handoff->headers->get('Location'),
            'GET',
            [ReaderCookies::STATE => $state],
        ));
    }

    /**
     * @param  array<string, string>  $cookies
     * @return TestResponse<Response>
     */
    private function read(string $host, array $cookies = []): TestResponse
    {
        return $this->getExactly("https://{$host}/en/latest/", cookies: $cookies);
    }

    /**
     * @param  array<string, string>  $cookies
     * @return TestResponse<Response>
     */
    private function getExactly(string $url, array $cookies = []): TestResponse
    {
        return TestResponse::fromBaseResponse(
            $this->app->handle(self::requestFor($url, 'GET', $cookies)),
        );
    }

    /**
     * @param  array<string, string>  $cookies
     * @return TestResponse<Response>
     */
    private function postExactly(string $url, array $cookies = []): TestResponse
    {
        return TestResponse::fromBaseResponse(
            $this->app->handle(self::requestFor($url, 'POST', $cookies)),
        );
    }

    /** @return TestResponse<Response> */
    private function startFrom(string $url, string $referer): TestResponse
    {
        $request = Request::create($url, 'GET');
        $request->headers->set('Referer', $referer);

        return TestResponse::fromBaseResponse($this->app->handle($request));
    }

    /** @param  array<string, string>  $cookies */
    private static function requestFor(string $url, string $method, array $cookies): Request
    {
        return Request::create($url, $method, [], $cookies);
    }

    /**
     * The cookies a response sets, as a name => value map.
     *
     * 🛑 Expired cookies are **dropped** rather than carried as empty strings,
     * so a logout's `Set-Cookie` expiries do not read as credentials in the
     * next request.
     *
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

    /**
     * §8.12.23 case (a): this project's credential was presented and refused.
     *
     * @param  TestResponse<Response>  $response
     */
    private function assertChallenged(TestResponse $response): void
    {
        $this->assertSame((int) AbuseCorpus::expect('reader-021'), $response->getStatusCode(), '🛑 §8.12.23 (a): a refused credential of this project is challenged');
        $this->assertNotNull($response->headers->get('WWW-Authenticate'));
    }

    /** @param  TestResponse<Response>  $response */
    private function assertNotFound(TestResponse $response): void
    {
        $this->assertSame(
            404,
            $response->getStatusCode(),
            '🛑 §8.12.23 makes 404 the default for an unauthorised resource',
        );
    }

    /** @return array{0: Project, 1: ProjectVersion} */
    private function makeProject(string $slug): array
    {
        $project = Project::query()->create([
            'slug' => $slug,
            'name' => $slug,
            'visibility' => 'public',
        ]);

        $version = new ProjectVersion;
        $version->forceFill([
            'organisation_id' => $this->organisation->id,
            'project_id' => $project->id,
            'slug' => 'latest',
            'kind' => 'channel',
            'language' => 'en',
            'visibility' => 'public',
        ])->save();

        $project->forceFill(['default_version_id' => $version->id])->save();

        $archive = (new ArchiveWriter)
            ->add('html/index.html', "<!doctype html><html><head></head><body>{$slug}</body></html>\n")
            ->toTarGz($this->fixtures.'/'.$slug.'.tar.gz');

        /** @var Publisher $publisher */
        $publisher = app(Publisher::class);
        $publisher->publishUpload($version, $archive);

        return [$project, $version];
    }

    private function customDomain(string $host, Project $project, string $prefix = '', bool $verified = true): void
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
            'project_id' => $project->id,
            'path_prefix' => $prefix,
            'mode' => 'serve',
            'mount_exposure' => 'inherit',
            'position' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** @return string raw 16 bytes */
    /**
     * The handoff, signed in as whoever the test acts as, for the given
     * values over a well-formed challenge and the root project's path.
     *
     * @param  array<string, string>  $query
     * @return TestResponse<Response>
     */
    private function handoff(array $query): TestResponse
    {
        return $this->getExactly(
            'https://'.config('docup.origins.app').'/reader/handoff?'.http_build_query($query + ['challenge' => str_repeat('a', 43), 'return' => '/en/latest/']),
        );
    }

    private function domainIdFor(string $host): string
    {
        return (string) DB::table('domains')->where('host', $host)->value('id');
    }

    private function grant(User $user, Project $project, Role $role): void
    {
        DB::table('role_assignments')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'subject_type' => 'user',
            'subject_id' => $user->id,
            'scope_type' => 'project',
            'scope_id' => $project->id,
            'role' => $role->value,
            'source' => 'manual',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
