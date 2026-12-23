<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Readers;

use App\Access\AccessDecision;
use App\Access\AccessLeaf;
use App\Access\AccessReason;
use App\Access\AccessSurface;
use App\Access\ReaderContext;
use App\Auth\AccessLevel;
use App\Models\GrantSigningKey;
use App\Readers\EstablishedReader;
use App\Readers\Grants\Grant;
use App\Readers\Grants\GrantKeys;
use App\Readers\Grants\GrantMinter;
use App\Readers\Grants\GrantVerifier;
use App\Readers\Grants\KeyState;
use App\Readers\ReaderResolver;
use App\Readers\SessionRecord;
use App\Serving\SnapshotProject;
use App\Support\Uuid;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Tests\Support\AbuseCorpus;
use Tests\TestCase;

/**
 * §8.12.11's grant: minting, verification and §17's four-state rotation.
 *
 * 🛑 Every refusal below is a disclosure prevented. A verifier that checks the
 * signature and reads the claims is the common shape and it is wrong: the
 * signature proves this installation minted the token, **not** that the token
 * is for this request. The audience, the epoch and the surface are what make it
 * so, and each has its own test here.
 */
final class GrantTest extends TestCase
{
    use DatabaseTransactions;

    private GrantKeys $keys;

    private GrantMinter $minter;

    private GrantVerifier $verifier;

    private SessionRecord $session;

    private string $domainA;

    private string $domainB;

    private string $versionId;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        $this->keys = app(GrantKeys::class);
        $this->minter = app(GrantMinter::class);
        $this->verifier = app(GrantVerifier::class);

        $this->domainA = Uuid::toBytes(Uuid::v7());
        $this->domainB = Uuid::toBytes(Uuid::v7());
        $this->versionId = Uuid::toBytes(Uuid::v7());

