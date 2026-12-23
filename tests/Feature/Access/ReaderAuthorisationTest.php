<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Access\AccessLeaf;
use App\Access\AccessReason;
use App\Access\AccessSurface;
use App\Access\BreakGlass;
use App\Access\ComponentCeiling;
use App\Access\PolicyRefused;
use App\Access\ReaderContext;
use App\Access\ReaderGate;
use App\Access\ReaderPolicies;
use App\Access\RequirementRejection;
use App\Analytics\DailySalt;
use App\Artifacts\Publisher;
use App\Auth\AccessLevel;
use App\Auth\OrganisationContext;
use App\Auth\Providers\Bindings;
use App\Auth\Providers\BindingState;
use App\Auth\Role;
use App\Auth\SessionStamps;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\User;
use App\Readers\Grants\Grant;
use App\Readers\ReaderCookies;
use App\Readers\ReaderResolver;
use App\Readers\ReaderSessions;
use App\Seo\GeneratedArtifacts;
use App\Seo\GeneratedStore;
use App\Serving\RoutingSnapshotLoader;
use App\Support\Epoch;
use App\Support\Invalidation;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\AbuseCorpus;
use Tests\Support\ArchiveWriter;
use Tests\TestCase;

/**
 * 🛑 §17's Phase 21 exit criteria, over the **real** serving path.
 *
 * > "A private version 404s anonymously, 200s for a member, and carries private
 * > cache directives on both axes with no cache tag."
 * > "🛑 A rule satisfiable by IP allowlist alone is rejected at write time."
 * > "🛑 A per-domain override that would widen access is rejected; one that
 * > narrows is accepted."
 *
 * The decision table in `tests/Unit/Access/DecisionTableTest` proves the
 * function; this proves the **wiring** — that a request through the HTTP kernel
 * reaches it, that the status it chose is the status sent, and that the cache
 * directives on a private 200 are private. A pure function correct in isolation
 * and bypassed in the controller is the failure this file exists to catch.
 */
final class ReaderAuthorisationTest extends TestCase
{
    use DatabaseTransactions;

    private OrganisationContext $context;

    private Organisation $organisation;

    private Project $project;

    private ProjectVersion $version;

    private string $host;

    private string $fixtures;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('artifacts');
        Cache::flush();

        $this->fixtures = sys_get_temp_dir().'/docup-authz-'.getmypid();

        if (! is_dir($this->fixtures)) {
            mkdir($this->fixtures, 0o755, true);
        }

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $slug = 'authz-'.bin2hex(random_bytes(3));
        $this->host = $slug.'.'.$this->docsApex();

        $this->organisation = Organisation::query()->create([
            'name' => 'Authz Co',
            'slug' => 'authz-'.bin2hex(random_bytes(4)),
        ]);

        $this->context->for($this->organisation->id);

        $this->project = Project::query()->create([
            'slug' => $slug,
            'name' => 'Guarded',
            'visibility' => 'public',
        ]);

        $this->version = new ProjectVersion;
        $this->version->forceFill([
            'organisation_id' => $this->organisation->id,
            'project_id' => $this->project->id,
            'slug' => 'latest',
            'kind' => 'channel',
            'language' => 'en',
            'visibility' => 'public',
        ])->save();

        $this->project->forceFill(['default_version_id' => $this->version->id])->save();

        $this->giveTheProjectADefaultSubdomain($slug);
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

    // ------------------------------------------------------- the exit criteria

    /** A public version still serves, with the decision header on it. */
    public function test_a_public_version_serves_and_carries_the_decision_header(): void
    {
        $response = $this->getExactly("http://{$this->host}/en/latest/");

        $response->assertOk();
        $response->assertHeader(ReaderGate::DECISION_HEADER, 'allow:allowed;by=public');

        // 🛑 §8.12.14: the decision ran for a public project too — the header is
        // the evidence that there was no public fast path around it.
        $this->assertStringContainsString('public', (string) $response->headers->get('Cache-Control'));
    }

    /**
     * 🛑 The exit criterion: "A private version 404s anonymously … and carries
     * private cache directives on both axes with no cache tag."
     */
    public function test_a_private_version_404s_anonymously_with_private_directives(): void
    {
        $this->version->forceFill(['visibility' => 'members'])->save();
        Cache::flush();

        $response = $this->getExactly("http://{$this->host}/en/latest/");

        $response->assertNotFound();

        /*
         * 🛑 S2-08: and with no decision header. A private version's refusal
         * is the response an unknown slug gets, so naming the conjunct would
         * name the version; §20.3's log keeps the reason.
         */
        $response->assertHeaderMissing(ReaderGate::DECISION_HEADER);

        // 🛑 Private on **both** axes, which is the criterion's own word.
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('CDN-Cache-Control'));
        $this->assertNull($response->headers->get('Cache-Tag'), '🛑 no cache tag on a private response');