        $this->session = new SessionRecord(
            id: Uuid::toBytes(Uuid::v7()),
            organisationId: Uuid::toBytes(Uuid::v7()),
            projectId: Uuid::toBytes(Uuid::v7()),
            domainId: $this->domainA,
            userId: Uuid::toBytes(Uuid::v7()),
            readerIdentityId: null,
        );
    }

    // -------------------------------------------------------- the round trip

    /** A minted grant verifies on the domain it was minted for. */
    public function test_a_grant_verifies_on_its_own_domain(): void
    {
        $token = $this->mint();

        $grant = $this->verifier->grantFor($token, $this->domainA, currentEpoch: 7);

        $this->assertNotNull($grant);
        $this->assertSame($this->session->id, $grant->sessionId);
        $this->assertSame($this->session->projectId, $grant->projectId);
        $this->assertSame($this->versionId, $grant->versionId);
        $this->assertSame(AccessLevel::Members, $grant->level);
        $this->assertSame(AccessLeaf::Binding, $grant->satisfiedBy);
    }

    /**
     * 🛑 A binding-named rule survives the round trip through a grant.
     *
     * > "§8.12.6's requirement leaf … `{"leaf": "binding", "binding_id":
     * > "<uuid>"}`"
     *
     * A regression test for a defect an exit criterion found.
     * `GrantVerifier::fromClaims()` parsed the `bnd` claim with a
     * closure that returned raw 16 bytes, while the requirement JSON holds UUID
     * **text** and `ReaderContext::satisfies()` compares with
     * `in_array(..., true)`. A strict comparison between 16 bytes and 36
     * characters is always false, so every rule naming a binding was
     * unsatisfiable on the grant path — which is every request after a reader's
     * first, because the first mints the grant and the rest present it.
     *
     * 🛑 It hid for a reason. The field is empty until a binding exists, the
     * first drivers re-present their credential on every request so they
     * never relied on the grant carrying one, and the symptom is two code paths disagreeing — an allow
     * followed by a deny for the same reader and the same URL.
     *
     * Asserted at both ends: the claim round-trips as text, and the
     * reconstructed context satisfies a leaf naming that binding.
     */
    public function test_a_grant_carries_a_satisfied_binding_as_text(): void
    {
        $bindingId = Uuid::toBytes(Uuid::v7());
        $asText = Uuid::toText($bindingId);

        $token = $this->minter->mint(
            decision: new AccessDecision(
                allowed: true,
                reason: AccessReason::Allowed,
                status: 200,
                required: AccessLevel::Authenticated,
                established: AccessLevel::Restricted,
                satisfiedBy: AccessLeaf::Binding,
            ),
            /*
             * The context a provider-authenticated reader has: `{binding}`
             * satisfied, and the binding recorded as text — which is the form
             * `ProviderOutcome` produces and the form §8.12.6 compares.
             */
            reader: new ReaderContext(
                level: AccessLevel::Authenticated,
                satisfiedLeaves: [AccessLeaf::Public, AccessLeaf::Binding],
                satisfiedBindings: [$asText],
                credentialPresented: true,
            ),
            session: $this->session,
            domainId: $this->domainA,
            versionId: $this->versionId,
            versionSlug: 'latest',
            authzEpoch: 4,
            identityEpoch: 3,
            permissionEpoch: 0,
        );

        $grant = $this->verifier->grantFor($token, $this->domainA, currentEpoch: 7);

        $this->assertNotNull($grant);

        $this->assertSame(
            [$asText],
            $grant->satisfiedBindings,
            '🛑 the `bnd` claim round-trips as UUID text, not as raw bytes',
        );

        /*
         * 🛑 And the reconstructed context satisfies a rule naming it. This is
         * the assertion that would have caught the defect: the claim could be
         * carried correctly and still be compared against the wrong thing.
         */
        $context = $grant->readerContext();

        /* 🛑 RM-425: the reader's own level, not the one this page's rule gave. */
        $this->assertSame(AccessLevel::Authenticated, $context->level);

        $this->assertTrue(
            $context->satisfies(AccessLeaf::Binding, $asText),
            '🛑 §8.12.6: a rule naming this binding must be satisfiable from a grant',
        );

        $this->assertFalse(
            $context->satisfies(AccessLeaf::Binding, Uuid::v7()),
            'and a rule naming a different binding must not be',
        );
    }

    /**
     * 🛑 §17's exit criterion: "A grant minted for domain A is refused on
     * domain B."
     *
     * The assertion that would fail if the grant were bound to the project
     * instead of the domain — which reads just as naturally and would let one
     * grant work on every domain a project serves.
     */
    public function test_a_grant_is_refused_on_another_domain(): void
    {
        $this->assertSame('404', AbuseCorpus::expect('reader-004'), 'RM-738: the corpus case this test proves');

        $token = $this->mint();

        $this->assertNull($this->verifier->grantFor($token, $this->domainB, currentEpoch: 7));
    }

    /**
     * 🛑 §8.12.13's Tier C condition, applied at every tier: "refuse any grant
     * below the current epoch".
     *
     * This is what gives §8.12.15 its one-request bound, and it is why a policy
     * edit needs no purge: the next request compares the grant's `ep` against
     * the row and the comparison fails.
     */
    public function test_a_grant_below_the_current_epoch_is_refused(): void
    {
        $this->assertSame('404', AbuseCorpus::expect('reader-006'), 'RM-738: the corpus case this test proves');

        $token = $this->mint(authzEpoch: 4, identityEpoch: 3);

        /* 7 is what it was minted under. */
        $this->assertNotNull($this->verifier->grantFor($token, $this->domainA, currentEpoch: 7));

        /* Either counter moving is enough, because the claim is their sum. */
        $this->assertNull($this->verifier->grantFor($token, $this->domainA, currentEpoch: 8));
    }

    /**
     * 🛑 {@see Grant::combinedEpoch()}'s monotonicity argument, as a test.
     *
     * The sum is a valid single ordering **only** because no input can
     * decrease. The triples that collide on a sum are unreachable from one
     * another, which is what makes "below the current epoch" mean "minted
     * before any epoch moved".
     *
     * Three inputs (RM-79): `permission_epoch` moves on a
     * dashboard role change, and a sum that left it out would let a grant for
     * a role somebody no longer holds pass the comparison.
     */
    public function test_the_combined_epoch_is_monotonic_in_every_input(): void
    {
        $base = Grant::combinedEpoch(4, 3, 2);

        $this->assertGreaterThan($base, Grant::combinedEpoch(5, 3, 2), 'authz moving raises the sum');
        $this->assertGreaterThan($base, Grant::combinedEpoch(4, 4, 2), 'identity moving raises the sum');
        $this->assertGreaterThan($base, Grant::combinedEpoch(4, 3, 3), 'permission moving raises the sum');
        $this->assertSame($base, Grant::combinedEpoch(4, 3, 2), 'none moving leaves it alone');
    }

    /**
     * 🛑 A grant minted before a role change is refused after it (RM-79).
     *
     * The verifier's comparison driven by the third term alone: minted at
     * permission epoch 0, the project's counter has since moved to 1, and
     * nothing else changed.
     */
    public function test_a_grant_minted_before_a_role_change_is_refused(): void
    {
        $token = $this->mint(authzEpoch: 4, identityEpoch: 3, permissionEpoch: 0);

        $this->assertNotNull($this->verifier->grantFor(
            $token,
            $this->domainA,
            currentEpoch: Grant::combinedEpoch(4, 3, 0),
        ));

        $this->assertNull(
            $this->verifier->grantFor($token, $this->domainA, currentEpoch: Grant::combinedEpoch(4, 3, 1)),
            '🛑 §8.13.3: the role behind the grant changed, so the grant must not outlive the change',
        );
    }

    /**
     * 🛑 A grant for one surface is not a grant for another (§8.12.21).
     *
     * It matters because §8.12.21 disables search entirely while its generation
     * lags the policy's, and a grant minted while reading a page must not route
     * around that.
     */
    public function test_a_grant_is_refused_on_another_surface(): void
    {
        $this->assertSame('404', AbuseCorpus::expect('reader-008'), 'RM-738: the corpus case this test proves');

        $token = $this->mint(surface: AccessSurface::Proxy);

        $this->assertNull($this->verifier->grantFor(
            $token,
            $this->domainA,
            currentEpoch: 7,
            surface: AccessSurface::Search,
        ));
    }

    /** 🛑 §8.12.11's `exp ≤ 10 minutes`, with no leeway past it. */
    public function test_an_expired_grant_is_refused(): void
    {
        $now = time();
        $token = $this->mint(now: $now);

        $this->assertNotNull($this->verifier->grantFor($token, $this->domainA, 7, now: $now + 299));
        $this->assertNull($this->verifier->grantFor($token, $this->domainA, 7, now: $now + 301));
    }

    /**
     * 🛑 The TTL is **clamped**, not validated, so a rule row written before
     * the ceiling existed cannot mint a longer-lived grant.
     */
    public function test_the_ttl_is_clamped_to_the_ten_minute_ceiling(): void
    {
        $now = time();
        $token = $this->mint(ttlSeconds: 86_400, now: $now);

        $grant = $this->verifier->grantFor($token, $this->domainA, 7, now: $now);

        $this->assertNotNull($grant);
        $this->assertSame($now + GrantMinter::MAX_TTL_SECONDS, $grant->expiresAt);
        $this->assertSame(600, GrantMinter::MAX_TTL_SECONDS, '§8.12.11: exp ≤ 10 minutes');
    }

    /**
     * 🛑 **Only an allow is mintable.**
     *
     * A grant whose meaning depends on reading a field inside it is one
     * misconfigured verifier away from being a bearer credential that allows.
     * The absence of a grant is unambiguous at every tier.
     */
    public function test_a_denial_cannot_be_minted(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->minter->mint(
            decision: new AccessDecision(
                allowed: false,
                reason: AccessReason::VersionVisibility,
                status: 404,
                required: AccessLevel::Members,
                established: AccessLevel::Public,
            ),
            reader: ReaderContext::member(bin2hex($this->session->id)),
            session: $this->session,
            domainId: $this->domainA,
            versionId: $this->versionId,
            versionSlug: 'latest',
            authzEpoch: 4,
            identityEpoch: 3,
            permissionEpoch: 0,
        );
    }

    /**
     * 🛑 §8.12.20: nor may an override. The window it came from closes, and a
     * grant would go on without it.
     */
    public function test_a_break_glass_override_cannot_be_minted(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('a break-glass override may not be carried by a grant');

        $this->minter->mint(
            decision: new AccessDecision(
                allowed: true,
                reason: AccessReason::BreakGlass,
                status: 200,
                required: AccessLevel::Restricted,
                established: AccessLevel::Restricted,
            ),
            reader: ReaderContext::member(bin2hex($this->session->id)),
            session: $this->session,
            domainId: $this->domainA,
            versionId: $this->versionId,
            versionSlug: 'latest',
            authzEpoch: 4,
            identityEpoch: 3,
            permissionEpoch: 0,
        );
    }

    // ------------------------------------------------------ forgery and shape

    /** 🛑 A tampered payload fails the signature. */
    public function test_a_tampered_grant_is_refused(): void
    {
        [$header, $payload, $signature] = explode('.', $this->mint());

        $decoded = json_decode((string) base64_decode(strtr($payload, '-_', '+/'), true), true);
        $this->assertIsArray($decoded);

        /* Promote the reader to `restricted` and re-encode. */
        $decoded['lvl'] = AccessLevel::Restricted->value;
        $forged = GrantKeys::base64Url((string) json_encode($decoded));

        $this->assertNull(
            $this->verifier->grantFor($header.'.'.$forged.'.'.$signature, $this->domainA, 7),
        );
    }

    /**
     * 🛑 `alg: none` is refused, and the reason is structural rather than a
     * check: the algorithm is a literal at both ends, so the token's own
     * header never selects a verifier.
     */
    public function test_an_unsigned_token_is_refused(): void
    {
        $this->assertSame('404', AbuseCorpus::expect('reader-007'), 'RM-738: the corpus case this test proves');

        $key = $this->keys->signing();

        $header = GrantKeys::base64Url((string) json_encode(['alg' => 'none', 'typ' => 'JWT', 'kid' => $key->kid]));
        $payload = GrantKeys::base64Url((string) json_encode([
            'aud' => Uuid::toText($this->domainA),
            'sub' => Uuid::toText($this->session->id),
            'pid' => Uuid::toText($this->session->projectId),
            'vid' => Uuid::toText($this->versionId),
            'vsl' => 'latest',
            'ep' => 7,
            'iat' => time(),
            'exp' => time() + 300,
            'sfc' => 'proxy',
            'lvl' => 'members',
        ]));

        $this->assertNull($this->verifier->grantFor($header.'.'.$payload.'.', $this->domainA, 7));
    }

    /** 🛑 An unknown `kid` selects no key, so the token is refused. */
    public function test_an_unknown_kid_is_refused(): void
    {
        [, $payload, $signature] = explode('.', $this->mint());

        $header = GrantKeys::base64Url((string) json_encode(['alg' => 'EdDSA', 'typ' => 'JWT', 'kid' => 'not-a-key']));

        $this->assertNull($this->verifier->grantFor($header.'.'.$payload.'.'.$signature, $this->domainA, 7));
    }

    /** Structural noise is refused without reaching the crypto. */
    public function test_malformed_tokens_are_refused(): void
    {
        foreach (['', 'x', 'a.b', 'a.b.c.d', '....', str_repeat('A', 5000)] as $token) {
            $this->assertNull(
                $this->verifier->grantFor($token, $this->domainA, 7),
                'malformed token must be refused: '.substr($token, 0, 12),
            );
        }
    }

    /**
     * A header that is not base64, or decodes to something other than an
     * object, names no key, and the token is refused before any key is read.
     */
    public function test_a_header_that_is_not_an_object_is_refused(): void
    {
        [, $payload, $signature] = explode('.', $this->mint());

        foreach (['!!!!', '', GrantKeys::base64Url('null'), GrantKeys::base64Url('"kid"'), GrantKeys::base64Url('[]')] as $header) {
            $this->assertNull(
                $this->verifier->grantFor($header.'.'.$payload.'.'.$signature, $this->domainA, 7),
                'header '.$header,
            );
        }
    }

    /**
     * 🛑 The claim parser builds a grant only from a complete, well-typed
     * claim set: each claim it needs, removed or mistyped alone, refuses the
     * whole grant.
     *
     * It is reached only through a token this installation signed, so this
     * is a minter and a verifier from different releases disagreeing, and
     * the answer is a refusal rather than a grant with a gap in it.
     */
    public function test_each_required_claim_missing_or_mistyped_refuses_the_grant(): void
    {
        $claims = $this->claims();
        $this->assertNotNull(GrantVerifier::fromClaims($claims), 'the complete set parses');

        $broken = [
            'no session' => ['sub', null],
            'a session that is not a UUID' => ['sub', 'session'],
            'no audience' => ['aud', null],
            'no project' => ['pid', null],
            'no version' => ['vid', null],
            'a version slug that is not text' => ['vsl', 7],
            'no surface' => ['sfc', null],
            'an unknown surface' => ['sfc', 'satellite'],
            'no epoch' => ['ep', null],
            'an epoch that is not a number' => ['ep', 'seven'],
            'no issue time' => ['iat', null],
            'no expiry' => ['exp', 'soon'],
            'no level' => ['lvl', null],
            'an unknown level' => ['lvl', 'superuser'],
            'a level that is not text' => ['lvl', 3],
            'the level only a rule confers (RM-425)' => ['lvl', 'restricted'],
        ];

        foreach ($broken as $case => [$claim, $value]) {
            $mutated = $claims;

            if ($value === null) {
                unset($mutated[$claim]);
            } else {
                $mutated[$claim] = $value;
            }

            $this->assertNull(GrantVerifier::fromClaims($mutated), $case);
        }
    }

    /**
     * The claims a grant carries come back as the grant's fields: numbers
     * that arrive as numeric text are read as numbers, and the optional
     * claims are kept when present.
     */
    public function test_the_claims_come_back_as_the_grants_fields(): void
    {
        $rule = Uuid::v7();
        $issued = time();
        $claims = [
            ...$this->claims(),
            'ep' => '9',
            'iat' => (string) $issued,
            'exp' => (string) ($issued + 300),
            'lf' => AccessLeaf::Binding->value,
            'pfx' => '/guide',
            'rid' => Uuid::toText($rule),
        ];

        $grant = GrantVerifier::fromClaims($claims);

        $this->assertNotNull($grant);
        $this->assertSame($this->session->id, $grant->sessionId);
        $this->assertSame($this->domainA, $grant->domainId);
        $this->assertSame($this->versionId, $grant->versionId);
        $this->assertSame('latest', $grant->versionSlug);
        $this->assertSame(9, $grant->combinedEpoch);
        $this->assertSame($issued, $grant->issuedAt);
        $this->assertSame($issued + 300, $grant->expiresAt);
        $this->assertSame(AccessSurface::Proxy, $grant->surface);
        $this->assertSame(AccessLevel::Members, $grant->level);
        $this->assertSame(AccessLeaf::Binding, $grant->satisfiedBy);
        $this->assertSame('/guide', $grant->pathPrefix);
        $this->assertSame($rule, $grant->ruleId);

        $bare = GrantVerifier::fromClaims($this->claims());
        $this->assertNotNull($bare);
        $this->assertNull($bare->pathPrefix);
        $this->assertNull($bare->ruleId);
        $this->assertNull($bare->satisfiedBy);
    }

    /**
     * 🛑 RM-429: no grant claims a network or a scoped credential. A reader can
     * leave the network inside the grant's life, and a share link or a token
     * has a scope of its own, which the grant would replace with the version's.
     * An older release signed all three.
     */
    public function test_a_grant_claiming_a_network_or_a_scoped_credential_is_refused(): void
    {
        foreach (AccessLeaf::cases() as $leaf) {
            $read = GrantVerifier::fromClaims([...$this->claims(), 'lf' => $leaf->value]);

            if ($leaf === AccessLeaf::Binding || $leaf === AccessLeaf::Public) {
                $this->assertSame($leaf, $read?->satisfiedBy);
            } else {
                $this->assertNull($read, '🛑 a grant claimed '.$leaf->value);
            }
        }
    }

    /**
     * 🛑 RM-489: no grant is issued where a share link or a reader token
     * admitted the reader. A grant cannot carry the credential's path,
     * expiry or revocation, so the credential is checked on every request.
     * An admission by the session itself is still granted.
     */
    public function test_no_grant_is_issued_where_a_scoped_credential_admitted(): void
    {
        $project = new SnapshotProject(
            id: $this->session->projectId,
            slug: 'guide',
            urlPrefix: null,
            versioningScheme: 'multiple_versions_with_translations',
            routingEpoch: 1,
            visibility: 'members',
            chromeMode: 'injected',
            defaultVersionId: $this->versionId,
            organisationId: $this->session->organisationId,
        );
        $reader = new EstablishedReader(ReaderContext::member('subject'), session: $this->session);
        $issue = fn (AccessLeaf $leaf): array => app(ReaderResolver::class)->issue(
            new AccessDecision(
                allowed: true,
                reason: AccessReason::Allowed,
                status: 200,
                required: AccessLevel::Authenticated,
                established: AccessLevel::Authenticated,
                satisfiedBy: $leaf,
            ),
            $reader,
            $project,
            $this->domainA,
            $this->versionId,
            'v1',
        );

        $this->assertNotSame([], $issue(AccessLeaf::Binding), 'the control: the session is granted');
        $this->assertSame([], $issue(AccessLeaf::Share), 'a share link is checked every time');
        $this->assertSame([], $issue(AccessLeaf::Bearer), 'and so is a reader token');
    }

    /**
     * 🛑 RM-222: a grant the epoch overtook is a refused credential for its own
     * project, and for no other. Another project's grant on a shared hostname,
     * or a grant for another domain, proves nothing here, and treating it as
     * rejected would turn a 404 into a 401 that says the project exists.
     */
    public function test_only_a_grant_for_this_project_and_domain_counts_as_refused(): void
    {
        $stale = $this->mint();

        $this->assertNull($this->verifier->grantFor($stale, $this->domainA, 99), 'the epoch has moved past it');
        $this->assertTrue($this->verifier->wasMintedFor($stale, $this->domainA, $this->session->projectId));
        $this->assertFalse($this->verifier->wasMintedFor($stale, $this->domainA, Uuid::v7()), '🛑 another project on the same host');
        $this->assertFalse($this->verifier->wasMintedFor($stale, $this->domainB, $this->session->projectId), 'another domain');
    }

    /**
     * §8.12.23's case (a) needs "a credential was presented and rejected" to
     * be distinguishable from "no credential", so the weaker question exists;
     * an expired grant does not pass even that, because the library's own
     * `exp` check runs first. Named for what it asserts (RM-765, B62-10).
     */
    public function test_an_expired_grant_is_not_a_credential_even_weakly(): void
    {
        $token = $this->mint(now: time() - 3600);

        $this->assertNull($this->verifier->grantFor($token, $this->domainA, 7));
        $this->assertFalse(
            $this->verifier->wasMintedFor($token, $this->domainA, $this->session->projectId),
            'an expired token fails the library`s own exp check, so it is not usable even weakly',
        );
        $this->assertFalse($this->verifier->wasMintedFor('nineteen bytes of noise', $this->domainA, $this->session->projectId));
    }

    /**
     * 🛑 A reconstructed scoped leaf carries its scope, or the §12.3 conjunct
     * that applies it passes unconditionally.
     *
     * §12.3's last conjunct narrows a reader to a share's or a bearer's scope
     * "**if that was the satisfying leaf**", and `ReaderContext::$scope` being
     * null makes it pass. So a grant minted from a `/v1` share link that
     * established `{share}` with no scope would read `/v2` — the disclosure
     * once found in `Requirement::satisfyingLeaf()`, arriving by another
     * road.
     *
     * 🛑 Written before any share link or bearer token existed, when a
     * grant's satisfying leaf was only ever `binding` or `public`, because
     * the first scoped driver would otherwise have inherited a fail-open
     * conjunct from code that looked finished. It is what fails if somebody
     * drops the scope again.
     */
    public function test_a_scoped_leaf_is_reconstructed_with_its_scope(): void
    {
        $scoped = new Grant(
            sessionId: $this->session->id,
            domainId: $this->domainA,
            projectId: $this->session->projectId,
            versionId: $this->versionId,
            versionSlug: 'v1',
            ruleId: null,
            combinedEpoch: 7,
            issuedAt: time(),
            expiresAt: time() + 300,
            satisfiedBy: AccessLeaf::Share,
            pathPrefix: '/guide',
        );

        $context = $scoped->readerContext();

        $this->assertNotNull($context->scope, '🛑 a share leaf without a scope narrows nothing');
        $this->assertTrue($context->scope->covers($this->session->projectId, 'v1', '/guide/page.html'));
        $this->assertFalse($context->scope->covers($this->session->projectId, 'v2', '/guide/page.html'));
        $this->assertFalse($context->scope->covers($this->session->projectId, 'v1', '/internal/page.html'));

        /* And a leaf that carries no scope is left unscoped, which is correct. */
        $this->assertNull(
            $this->verifier->grantFor($this->mint(), $this->domainA, 7)?->readerContext()->scope,
            'a binding leaf is not scope-limited',
        );
    }

    /**
     * 🛑 A binding list that does not parse drops the **whole** list.
     *
     * A partially-read list is a reader who satisfies some of the bindings this
     * installation vouched for — a different reader from the one it signed, and
     * the difference is invisible because a shorter list only ever refuses.
     */
    public function test_a_malformed_binding_list_refuses_the_grant(): void
    {
        [$header, $payload, $signature] = explode('.', $this->mint());

        $claims = json_decode((string) base64_decode(strtr($payload, '-_', '+/'), true), true);
        $this->assertIsArray($claims);

        $claims['bnd'] = ['not-a-uuid'];
        $forged = GrantKeys::base64Url((string) json_encode($claims));

        /*
         * The signature no longer matches, so this asserts the refusal rather
         * than the parse — which is the honest shape: a `bnd` claim can only
         * reach the parser through a token this installation signed, and the
         * parser's own guard is asserted by the unit of work above it.
         */
        $this->assertNull(
            $this->verifier->grantFor($header.'.'.$forged.'.'.$signature, $this->domainA, 7),
        );

        $this->assertNull(GrantVerifier::fromClaims($claims), '🛑 and the claim parser refuses it too');
    }

    // ------------------------------------------------- the four-state rotation

    /** An installation's first key is created active, so a fresh install serves. */
    public function test_the_first_key_is_created_active(): void
    {
        $key = $this->keys->signing();

        $this->assertSame(KeyState::Active, $key->state);
        $this->assertSame(1, GrantSigningKey::query()->count());
    }

    /**
     * RM-813: two first readers at once. The other request's key appears
     * between this one's look and its insert, so the insert loses on the
     * one-active-key index; the reader is served with the key that won.
     */
    public function test_a_first_key_made_by_another_request_meanwhile_is_used(): void
    {
        $other = null;

        GrantSigningKey::creating(function () use (&$other): void {
            if ($other === null) {
                $other = false;
                $other = $this->keys->create(activate: true);
            }
        });

        $key = $this->keys->signing();

        $this->assertInstanceOf(GrantSigningKey::class, $other);
        $this->assertSame($other->kid, $key->kid);
        $this->assertSame(1, GrantSigningKey::query()->count());
    }

    /**
     * 🛑 §17's "four-state key rotation", one step per call.
     *
     * The sequence is: publish a `pending` key; promote it while demoting the
     * previous active key to `retiring`, in one transaction; retire the
     * `retiring` key once no grant it signed can still be unexpired.
     */
    public function test_rotation_publishes_then_promotes_then_retires(): void
    {
        $first = $this->keys->signing();

        /* Step one: a pending key appears, published and signing nothing. */
        $this->assertSame(['key_published'], $this->keys->rotate());

        $pending = GrantSigningKey::query()->where('state', KeyState::Pending)->firstOrFail();

        $this->assertContains($pending->kid, $this->publishedKids(), '🛑 pending keys are published');
        $this->assertSame($first->kid, $this->keys->signing()->kid, 'and sign nothing');

        /* Step two: promote and demote, together. */
        $this->assertSame(['key_retiring', 'key_activated'], $this->keys->rotate());

        $this->assertSame($pending->kid, $this->keys->signing()->kid);
        $this->assertSame(
            KeyState::Retiring,
            GrantSigningKey::query()->whereKey($first->id)->firstOrFail()->state,
        );

        /*
         * 🛑 The retiring key is still published, which is the half that stops
         * a rotation stranding every unexpired grant.
         */
        $this->assertContains($first->kid, $this->publishedKids());

        /* Step three: retired, once the window has passed. */
        $this->keys->rotate(now: time() + GrantKeys::RETIRING_SECONDS + 1);

        $this->assertSame(
            KeyState::Retired,
            GrantSigningKey::query()->whereKey($first->id)->firstOrFail()->state,
        );

        $this->keys->forget();
        $this->assertNotContains($first->kid, $this->publishedKids(), '🛑 a retired key leaves the JWKS');
    }

    /**
     * 🛑 A grant signed by a retiring key still verifies — which is the whole
     * reason the state exists.
     */
    public function test_a_grant_signed_by_a_retiring_key_still_verifies(): void
    {
        $token = $this->mint();

        $this->keys->rotate();
        $this->keys->rotate();

        $this->assertNotNull(
            $this->verifier->grantFor($token, $this->domainA, 7),
            '🛑 rotation must not strand an unexpired grant',
        );
    }

    /** And a grant signed by a **retired** key does not. */
    public function test_a_grant_signed_by_a_retired_key_is_refused(): void
    {
        $token = $this->mint();

        $this->keys->rotate();
        $this->keys->rotate();
        $this->keys->rotate(now: time() + GrantKeys::RETIRING_SECONDS + 1);
        $this->keys->forget();

        $this->assertNull($this->verifier->grantFor($token, $this->domainA, 7));
    }

    /**
     * 🛑 {@see GrantKeys::RETIRING_SECONDS} is **derived** from the grant
     * ceiling, not chosen — a retiring key must outlive every grant it signed
     * plus one JWKS cache window.
     */
    public function test_the_retiring_window_outlives_a_grant(): void
    {
        $this->assertGreaterThan(GrantMinter::MAX_TTL_SECONDS, GrantKeys::RETIRING_SECONDS);
        $this->assertGreaterThanOrEqual(
            GrantMinter::MAX_TTL_SECONDS + GrantKeys::JWKS_CACHE_SECONDS,
            GrantKeys::RETIRING_SECONDS,
        );
    }

    /** 🛑 Exactly one key may sign, and the database is what enforces it. */
    public function test_only_one_key_can_be_active(): void
    {
        $this->keys->signing();
        $this->keys->rotate();
        $this->keys->rotate();

        $this->assertSame(
            1,
            GrantSigningKey::query()->where('state', KeyState::Active)->count(),
            '🛑 a unique index over a generated column, not a convention',
        );

        /*
         * And the index itself refuses a second one, which counting after
         * two careful rotations could not show (RM-765, B62-10).
         */
        try {
            $this->keys->create(activate: true);
            $this->fail('a second active key was stored');
        } catch (QueryException $refused) {
            $this->assertStringContainsString('grant_signing_keys_active_unique', $refused->getMessage());
        }
    }

    /**
     * 🛑 The JWKS publishes **public** keys only, in RFC 8037's shape, and
     * names no tenant — `grant_signing_keys` has no `organisation_id` column at
     * all.
     */
    public function test_the_jwks_publishes_only_public_material(): void
    {
        $this->keys->signing();

        $document = $this->keys->jwks();

        $this->assertArrayHasKey('keys', $document);
        $this->assertNotSame([], $document['keys']);

        foreach ($document['keys'] as $jwk) {
            $this->assertSame('OKP', $jwk['kty']);
            $this->assertSame('Ed25519', $jwk['crv']);
            $this->assertSame('EdDSA', $jwk['alg']);
            $this->assertSame('sig', $jwk['use']);

            /* 🛑 `x` only. A `d` member would be the private key, published. */
            $this->assertArrayNotHasKey('d', $jwk);
            $this->assertSame(32, strlen((string) base64_decode(strtr($jwk['x'], '-_', '+/'), true)));
        }

        $this->assertStringNotContainsString(
            'organisation',
            (string) json_encode($document),
            '🛑 the JWKS is public: it must name no tenant',
        );
    }

    /**
     * 🛑 A half-finished rotation **fails** rather than self-healing.
     *
     * Keys exist and none signs: minting a fresh active key here would leave
     * the stalled one behind and make the next rotation's state machine
     * unreadable. §8.12.19's posture — a degraded authorisation component
     * denies — applied to the key store.
     */
    public function test_a_stalled_rotation_refuses_to_mint(): void
    {
        $key = $this->keys->signing();

        $key->forceFill(['state' => KeyState::Retiring, 'retiring_at' => now()])->save();
        $this->keys->forget();

        $this->expectExceptionMessage('finish the rotation');

        $this->keys->signing();
    }

    // ---------------------------------------------------------------- fixtures

    /**
     * A complete claim set for this test's session, domain and version.
     *
     * @return array<string, mixed>
     */
    private function claims(): array
    {
        return [
            'aud' => Uuid::toText($this->domainA),
            'sub' => Uuid::toText($this->session->id),
            'pid' => Uuid::toText($this->session->projectId),
            'vid' => Uuid::toText($this->versionId),
            'vsl' => 'latest',
            'ep' => 7,
            'iat' => time(),
            'exp' => time() + 300,
            'sfc' => 'proxy',
            'lvl' => 'members',
        ];
    }

    private function mint(
        int $authzEpoch = 4,
        int $identityEpoch = 3,
        int $permissionEpoch = 0,
        AccessSurface $surface = AccessSurface::Proxy,
        ?int $ttlSeconds = null,
        ?int $now = null,
    ): string {
        return $this->minter->mint(
            decision: new AccessDecision(
                allowed: true,
                reason: AccessReason::Allowed,
                status: 200,
                required: AccessLevel::Members,
                established: AccessLevel::Members,
                satisfiedBy: AccessLeaf::Binding,
            ),
            reader: ReaderContext::member(bin2hex($this->session->id)),
            session: $this->session,
            domainId: $this->domainA,
            versionId: $this->versionId,
            versionSlug: 'latest',
            authzEpoch: $authzEpoch,
            identityEpoch: $identityEpoch,
            permissionEpoch: $permissionEpoch,
            surface: $surface,
            ttlSeconds: $ttlSeconds,
            now: $now,
        );
    }

    /** @return list<string> */
    private function publishedKids(): array
    {
        $this->keys->forget();

        return array_map(
            static fn (array $jwk): string => $jwk['kid'],
            $this->keys->jwks()['keys'],
        );
    }
}