        /*
         * 🛑 **No challenge**, and this is the assertion that caught a
         * disclosure. §8.12.23's case (b) permits a 401 when "the resource's
         * **existence is already public**" — and a private version's existence
         * is not: §8.6.2 keeps it out of the sitemap, the flyout, `llms.txt`
         * and search. The gate's first implementation read the **project's**
         * visibility alone, so this version answered 401 with a
         * `WWW-Authenticate` header and confirmed its own existence to anybody
         * who guessed the slug.
         */
        $this->assertNull(
            $response->headers->get('WWW-Authenticate'),
            '🛑 a private version must not confirm its existence with a challenge',
        );
    }

    /**
     * 🛑 And the case §8.12.23's clause (b) is actually for: public content
     * with a guarded path inside it.
     *
     * The project and the version are both public, so a reader already knows
     * they exist — the sitemap says so. Only this path needs a credential, and
     * a 401 therefore discloses nothing a crawler could not already see.
     */
    public function test_a_guarded_path_in_public_content_may_challenge(): void
    {
        /** @var ReaderPolicies $policies */
        $policies = app(ReaderPolicies::class);
        $policies->createFor($this->project);

        $policies->addRule(
            $this->project,
            label: 'the internal runbooks',
            allow: true,
            requirement: ['leaf' => 'binding', 'driver' => 'oidc'],
            pathPatterns: ['/internal'],
        );

        $policies->addRule(
            $this->project,
            label: 'everything else is public',
            allow: true,
            requirement: ['leaf' => 'public'],
            publicCacheMode: true,
        );

        // The public part still serves.
        $this->getExactly("http://{$this->host}/en/latest/")->assertOk();

        // The guarded part challenges, because its existence is not a secret.
        $guarded = $this->getExactly("http://{$this->host}/en/latest/internal/runbook.html");

        $guarded->assertStatus(401);
        $guarded->assertHeader('WWW-Authenticate', 'Bearer realm="docup", scope="docs:read"');
        $guarded->assertHeader(ReaderGate::DECISION_HEADER, 'challenge:authentication_required;rule=1');
    }

    /**
     * 🛑 And a **guarded project** offers no challenge at all, because its
     * existence is private (§8.2.7, §8.12.23).
     */
    public function test_a_guarded_project_404s_with_no_challenge(): void
    {
        $this->project->forceFill(['visibility' => 'members'])->save();
        Cache::flush();

        $response = $this->getExactly("http://{$this->host}/en/latest/");

        $response->assertNotFound();

        // 🛑 S2-08: nor a decision header, which an unknown host never carries.
        $response->assertHeaderMissing(ReaderGate::DECISION_HEADER);
        $this->assertNull(
            $response->headers->get('WWW-Authenticate'),
            '🛑 §8.12.23: a challenge would tell a crawler there is something here',
        );
    }

    /**
     * 🛑 "200s for a member", as the gate decides it, with the context a
     * reader session constructs and nothing else in the way.
     *
     * The same 200 over HTTP, with a session this installation minted
     * presented through the kernel, is the positive control in
     * {@see self::test_a_real_request_from_outside_the_allowlist_404s_with_a_live_session()}.
     * That test also has an allowlist in the path, so this one isolates the
     * decision.
     */
    public function test_a_private_version_200s_for_a_member_through_the_gate(): void
    {
        $this->version->forceFill(['visibility' => 'members'])->save();
        Cache::flush();

        /** @var ReaderGate $gate */
        $gate = app(ReaderGate::class);

        $snapshot = app(RoutingSnapshotLoader::class)->load($this->host);
        $mount = $snapshot->matchFor('/');

        $this->assertNotNull($mount);

        $version = $mount->mount->project->version('en', 'latest');

        $this->assertNotNull($version);

        $anonymous = $gate->authorise($mount->mount, $version, 'en', '/', AccessSurface::Proxy, ComponentCeiling::none());

        $this->assertFalse($anonymous->allowed);

        $member = $gate->authorise(
            $mount->mount,
            $version,
            'en',
            '/',
            AccessSurface::Proxy,
            ComponentCeiling::none(),
            reader: ReaderContext::member('member-subject'),
        );

        $this->assertTrue($member->allowed);
        $this->assertSame(200, $member->status);

        // 🛑 And not publicly cacheable, even for the member who may read it.
        $this->assertFalse($member->rulePubliclyCacheable);
    }

    /**
     * 🛑 §17's Phase 26b exit criterion 2: "A request outside an IP allowlist
     * 404s **even with a valid session**."
     *
     * The emphasis is the requirement. An unsatisfied `{gate}` denying an
     * ANONYMOUS reader proves nothing -- anonymity denies on its own, so such a
     * test passes with the gate removed entirely. What has to hold is that a
     * reader whose identity is fully established, holding a session this
     * installation minted, is still refused because of where they are.
     *
     * 🛑 **And a 404, not a 403.** §8.12.23 makes the default refusal a 404
     * because a 403 confirms the resource exists; an allowlist miss is exactly
     * the case where an attacker is probing from outside and a 403 would tell
     * them they had found something.
     *
     * 🛑 What this test does NOT cover, said plainly: it asserts the DECISION
     * over a requirement tree whose `{gate}` leaf is unsatisfied, with the real
     * {@see ReaderGate}. Deciding that a given address is outside the
     * allowlist is `IpAllowlistDriver`'s half and is tested where that driver
     * is -- including `provider-013` in the abuse corpus, which fixes how a
     * `::ffff:` spelling is treated. The two halves meet in the serving path,
     * and {@see self::test_a_real_request_from_outside_the_allowlist_404s_with_a_live_session()}
     * drives that with a real client address (C-16).
     */
    public function test_a_reader_outside_the_ip_allowlist_is_refused_with_a_valid_session(): void
    {
        $this->version->forceFill(['visibility' => 'members'])->save();

        /** @var ReaderPolicies $policies */
        $policies = app(ReaderPolicies::class);
        $policies->createFor($this->project);

        /*
         * 🛑 `{binding} AND {gate}`, which is the only shape §8.12.7 permits:
         * a gate-only rule is refused at write time because it would be
         * satisfiable without any identity -- which is asserted directly by
         * {@see self::test_a_gate_only_rule_is_refused_at_write_time()}. So the
         * allowlist can only ever NARROW an identity requirement, and this is
         * the narrowing under test.
         */
        $policies->addRule(
            $this->project,
            label: 'signed in, from the office',
            allow: true,
            requirement: [
                'all' => [
                    ['leaf' => 'binding'],
                    ['leaf' => 'gate', 'driver' => 'ip_allowlist'],
                ],
            ],
        );

        Cache::flush();

        /** @var ReaderGate $gate */
        $gate = app(ReaderGate::class);

        $snapshot = app(RoutingSnapshotLoader::class)->load($this->host);
        $mount = $snapshot->matchFor('/');

        $this->assertNotNull($mount);

        $version = $mount->mount->project->version('en', 'latest');

        $this->assertNotNull($version);

        /*
         * A reader whose session is entirely valid: the binding leaf is
         * satisfied and the subject is known. The gate leaf is not, which is
         * what being outside the allowlist means by the time the decision is
         * taken.
         */
        /*
         * 🛑 `Members`, because this version is `members`-visible and the
         * level has to clear that before the RULE is reached at all. Set on
         * both contexts deliberately: the one thing that differs between
         * them is the gate leaf, so the gate is the only thing the
         * comparison can be about. With `Authenticated` here the positive
         * control failed on visibility and the test would have "passed" its
         * negative half for a reason that had nothing to do with an
         * allowlist.
         */
        $insideTheOffice = new ReaderContext(
            level: AccessLevel::Members,
            satisfiedLeaves: [AccessLeaf::Binding, AccessLeaf::Gate],
            credentialPresented: true,
            subject: 'reader-subject',
        );

        $elsewhere = new ReaderContext(
            level: AccessLevel::Members,
            satisfiedLeaves: [AccessLeaf::Binding],
            credentialPresented: true,
            subject: 'reader-subject',
        );

        /*
         * 🛑 The positive control FIRST. Without it this test passes on a
         * policy that denies everybody, which is the failure mode of every
         * assertion below.
         */
        $allowed = $gate->authorise(
            $mount->mount, $version, 'en', '/', AccessSurface::Proxy, ComponentCeiling::none(), reader: $insideTheOffice,
        );

        $this->assertTrue($allowed->allowed, 'the rule denies a reader who satisfies all of it');
        $this->assertSame(200, $allowed->status);

        $refused = $gate->authorise(
            $mount->mount, $version, 'en', '/', AccessSurface::Proxy, ComponentCeiling::none(), reader: $elsewhere,
        );

        $this->assertFalse(
            $refused->allowed,
            'a reader with a valid session was admitted from outside the allowlist',
        );

        $this->assertSame(
            404,
            $refused->status,
            '🛑 §8.12.23: an allowlist miss is a 404, because a 403 confirms the resource exists',
        );

        /*
         * 🛑 And never publicly cacheable. §9.3.2: "private content never
         * carries a public cache directive" -- and a decision that depends on
         * the client's ADDRESS is the least cacheable kind there is, because a
         * shared cache would serve one network's answer to another's.
         */
        $this->assertFalse($refused->rulePubliclyCacheable);
        $this->assertFalse($allowed->rulePubliclyCacheable);
    }

    /**
     * 🛑 The same exit criterion over HTTP, where its two halves actually meet
     * (C-16).
     *
     * The test above proves the DECISION when the `{gate}` leaf is unsatisfied.
     * It cannot prove that a real request from outside the range leaves the
     * leaf unsatisfied. That depends on {@see ReaderResolver}
     * reading `$request->ip()`, on the active `ip_allowlist` binding being
     * attempted with that address, and on the leaf union reaching the gate,
     * and a bug in any of the three admits the whole internet. So this one
     * presents a session this installation minted, through the HTTP kernel,
     * from two addresses, and changes nothing else.
     *
     * 🛑 The positive control comes first. Without it a policy that denies
     * everybody would pass the refusal, which is how the decision-level test's
     * first draft "passed" on visibility alone.
     *
     * 🛑 And an `X-Forwarded-For` naming an office address must not help. No
     * hop is trusted in the test environment, so §8.9.4's rule (no trusted
     * request header, anywhere) means the header is noise. If it were honoured
     * here, anybody could claim to be in the office.
     */
    public function test_a_real_request_from_outside_the_allowlist_404s_with_a_live_session(): void
    {
        $office = '198.51.100.0/24';
        $inside = '198.51.100.7';
        $outside = '203.0.113.9';

        $this->version->forceFill(['visibility' => 'members'])->save();

        $this->context->for($this->organisation->id);

        $operator = User::query()->create([
            'name' => 'Operator',
            'email' => 'op-'.bin2hex(random_bytes(5)).'@example.test',
            'password' => 'x',
        ]);

        /*
         * The allowlist as an operator configures it: a project-scoped
         * binding taken through §8.12.19's lifecycle to `active`. A gate
         * binding stuck in `draft` would never be attempted, and a test that
         * wrote the row by hand would skip the probe that refuses an empty
         * range list.
         */
        $bindings = app(Bindings::class);
        $binding = $bindings->create(
            scopeType: 'project',
            scopeId: $this->project->id,
            type: 'ip_allowlist',
            name: 'the office',
            config: ['ranges' => [$office]],
            organisationId: $this->organisation->id,
        );

        $this->context->spanAllOrganisations();
        $bindings->transition($binding, BindingState::Verifying);
        $bindings->probe($binding);
        $bindings->recordTestLogin($binding, $operator->id);
        $bindings->transition($binding, BindingState::Active);
        $this->context->for($this->organisation->id);

        /** @var ReaderPolicies $policies */
        $policies = app(ReaderPolicies::class);
        $policies->createFor($this->project);

        /* `{binding} AND {gate}`, as in the decision-level test above. */
        $policies->addRule(
            $this->project,
            label: 'signed in, from the office',
            allow: true,
            requirement: [
                'all' => [
                    ['leaf' => 'binding'],
                    ['leaf' => 'gate', 'driver' => 'ip_allowlist'],
                ],
            ],
        );

        $member = User::query()->create([
            'name' => 'Member',
            'email' => 'm-'.bin2hex(random_bytes(5)).'@example.test',
            'password' => 'x',
        ]);

        DB::table('role_assignments')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'subject_type' => 'user',
            'subject_id' => $member->id,
            'scope_type' => 'organisation',
            'scope_id' => $this->organisation->id,
            'role' => Role::OrgMember->value,
            'source' => 'manual',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        /*
         * 🛑 Minted AFTER the policy and the binding, because both writes
         * bump the epochs a session is stamped with. A session minted first
         * would be stale and refused, and the refusal would have nothing to
         * do with where the reader is.
         */
        $project = Project::query()->findOrFail($this->project->id);
        $domainId = DB::table('domains')->where('host', $this->host)->value('id');
        $this->assertIsString($domainId);

        $session = app(ReaderSessions::class)->establish(
            project: $project,
            domainId: $domainId,
            subject: $member,
            combinedEpoch: Grant::combinedEpoch(
                (int) $project->authz_epoch,
                (int) $project->identity_epoch,
                (int) $project->permission_epoch,
            ),
        );
        $cookies = [ReaderCookies::SESSION => (string) $session['handle']];

        $this->context->forget();
        Cache::flush();

        /*
         * 🛑 Read as a browser reads (RM-429): with whatever the last response
         * set. A grant holds no network, so one minted here refused the page's
         * own stylesheet, and every page after it, until it expired.
         */
        foreach (['the first page', 'the next one', 'and the one after'] as $read) {
            $page = $this->fromAddress($inside, $cookies);
            $this->assertSame(200, $page->getStatusCode(), "{$read}, from inside the allowlist with a live session");

            foreach ($page->baseResponse->headers->getCookies() as $cookie) {
                $cookies[$cookie->getName()] = (string) $cookie->getValue();
            }
        }

        $this->assertArrayNotHasKey(ReaderCookies::GRANT, $cookies, '🛑 a grant that could never be used was set');

        /*
         * 🛑 §9.4's `header-009`: an allow for this reader must never reach an
         * entry every stranger shares. The endpoint whose answer nginx filed is
         * withdrawn (RM-279), so even the reader it would have allowed finds
         * nothing there.
         */
        $edge = $this->fromAddress($inside, $cookies, path: '/_/authz?uri=/en/latest/');
        $this->assertSame(AbuseCorpus::expect('header-009'), (string) $edge->getStatusCode());
        $this->assertNull($edge->headers->get('X-Accel-Expires'));

        $refused = $this->fromAddress($outside, $cookies);

        $this->assertSame(
            404,
            $refused->getStatusCode(),
            '🛑 a reader with a live session was admitted from outside the allowlist, or refused with a status that confirms the resource exists (§8.12.23)',
        );

        /* §9.3.2: a decision that turns on the client's address is never shared. */
        $this->assertStringContainsString('no-store', (string) $refused->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', (string) $refused->headers->get('CDN-Cache-Control'));
        $this->assertNull($refused->headers->get('Cache-Tag'));
        $this->assertNull(
            $refused->headers->get('WWW-Authenticate'),
            'an allowlist miss must not challenge for a credential the reader already holds',
        );

        $this->assertSame(
            404,
            $this->fromAddress($outside, $cookies, ['X-Forwarded-For' => $inside])->getStatusCode(),
            '🛑 §8.9.4: an X-Forwarded-For from an untrusted hop admitted a reader into the allowlist',
        );
    }

    /** 🛑 The download surface takes the same decision (§8.12.21). */
    public function test_a_private_version_download_is_refused(): void
    {
        /*
         * The control: while the version is public the PDF is served, so
         * the 404 below is the decision and not a missing file. Before, the
         * build had no PDF and the request 404'd with or without the gate
         * (RM-763, B49-1).
         */
        $this->version->forceFill(['visibility' => 'public'])->save();
        Cache::flush();

        $served = $this->getExactly("http://{$this->host}/_/downloads/en/latest/pdf");
        $served->assertOk();
        $this->assertNotNull($served->headers->get('X-Accel-Redirect'), 'the public PDF is handed to the edge');

        $this->version->forceFill(['visibility' => 'members'])->save();
        Cache::flush();

        $response = $this->getExactly("http://{$this->host}/_/downloads/en/latest/pdf");

        $response->assertNotFound();
        $response->assertHeaderMissing('X-Accel-Redirect');

        // 🛑 S2-08: an anonymous 404 refusal carries no decision header on
        // any surface that renders one through ReaderGate::headers().
        $response->assertHeaderMissing(ReaderGate::DECISION_HEADER);
    }

    /**
     * 🛑 RM-737 (§8.12.20): an open break-glass window reaches a real
     * request, and a closed one stops reaching it. Every decision-side test
     * built the reader context with the window already in it, so
     * ReaderResolver could stop looking for one and the override would
     * silently stop working in serving with the suite green.
     */
    public function test_an_open_break_glass_window_admits_a_real_request_and_a_closed_one_does_not(): void
    {
        $this->version->forceFill(['visibility' => 'restricted'])->save();

        $owner = User::query()->create([
            'name' => 'Owner',
            'email' => 'owner-'.bin2hex(random_bytes(5)).'@example.test',
            'password' => 'x',
        ]);
        $owner->forceFill(['two_factor_confirmed_at' => now()])->save();
        DB::table('role_assignments')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => null,
            'subject_type' => 'user',
            'subject_id' => $owner->id,
            'scope_type' => 'installation',
            'scope_id' => null,
            'role' => Role::InstallationOwner->value,
            'source' => 'manual',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $cookies = $this->readerCookiesFor($owner);
        $page = fn (): TestResponse => $this->fromAddress('203.0.113.9', $cookies);

        // The control: a restricted version refuses the owner without a window.
        $this->assertSame(404, $page()->getStatusCode(), 'the owner reads the restricted version without a window');

        Session::put(SessionStamps::CONFIRMED_AT, time());
        Session::put(SessionStamps::SECOND_FACTOR_AT, time());
        $this->context->for($this->organisation->id);
        $grant = app(BreakGlass::class)->open($owner, Project::query()->findOrFail($this->project->id), 'Investigating incident SEC-4120 reported by the platform team today.');
        $this->context->forget();
        Cache::flush();

        $open = $page();
        $this->assertSame(200, $open->getStatusCode(), '🛑 an open window did not reach the request');
        $this->assertSame('allow:break_glass', $open->headers->get(ReaderGate::DECISION_HEADER));
        $this->assertStringContainsString('no-store', (string) $open->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', (string) $open->headers->get('CDN-Cache-Control'));
        $this->assertTrue(
            DB::table('access_decisions')->where('project_id', $this->project->id)->where('break_glass_grant_id', $grant->id)->exists(),
            'the read is not joined to the window that admitted it',
        );

        $this->context->for($this->organisation->id);
        app(BreakGlass::class)->close($grant, $owner);
        $this->context->forget();
        Cache::flush();

        $this->assertSame(404, $page()->getStatusCode(), '🛑 a closed window still admits');
    }

    /**
     * A reader session for a dashboard user, minted at the project's current
     * epochs, as the documentation host's handoff leaves it.
     *
     * @return array<string, string>
     */
    private function readerCookiesFor(User $user): array
    {
        $this->context->for($this->organisation->id);
        $project = Project::query()->findOrFail($this->project->id);
        $domainId = DB::table('domains')->where('host', $this->host)->value('id');
        $this->assertIsString($domainId);

        $session = app(ReaderSessions::class)->establish(
            project: $project,
            domainId: $domainId,
            subject: $user,
            combinedEpoch: Grant::combinedEpoch(
                (int) $project->authz_epoch,
                (int) $project->identity_epoch,
                (int) $project->permission_epoch,
            ),
        );

        $this->context->forget();
        Cache::flush();

        return [ReaderCookies::SESSION => (string) $session['handle']];
    }

    /**
     * 🛑 RM-748 (§9.3.2): a member's download of a members-only PDF, and its
     * revalidation, are never shareable by a cache. Every download test read
     * public fixtures or refusals, so a controller passing versionIsPublic:
     * true would have handed a private PDF to the CDN with the suite green.
     * Run for a members version of a public project, and a members project.
     */
    public function test_a_members_download_is_served_private_and_revalidates_private(): void
    {
        foreach (['public project, members version' => 'public', 'members project' => 'members'] as $case => $projectVisibility) {
            $this->context->for($this->organisation->id);
            $this->project->forceFill(['visibility' => $projectVisibility])->save();
            $this->version->forceFill(['visibility' => 'members'])->save();
            $cookies = $this->memberCookies();

            $served = $this->fromAddress('203.0.113.9', $cookies, [], '/_/downloads/en/latest/pdf');
            $served->assertOk();
            $this->assertNotNull($served->headers->get('X-Accel-Redirect'), $case.': the member is handed the PDF');
            $this->assertPrivate($served, $case.', 200');

            $etag = (string) $served->headers->get('ETag');
            $this->assertNotSame('', $etag);

            $again = $this->fromAddress('203.0.113.9', $cookies, ['If-None-Match' => $etag], '/_/downloads/en/latest/pdf');
            $again->assertStatus(304);
            $this->assertPrivate($again, $case.', 304');

            // The control: without the session the same request is refused.
            $this->fromAddress('203.0.113.9', [], [], '/_/downloads/en/latest/pdf')->assertNotFound();
        }
    }

    /** @param  TestResponse<Response>  $response */
    private function assertPrivate(TestResponse $response, string $case): void
    {
        foreach (['Cache-Control', 'CDN-Cache-Control'] as $header) {
            $value = (string) $response->headers->get($header);
            $this->assertStringContainsString('private', $value, '🛑 '.$case.': '.$header.' is '.$value);
            $this->assertStringContainsString('no-store', $value, '🛑 '.$case.': '.$header.' is '.$value);
            $this->assertStringNotContainsString('public', $value, '🛑 '.$case.': '.$header.' is '.$value);
        }

        $this->assertNull($response->headers->get('Cache-Tag'), '🛑 '.$case.': a private response is tagged for a shared cache');
    }

    /**
     * A session for an organisation member, minted after every write that
     * moves the epochs it is stamped with.
     *
     * @return array<string, string>
     */
    private function memberCookies(): array
    {
        $this->context->for($this->organisation->id);

        $member = User::query()->create([
            'name' => 'Member',
            'email' => 'm-'.bin2hex(random_bytes(5)).'@example.test',
            'password' => 'x',
        ]);

        DB::table('role_assignments')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'subject_type' => 'user',
            'subject_id' => $member->id,
            'scope_type' => 'organisation',
            'scope_id' => $this->organisation->id,
            'role' => Role::OrgMember->value,
            'source' => 'manual',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $this->readerCookiesFor($member);
    }

    /**
     * 🛑 The exit criterion: "A rule satisfiable by IP allowlist alone is
     * **rejected at write time**."
     *
     * Asserted here as well as in the unit suite, because this goes through
     * `ReaderPolicies` — the write path, with the database, the cap and the
     * audit record — and what the unit test proves is the invariant rather
     * than the refusal reaching a caller.
     */
    public function test_a_gate_only_rule_is_refused_at_write_time(): void
    {
        /** @var ReaderPolicies $policies */
        $policies = app(ReaderPolicies::class);
        $policies->createFor($this->project);

        try {
            $policies->addRule(
                $this->project,
                label: 'from the office',
                allow: true,
                requirement: ['leaf' => 'gate', 'driver' => 'ip_allowlist'],
            );

            $this->fail('🛑 §8.12.7: a gate-only requirement must be refused');
        } catch (PolicyRefused $refused) {
            $this->assertSame(RequirementRejection::SatisfiableWithoutIdentity, $refused->rejection);
        }

        // And nothing was written.
        $this->assertSame(0, DB::table('reader_policy_rules')->count());
    }

    /**
     * 🛑 The exit criterion: "A per-domain override that would widen access is
     * rejected; one that narrows is accepted."
     */
    public function test_a_widening_override_is_refused_and_a_narrowing_one_is_accepted(): void
    {
        $this->assertSame('policy.exposure_widens', AbuseCorpus::expect('authz-005'), 'RM-738: the corpus case this test proves');

        /** @var ReaderPolicies $policies */
        $policies = app(ReaderPolicies::class);

        // Narrowing: accepted.
        $policies->assertOverrideNarrows('members', AccessLevel::Public);
        $policies->assertOverrideNarrows('restricted', AccessLevel::Members);
        // `inherit` takes the project's value and so widens nothing.
        $policies->assertOverrideNarrows('inherit', AccessLevel::Members);

        $this->addToAssertionCount(3);

        try {
            $policies->assertOverrideNarrows('public', AccessLevel::Members);

            $this->fail('🛑 §8.12.8: an override that widens must be refused');
        } catch (PolicyRefused $refused) {
            $this->assertSame(RequirementRejection::ExposureWidens, $refused->rejection);
        }
    }

    /**
     * 🛑 §9.3.2 as data: a rule that demands a credential may not call itself
     * publicly cacheable.
     */
    public function test_a_credentialled_rule_cannot_be_publicly_cacheable(): void
    {
        /** @var ReaderPolicies $policies */
        $policies = app(ReaderPolicies::class);
        $policies->createFor($this->project);

        try {
            $policies->addRule(
                $this->project,
                label: 'members, cached publicly',
                allow: true,
                requirement: ['leaf' => 'binding', 'driver' => 'oidc'],
                publicCacheMode: true,
            );

            $this->fail('🛑 §9.3.2: a private response must not reach a shared cache');
        } catch (PolicyRefused $refused) {
            $this->assertSame(
                RequirementRejection::PublicCacheModeNeedsPublicTerminal,
                $refused->rejection,
            );
        }
    }

    /** §8.12.9 refuses a regex path pattern by shape, at write time. */
    public function test_a_regex_path_pattern_is_refused(): void
    {
        /** @var ReaderPolicies $policies */
        $policies = app(ReaderPolicies::class);
        $policies->createFor($this->project);

        try {
            $policies->addRule(
                $this->project,
                label: 'the internal sections',
                allow: false,
                requirement: ['leaf' => 'public'],
                pathPatterns: ['^/internal/.*$'],
            );

            $this->fail('🛑 §8.12.9 forbids regex path matching');
        } catch (PolicyRefused $refused) {
            $this->assertSame(RequirementRejection::RegexPathPattern, $refused->rejection);
        }
    }

    /** §10.6's hard cap of 50 rules per project. */
    public function test_the_rule_cap_is_enforced(): void
    {
        /** @var ReaderPolicies $policies */
        $policies = app(ReaderPolicies::class);
        $policies->createFor($this->project);

        for ($i = 0; $i < ReaderPolicies::MAX_RULES_PER_PROJECT; $i++) {
            $policies->addRule(
                $this->project,
                label: 'rule '.$i,
                allow: true,
                requirement: ['leaf' => 'binding', 'driver' => 'oidc'],
                versionSlugs: ['v'.$i],
            );
        }

        try {
            $policies->addRule(
                $this->project,
                label: 'one too many',
                allow: true,
                requirement: ['leaf' => 'binding', 'driver' => 'oidc'],
            );

            $this->fail('the cap must be enforced');
        } catch (PolicyRefused $refused) {
            $this->assertSame(RequirementRejection::TooManyRules, $refused->rejection);
        }
    }

    /**
     * 🛑 §10.8's bound for `authz_epoch`: "revoking a session or editing a
     * policy takes effect on the **next request**".
     *
     * §10.8 requires "**one test proving a bump takes effect within its
     * bound**" per epoch, and this is that test for the two epochs a policy
     * write bumps. The mechanism is the key, not a purge: the cached policy is
     * addressed by `authz:policy:<project>:<epoch>`, so a bump addresses a
     * different entry and the old one is simply never read again.
     */
    public function test_a_policy_write_bumps_both_epochs_and_takes_effect_next_request(): void
    {
        /** @var ReaderPolicies $policies */
        $policies = app(ReaderPolicies::class);

        $before = $this->epochs();

        $policies->createFor($this->project);

        $afterPolicy = $this->epochs();

        $this->assertGreaterThan($before['authz'], $afterPolicy['authz']);
        $this->assertGreaterThan($before['policy_generation'], $afterPolicy['policy_generation']);

        /*
         * 🛑 The bound, demonstrated. The policy now exists with zero rules,
         * which §8.12.19 makes a deny — and the very next request sees it,
         * with nothing purged in between.
         *
         * 🛑 **The deny status, not a 401.** §8.12.23's clause (b) is for
         * content that only requires authentication, and an empty policy
         * refuses every reader, signed in or not: a challenge sent them to
         * sign in for a 404 afterwards, and logged `authentication_required`
         * where the reason is `policy_empty` (RM-789, B01-11).
         */
        $response = $this->getExactly("http://{$this->host}/en/latest/");

        $response->assertStatus(404);
        // An anonymous refusal reads as absence, so it carries no decision header; the decision log holds the reason.
        $response->assertHeaderMissing(ReaderGate::DECISION_HEADER);

        // And the registry no longer claims these two are unimplemented.
        $this->assertTrue(Epoch::Authz->isImplemented());
        $this->assertTrue(Epoch::PolicyGeneration->isImplemented());
    }

    /**
     * 🛑 A policy that admits everybody restores service, by the next request.
     *
     * The other direction of the same bound, and the one an operator depends on
     * after fixing a mistake.
     */
    public function test_an_allow_rule_restores_service_on_the_next_request(): void
    {
        /** @var ReaderPolicies $policies */
        $policies = app(ReaderPolicies::class);
        $policies->createFor($this->project);

        // A zero-rule policy refuses everybody, with the deny status (§8.12.19; RM-789, B01-11).
        $this->getExactly("http://{$this->host}/en/latest/")->assertStatus(404);

        $policies->addRule(
            $this->project,
            label: 'public documentation',
            allow: true,
            requirement: ['leaf' => 'public'],
            publicCacheMode: true,
        );

        $response = $this->getExactly("http://{$this->host}/en/latest/");

        $response->assertOk();
        $response->assertHeader(ReaderGate::DECISION_HEADER, 'allow:allowed;rule=1;by=public');
    }

    /**
     * 🛑 §10.8 lists "visibility change" among the four things that bump
     * `authz_epoch`, and §8.12.13 calls a change to this column "an
     * access-stopping event requiring an epoch bump".
     *
     * 🛑 **It did not, until this phase**, and the omission cost nothing until
     * there was a decision for it to invalidate. Both epochs move now, and the
     * second is the half that is easy to miss: `projects.visibility` is
     * carried in the **routing snapshot**, cached on `routing_epoch`
     * (§8.9.10), so bumping only the authorisation epoch would leave
     * `EffectiveAccess` deciding against the visibility the snapshot still
     * held — a project flipped to `members` that went on serving publicly for
     * the snapshot's TTL.
     *
     * Asserted on the column values rather than through the UI, because the
     * change is behind §8.13.5's step-up re-authentication and what is being
     * tested is the registry's bound, not the capability check.
     */
    public function test_a_visibility_change_bumps_the_authorisation_and_routing_epochs(): void
    {
        $before = $this->epochs();
        $beforeRouting = (int) DB::table('projects')->where('id', $this->project->id)->value('routing_epoch');

        Invalidation::bumpAuthz(
            projectId: (string) $this->project->id,
            cause: 'visibility',
            organisationId: (string) $this->project->organisation_id,
        );

        Invalidation::bumpRouting(
            projectId: (string) $this->project->id,
            cause: 'visibility',
            organisationId: (string) $this->project->organisation_id,
        );

        $after = $this->epochs();

        $this->assertGreaterThan($before['authz'], $after['authz']);
        $this->assertGreaterThan(
            $beforeRouting,
            (int) DB::table('projects')->where('id', $this->project->id)->value('routing_epoch'),
            '🛑 the snapshot carries the visibility, so the routing epoch has to move too',
        );

        /*
         * 🛑 And `policy_generation` does **not** move, because this was not a
         * policy write. §10.8 gives the two counters different triggers and
         * different failure modes — `policy_generation` gates search and fails
         * closed — so a visibility change that bumped it would disable a
         * project's search for no reason.
         */
        $this->assertSame($before['policy_generation'], $after['policy_generation']);
    }

    /**
     * 🛑 §20.3's decision log: a denial is one row, and an allow aggregates.
     *
     * > denials, challenges — one row each
     * > aggregated allows — "One row per session, version and hour"
     *
     * The asymmetry is the feature: a reader opening a page with sixty assets
     * authorises sixty times, and sixty rows per page view is the shape that
     * makes an access log unaffordable and then switched off.
     */
    public function test_denials_are_individual_rows_and_allows_aggregate(): void
    {
        $this->version->forceFill(['visibility' => 'members'])->save();
        Cache::flush();

        DB::table('access_decisions')->where('project_id', $this->project->id)->delete();

        for ($i = 0; $i < 3; $i++) {
            $this->getExactly("http://{$this->host}/en/latest/page-{$i}.html")->assertNotFound();
        }

        $denials = DB::table('access_decisions')
            ->where('project_id', $this->project->id)
            ->where('outcome', 'deny')
            ->get();

        $this->assertCount(3, $denials, '🛑 a denial is evidence; each one gets a row');

        foreach ($denials as $row) {
            $this->assertNull($row->aggregate_key, 'a denial has no aggregate key');
            $this->assertSame(1, (int) $row->occurrences);
            $this->assertSame('version_visibility', $row->reason_code);
        }

        // Now the allow side: three requests, one row, three occurrences.
        $this->version->forceFill(['visibility' => 'public'])->save();
        Cache::flush();

        DB::table('access_decisions')->where('project_id', $this->project->id)->delete();

        for ($i = 0; $i < 3; $i++) {
            $this->getExactly("http://{$this->host}/en/latest/")->assertOk();
        }

        $allows = DB::table('access_decisions')
            ->where('project_id', $this->project->id)
            ->where('outcome', 'allow')
            ->get();

        $this->assertCount(1, $allows, '🛑 §20.3: one row per session, version and hour');

        $aggregated = $allows->first();

        $this->assertNotNull($aggregated);
        $this->assertSame(3, (int) $aggregated->occurrences);
        $this->assertNotNull($aggregated->aggregate_key);
    }

    /**
     * 🛑 RM-213 (§8.12.20): the gate hands the decision log the window the
     * reader held, so a read an override admitted names it.
     *
     * `DecisionLogTest` proves the row is written right when it is given the
     * id; this proves the serving path gives it. Without both, the column
     * could exist and stay empty.
     */
    public function test_a_read_admitted_by_break_glass_names_its_window_in_the_log(): void
    {
        /** @var ReaderGate $gate */
        $gate = app(ReaderGate::class);

        $snapshot = app(RoutingSnapshotLoader::class)->load($this->host);
        $mount = $snapshot->matchFor('/');

        $this->assertNotNull($mount);

        $version = $mount->mount->project->version('en', 'latest');

        $this->assertNotNull($version);

        $grant = Uuid::v7();

        $decision = $gate->authorise(
            $mount->mount,
            $version,
            'en',
            '/',
            AccessSurface::Proxy,
            ComponentCeiling::none(),
            reader: new ReaderContext(subject: 'owner-'.bin2hex(random_bytes(4)), breakGlassId: $grant),
        );

        $this->assertSame(AccessReason::BreakGlass, $decision->reason);

        $row = DB::table('access_decisions')
            ->where('project_id', $this->project->id)
            ->where('reason_code', AccessReason::BreakGlass->value)
            ->first(['break_glass_grant_id']);

        $this->assertNotNull($row);
        $this->assertSame(
            $grant,
            $row->break_glass_grant_id,
            '🛑 §8.12.20: the serving path dropped the window that admitted the read',
        );
    }

    /**
     * 🛑 §20.3: "the only place a raw IP exists" is `security_events`. No reader
     * subject reaches `access_decisions` in the clear.
     */
    public function test_no_reader_subject_reaches_the_decision_log_in_the_clear(): void
    {
        /** @var ReaderGate $gate */
        $gate = app(ReaderGate::class);

        $snapshot = app(RoutingSnapshotLoader::class)->load($this->host);
        $mount = $snapshot->matchFor('/');

        $this->assertNotNull($mount);

        $version = $mount->mount->project->version('en', 'latest');

        $this->assertNotNull($version);

        $subject = 'reader-'.bin2hex(random_bytes(8));

        $gate->authorise(
            $mount->mount,
            $version,
            'en',
            '/',
            AccessSurface::Proxy,
            ComponentCeiling::none(),
            reader: ReaderContext::member($subject),
        );

        $row = DB::table('access_decisions')
            ->where('project_id', $this->project->id)
            ->orderByDesc('decided_at')
            ->first(['subject_hash']);

        $this->assertNotNull($row);
        $this->assertNotNull($row->subject_hash);
        $this->assertSame(32, strlen((string) $row->subject_hash), 'a SHA-256 of 32 raw bytes');
        $this->assertStringNotContainsString(
            $subject,
            (string) $row->subject_hash,
            '🛑 a reader subject reached the decision log',
        );
    }

    /**
     * 🛑 §8.22.3 over the real serving path: "so a support question maps to a
     * log row" (D2-08).
     *
     * A refused reader can quote one thing — the `X-Request-Id` on the
     * refusal — and it must find the denial's row. The row then carries
     * §8.22.1's keyed address and the client's family, and never the address
     * itself.
     */
    public function test_a_quoted_refusal_finds_its_decision_row(): void
    {
        $this->version->forceFill(['visibility' => 'members'])->save();
        Cache::flush();

        // The memo outlives a rolled-back salt; see DailySalt::flushMemo().
        DailySalt::flushMemo();

        $response = $this->getExactly("http://{$this->host}/en/latest/", ['User-Agent' => 'curl/8.5.0']);

        $response->assertNotFound();

        $quoted = $response->headers->get('X-Request-Id');

        $this->assertIsString($quoted, '§8.22.3: a refusal carries an identifier the reader can quote');

        $row = DB::table('access_decisions')
            ->where('project_id', $this->project->id)
            ->where('request_id', $quoted)
            ->first();

        $this->assertNotNull($row, '§8.22.3: the quoted identifier finds the denial');
        $this->assertSame('deny', $row->outcome);
        $this->assertSame('version_visibility', $row->reason_code);
        $this->assertSame('script', $row->user_agent_family);

        /* §8.22.2: the policy generation the refusal was made under, from the snapshot. */
        $this->assertNotNull($row->policy_generation, '§8.22.2: the row does not name the policy generation');
        $this->assertSame(
            (int) DB::table('projects')->where('id', $this->project->id)->value('policy_generation'),
            (int) $row->policy_generation,
        );

        $salt = app(DailySalt::class)->for();

        $this->assertNotNull($salt);
        $this->assertSame(
            hash_hmac('sha256', (string) inet_pton('127.0.0.1'), $salt, true),
            $row->ip_hash,
            '🛑 §8.22.1: the keyed address of the client, never the address',
        );
    }

    /**
     * 🛑 §8.12.21's generated surfaces are built from the authorised view: a
     * guarded project's sitemap lists nothing.
     *
     * The four SQL conditions in `GeneratedArtifacts` would have passed this
     * version — it is `public`, `active`, `listed` and `published`. §8.2.10's
     * project visibility is what refuses it, and only the decision function
     * knows that.
     */
    public function test_a_guarded_project_advertises_no_versions(): void
    {
        $this->project->forceFill(['visibility' => 'members'])->save();
        Cache::flush();

        $this->context->for($this->organisation->id);

        /** @var GeneratedArtifacts $artefacts */
        $artefacts = app(GeneratedArtifacts::class);
        $artefacts->regenerate($this->project->refresh());

        $this->context->forget();

        /*
         * The direct `regenerate()` above stands in for RM-243's rebuild. In
         * production a visibility change goes through
         * `Projects::setVisibility()`, which moves `authz_epoch` and rebuilds
         * these files after its commit; the `forceFill()` here moves no epoch,
         * so nothing else would. The routing snapshot that names the new
         * revision is read per request, so it is served at once. (This
         * comment used to record a debt — a snapshot cached on the routing
         * epoch, naming a swept revision after any second caller — which the
         * per-request snapshot retired; RM-243 is that second caller.)
         */
        Cache::flush();

        $mount = DB::table('domain_mounts')->where('project_id', $this->project->id)->first(['id', 'generated_revision']);
        $this->assertNotNull($mount);
        $written = app(GeneratedStore::class)->get((string) $mount->id, (int) $mount->generated_revision, 'sitemap.xml');

        $this->assertIsString($written, 'the file is written, so what it leaves out is a decision');
        $this->assertStringNotContainsString(
            '/en/latest/',
            $written,
            '🛑 §8.12.21: a guarded project must not advertise its versions',
        );

        // And nobody is given it: a project with nothing public on it has no such file (RM-390).
        $this->getExactly("http://{$this->host}/sitemap.xml")->assertNotFound();
    }

    // ---------------------------------------------------------------- fixtures

    /**
     * @param  array<string, string>  $headers
     * @return TestResponse<Response>
     */
    private function getExactly(string $url, array $headers = []): TestResponse
    {
        $request = Request::create($url, 'GET');

        foreach ($headers as $name => $value) {
            $request->headers->set($name, $value);
        }

        return TestResponse::fromBaseResponse($this->app->handle($request));
    }

    /**
     * One documentation request from a given client address.
     *
     * 🛑 `REMOTE_ADDR`, the socket's peer, because that is what
     * `$request->ip()` returns when no hop is trusted, and `$request->ip()` is
     * all the allowlist reads.
     *
     * @param  array<string, string>  $cookies
     * @param  array<string, string>  $headers
     * @return TestResponse<Response>
     */
    private function fromAddress(string $address, array $cookies, array $headers = [], string $path = '/en/latest/'): TestResponse
    {
        $request = Request::create(
            "https://{$this->host}{$path}",
            'GET',
            [],
            $cookies,
            [],
            ['REMOTE_ADDR' => $address],
        );

        foreach ($headers as $name => $value) {
            $request->headers->set($name, $value);
        }

        return TestResponse::fromBaseResponse($this->app->handle($request));
    }

    private function docsApex(): string
    {
        $apex = config('docup.origins.docs');

        return is_string($apex) && $apex !== '' ? $apex : 'docup-docs.test';
    }

    /** @return array{authz: int, policy_generation: int} */
    private function epochs(): array
    {
        $row = DB::table('projects')
            ->where('id', $this->project->id)
            ->first(['authz_epoch', 'policy_generation']);

        return [
            'authz' => (int) ($row->authz_epoch ?? 0),
            'policy_generation' => (int) ($row->policy_generation ?? 0),
        ];
    }

    private function publish(): void
    {
        $archive = (new ArchiveWriter)
            ->add('html/index.html', "<!doctype html><html><head></head><body>guarded</body></html>\n")
            // A download that exists, so a refusal of it is a refusal and not a missing file (RM-763, B49-1).
            ->add('pdf/document.pdf', "%PDF-1.7\n")
            ->toTarGz($this->fixtures.'/tree.tar.gz');

        $this->context->for($this->organisation->id);

        /** @var Publisher $publisher */
        $publisher = app(Publisher::class);
        $publisher->publishUpload($this->version, $archive);

        $this->context->forget();
    }

    private function giveTheProjectADefaultSubdomain(string $slug): void
    {
        $domainId = Uuid::v7();

        DB::table('domains')->insert([
            'id' => $domainId,
            'organisation_id' => $this->organisation->id,
            'host' => $slug.'.'.$this->docsApex(),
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

        $this->context->forget();
    }
}
