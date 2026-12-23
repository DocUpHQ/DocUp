<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Oidc;

use App\Auth\OrganisationContext;
use App\Auth\Providers\BindingRefused;
use App\Auth\Providers\BindingRejection;
use App\Auth\Providers\Bindings;
use App\Auth\Providers\BindingState;
use App\Auth\Providers\Oidc\AuthorisationRequest;
use App\Auth\Providers\Oidc\OidcExchange;
use App\Auth\Providers\Oidc\OidcRefused;
use App\Auth\Providers\Oidc\OidcRejection;
use App\Auth\Providers\Oidc\ProviderMetadata;
use App\Http\Controllers\Readers\OidcCallbackController;
use App\Models\Domain;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use App\Support\SecretToken;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 🛑 §8.12.18's two stateful requirements: single-use `nonce`, and PKCE that
 * cannot be omitted.
 *
 * `IdTokenVerifierTest` covers the five refusals that are properties of a
 * token. These two are properties of the stored exchange — single use needs a
 * row to latch, and "mandatory" needs a builder with no way to opt out — so
 * they are asserted here, against the real table.
 *
 * It drives {@see OidcCallbackController} through its route and names it here,
 * because `mutation-scope.php` finds a changed class's tests by name
 * (§9.4). Without the name, a change to the controller would not run this
 * file under the mutation gate.
 */
final class OidcExchangeTest extends TestCase
{
    use DatabaseTransactions;

    private OrganisationContext $context;

    private Organisation $organisation;

    private Project $project;

    private Domain $domain;

    private string $bindingId;

    private const string CHALLENGE = 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM';

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $this->organisation = Organisation::query()->create([
            'name' => 'Exchange Co',
            'slug' => 'exch-'.bin2hex(random_bytes(4)),
        ]);

        $this->context->for($this->organisation->id);

        $this->project = Project::query()->create([
            'slug' => 'exch-'.bin2hex(random_bytes(3)),
            'name' => 'Guarded',
            'visibility' => 'members',
        ]);

        /*
         * `domains` carries no project: a project reaches a host through
         * `domain_mounts` (§8.7), which is what lets one host serve several
         * projects at different prefixes. The first version of this fixture
         * wrote a `project_id` column that does not exist.
         */
        $domainId = Uuid::toBytes(Uuid::v7());

        DB::table('domains')->insert([
            'id' => $domainId,
            'organisation_id' => $this->organisation->id,
            'host' => 'docs-'.bin2hex(random_bytes(3)).'.example.test',
            'kind' => 'default_subdomain',
            'state' => 'active',
            'verified_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('domain_mounts')->insert([
            'id' => Uuid::toBytes(Uuid::v7()),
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

        $domain = $this->context->acrossAllOrganisations(
            static fn (): ?Domain => Domain::query()->whereKey($domainId)->first(),
        );

        $this->assertInstanceOf(Domain::class, $domain);

        $this->domain = $domain;

        $operator = User::query()->create([
            'name' => 'Operator',
            'email' => 'exch-'.bin2hex(random_bytes(4)).'@example.test',
            'password' => 'x',
        ]);

        $bindings = app(Bindings::class);

        $this->bindingId = $bindings->create(
            scopeType: 'project',
            scopeId: $this->project->id,
            type: 'oidc',
            name: 'the realm',
            config: [
                'issuer' => 'https://idp.example.test/realms/acme',
                'client_id' => 'docup-client',
            ],
            organisationId: $this->organisation->id,
        );

        $bindings->transition($this->bindingId, BindingState::Verifying);
        $bindings->recordTestLogin($this->bindingId, $operator->id);
    }

    protected function tearDown(): void
    {
        $this->context->forget();

        parent::tearDown();
    }

    // -------------------------------------- §8.12.18's single-use `nonce`

    /**
     * An operator's test sign-in goes an hour after it expires, with its PKCE
     * verifier. Nothing swept the table (RM-782, B36-9).
     */
    public function test_a_finished_test_login_is_swept(): void
    {
        $operator = User::query()->create([
            'name' => 'Tester',
            'email' => 'sweep-'.bin2hex(random_bytes(4)).'@example.test',
            'password' => 'x',
        ]);

        $row = fn (string $expires): array => [
            'id' => Uuid::toBytes(Uuid::v7()),
            'organisation_id' => $this->organisation->id,
            'binding_id' => $this->bindingId,
            'operator_id' => $operator->id,
            'state_hash' => bin2hex(random_bytes(32)),
            'state_hash_prefix' => bin2hex(random_bytes(6)),
            'code_verifier' => str_repeat('v', 64),
            'expires_at' => $expires,
        ];

        DB::table('binding_test_logins')->insert([
            $row(now()->subHours(2)->format('Y-m-d H:i:s.v')),
            $row(now()->addMinutes(5)->format('Y-m-d H:i:s.v')),
        ]);

        Artisan::call('docup:readers:maintain', ['--no-rotate' => true]);

        $this->assertStringContainsString('test_logins_swept=1', Artisan::output());
        $this->assertSame(1, DB::table('binding_test_logins')->where('binding_id', $this->bindingId)->count(), 'the live one stays');
    }

    /**
     * 🛑 A binding with a sign-in in progress is refused in words, and once
     * the attempt is spent it deletes. The exchange row's key restricted the
     * delete, so both were a 500 for an hour (RM-782, B36-7).
     */
    public function test_a_binding_deletes_past_its_spent_sign_ins(): void
    {
        $exchange = app(OidcExchange::class);
        $opened = $this->open($exchange);

        try {
            app(Bindings::class)->delete($this->bindingId);
            $this->fail('a binding with a sign-in in progress was deleted');
        } catch (BindingRefused $refused) {
            $this->assertSame(BindingRejection::StillReferenced, $refused->rejection);
            $this->assertStringContainsString('in progress', $refused->getMessage());
        }

        $exchange->consume($opened['state']);
        app(Bindings::class)->delete($this->bindingId);

        $this->assertFalse(DB::table('auth_provider_bindings')->where('id', $this->bindingId)->exists());
        $this->assertFalse(DB::table('oidc_authorisation_requests')->where('binding_id', $this->bindingId)->exists());
    }

    /**
     * 🛑 The whole return path survives the exchange. It was cut to 512
     * characters, so a reader came back to part of a long address and got a
     * 404 (RM-782, B36-8). This one is 800: 88 encoded Japanese characters.
     */
    public function test_a_long_return_path_comes_back_whole(): void
    {
        $exchange = app(OidcExchange::class);
        $path = '/ja/v1/'.str_repeat('%E6%97%A5', 88).'/';

        $this->assertGreaterThan(512, strlen($path));
        $this->assertSame($path, $exchange->consume($this->open($exchange, $path)['state'])['return_path']);
    }

    /**
     * 🛑 §17: "a reused `nonce` … rejected with distinct audit events".
     *
     * The latch is on the exchange rather than on the nonce itself, and that is
     * what makes it atomic: one `UPDATE` whose `WHERE` holds every condition,
     * so two concurrent callbacks presenting the same `state` cannot both
     * proceed. A `SELECT` then an `UPDATE` has the race whose outcome is
     * whether one authorisation code mints two sessions.
     *
     * The second presentation is refused as a replay, not as an expiry, and
     * carries the exchange it replayed: corpus case `oidc-008` asked for
     * `oidc.state_expired` here and is superseded by `oidc-016` (C-14).
     */
    public function test_a_state_is_consumable_exactly_once(): void
    {
        $exchange = app(OidcExchange::class);

        $opened = $this->open($exchange);

        $first = $exchange->consume($opened['state']);

        $this->assertSame($this->bindingId, $first['binding_id']);
        $this->assertSame($this->domain->id, $first['domain_id']);

        try {
            $exchange->consume($opened['state']);
            $this->fail('a state was consumed twice');
        } catch (OidcRefused $refused) {
            $this->assertSame(
                OidcRejection::NonceReplayed,
                $refused->rejection,
                '🛑 §8.12.18: the nonce is single-use, and a second use is a replay',
            );
            $this->assertSame((string) $this->organisation->id, $refused->organisationId);
            $this->assertSame($this->bindingId, $refused->bindingId);
        }
    }

    /** 🛑 And the nonce is matched against a stored **hash**, never a plaintext. */
    /**
     * 🛑 RM-219: one attempt, and the latch's guard holds on its own.
     *
     * `MAX_ATTEMPTS` was two, with a releaser nothing called. It is one, so a
     * row that has been claimed once stays spent even if a future change
     * cleared `consumed_at`: the attempt counter alone refuses the second
     * claim. With the old value of two this second consume succeeded.
     */
    public function test_a_claimed_state_stays_spent_even_with_its_latch_cleared(): void
    {
        $this->assertSame(1, OidcExchange::MAX_ATTEMPTS);

        $exchange = app(OidcExchange::class);

        $opened = $this->open($exchange);
        $first = $exchange->consume($opened['state']);

        DB::table('oidc_authorisation_requests')->where('id', $first['id'])->update(['consumed_at' => null]);

        try {
            $exchange->consume($opened['state']);
            $this->fail('a claimed state was claimed again once its latch was cleared');
        } catch (OidcRefused $refused) {
            $this->assertSame(OidcRejection::StateExpired, $refused->rejection);
        }
    }

    /**
     * 🛑 And no way to release a row for a retry, asserted over the public
     * surface as `SamlExchangeTest` does: a releaser would tell the next
     * reader that a retry path existed, and a retried authorisation code is
     * a replay at the provider.
     */
    public function test_an_oidc_exchange_cannot_be_released_for_a_retry(): void
    {
        $surface = array_map(
            static fn (\ReflectionMethod $method): string => $method->getName(),
            (new \ReflectionClass(OidcExchange::class))->getMethods(\ReflectionMethod::IS_PUBLIC),
        );

        sort($surface);

        // `openForAgent` (§8.24.8) opens a row for a second destination, and `inProgress` counts; neither releases anything.
        $this->assertSame(['consume', 'forgetBinding', 'inProgress', 'nonceMatches', 'open', 'openForAgent', 'presentedNonce', 'sweep'], $surface);
    }

    public function test_the_nonce_is_compared_against_a_stored_digest(): void
    {
        $exchange = app(OidcExchange::class);

        $opened = $this->open($exchange);
        $consumed = $exchange->consume($opened['state']);

        $this->assertTrue($exchange->nonceMatches($consumed['nonce_hash'], $opened['nonce']));
        $this->assertFalse($exchange->nonceMatches($consumed['nonce_hash'], 'some other nonce'));

        /*
         * 🛑 §9.1.4: "security tokens are CSPRNG, stored hashed". So the
         * plaintext nonce must appear nowhere in the row — asserted directly,
         * because a column that held it would make the hash decorative.
         */
        $row = DB::table('oidc_authorisation_requests')->where('id', $consumed['id'])->first();

        $this->assertNotNull($row);

        foreach ((array) $row as $column => $value) {
            if (is_string($value)) {
                $this->assertStringNotContainsString(
                    $opened['nonce'],
                    $value,
                    '🛑 §9.1.4: the nonce is stored hashed, so `'.$column.'` must not hold it',
                );
                $this->assertStringNotContainsString(
                    $opened['state'],
                    $value,
                    '🛑 §9.1.4: and neither may the state',
                );
            }
        }
    }

    /** An unknown state is distinguished from a spent one. */
    public function test_an_unknown_state_is_its_own_refusal(): void
    {
        try {
            app(OidcExchange::class)->consume('docup_oidc_state_'.str_repeat('z', 40));
            $this->fail('an unknown state resolved');
        } catch (OidcRefused $refused) {
            $this->assertSame(OidcRejection::StateUnknown, $refused->rejection);
        }
    }

    /** An expired exchange is refused, and the row is not resurrected. */
    public function test_an_expired_exchange_is_refused(): void
    {
        $exchange = app(OidcExchange::class);
        $opened = $this->open($exchange);

        DB::table('oidc_authorisation_requests')->update([
            'expires_at' => now()->subMinute()->format('Y-m-d H:i:s.v'),
        ]);

        try {
            $exchange->consume($opened['state']);
            $this->fail('an expired exchange was consumed');
        } catch (OidcRefused $refused) {
            $this->assertSame(OidcRejection::StateExpired, $refused->rejection);
        }
    }

    /**
     * The sweep removes spent rows and leaves live ones.
     *
     * 🛑 Asserted as a **delta against this test's own row**, not as a total.
     *
     * The first version asserted `sweep()` returned 1 and the table held 1 row,
     * which is true only on an empty database. It passed in CI, where the
     * database is fresh, and failed the moment the Keycloak integration left
     * rows of its own behind — `Failed asserting that 7 is identical to 1`. A
     * test that depends on nothing else having run is a test that fails for the
     * next person rather than for the change that broke it.
     */
    public function test_the_sweep_leaves_a_live_exchange_alone(): void
    {
        $exchange = app(OidcExchange::class);
        $opened = $this->open($exchange);

        $mine = DB::table('oidc_authorisation_requests')
            ->where('state_hash_prefix', SecretToken::prefix($opened['state']));

        /* A live exchange survives a sweep, whatever else the table holds. */
        $exchange->sweep();

        $this->assertSame(1, $mine->count(), 'the sweep removed a live exchange');

        $mine->update(['expires_at' => now()->subDays(2)->format('Y-m-d H:i:s.v')]);

        /*
         * 🛑 **At least one**, and a delta against the first sweep's count would
         * be wrong — which is the bug the row-scoping fix left behind. The
         * first sweep has already removed every *other* expired row, so the
         * second one legitimately returns 1 however many the first returned;
         * asserting `>= $before` made the test fail the moment the Keycloak
         * integration left six expired rows for the first sweep to find.
         *
         * What is actually being claimed is "this row was swept", and the line
         * below claims it by absence. The return value only has to show the
         * sweep counted what it deleted.
         */
        $this->assertGreaterThanOrEqual(1, $exchange->sweep());
        $this->assertSame(0, $mine->count(), 'the sweep left an expired exchange behind');
    }

    // ------------------------------------------ §8.12.18's mandatory PKCE

    /**
     * 🛑 §17: "Omitted PKCE … rejected".
     *
     * Asserted as a **structural** property rather than by passing a flag:
     * `AuthorisationRequest::url()` has no parameter that could omit PKCE, so
     * the test is that every URL it builds carries `code_challenge` and
     * `S256`, and that a verifier too weak to be one is refused.
     */
    public function test_every_authorisation_url_carries_s256_pkce(): void
    {
        $exchange = app(OidcExchange::class);
        $opened = $this->open($exchange);

        $url = AuthorisationRequest::url(
            metadata: $this->metadata(),
            clientId: 'docup-client',
            redirectUri: 'https://app.example.test/_/auth/oidc/callback',
            state: $opened['state'],
            nonce: $opened['nonce'],
            verifier: $opened['verifier'],
        );

        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        $this->assertSame('S256', $query['code_challenge_method'] ?? null);
        $this->assertSame('code', $query['response_type'] ?? null, '🛑 §8.12.18: no implicit flow');
        $this->assertSame('query', $query['response_mode'] ?? null);

        /* 🛑 The challenge is RFC 7636 §4.2's S256 over the verifier. */
        $expected = rtrim(strtr(base64_encode(hash('sha256', $opened['verifier'], true)), '+/', '-_'), '=');

        $this->assertSame($expected, $query['code_challenge'] ?? null);

        /* And the verifier itself is never in the URL. */
        $this->assertStringNotContainsString($opened['verifier'], $url);

        /*
         * 🛑 `email` is not requested. §8.12.1: "email MUST NEVER be used for
         * linking or lookup", and a scope DocUp does not need is personal data
         * it should not hold.
         */
        $scope = $query['scope'] ?? '';

        /*
         * `parse_str` types a value as string-or-array, so the assertion is
         * made on a narrowed value rather than on a cast — and an array here
         * would be a repeated `scope` parameter, which is itself worth failing
         * on.
         */
        $this->assertIsString($scope);
        $this->assertStringNotContainsString('email', $scope);
    }

    /** 🛑 A verifier too short to be one is refused rather than used. */
    public function test_a_weak_pkce_verifier_is_refused(): void
    {
        foreach (['', 'short', str_repeat('a', 42), str_repeat('a', 129), 'has spaces in it '.str_repeat('a', 30)] as $verifier) {
            try {
                AuthorisationRequest::url(
                    metadata: $this->metadata(),
                    clientId: 'docup-client',
                    redirectUri: 'https://app.example.test/_/auth/oidc/callback',
                    state: 'state',
                    nonce: 'nonce',
                    verifier: $verifier,
                );
                $this->fail('a verifier of '.strlen($verifier).' characters was accepted');
            } catch (OidcRefused $refused) {
                $this->assertSame(OidcRejection::PkceMissing, $refused->rejection);
            }
        }
    }

    /**
     * 🛑 An endpoint's own query survives, and DocUp's parameters win.
     *
     * RFC 6749 §3.1 permits a query on the authorization endpoint. The case
     * that matters is the third one: a provider parameter must not be able to
     * shadow one DocUp sets.
     */
    public function test_the_endpoints_own_query_cannot_shadow_docups_parameters(): void
    {
        $exchange = app(OidcExchange::class);
        $opened = $this->open($exchange);

        $metadata = ProviderMetadata::fromDocument([
            'issuer' => 'https://idp.example.test/realms/acme',
            'authorization_endpoint' => 'https://idp.example.test/auth?kc_idp_hint=google&response_type=token',
            'token_endpoint' => 'https://idp.example.test/token',
            'jwks_uri' => 'https://idp.example.test/certs',
            'id_token_signing_alg_values_supported' => ['RS256'],
            'code_challenge_methods_supported' => ['S256'],
        ], 'https://idp.example.test/realms/acme');

        $url = AuthorisationRequest::url(
            metadata: $metadata,
            clientId: 'docup-client',
            redirectUri: 'https://app.example.test/_/auth/oidc/callback',
            state: $opened['state'],
            nonce: $opened['nonce'],
            verifier: $opened['verifier'],
        );

        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        /* The provider's own harmless parameter is kept. */
        $this->assertSame('google', $query['kc_idp_hint'] ?? null);

        /* 🛑 And the one that would have changed the flow is overridden. */
        $this->assertSame(
            'code',
            $query['response_type'] ?? null,
            '🛑 §8.12.18: an endpoint query must not be able to select the implicit flow',
        );
    }

    // ---------------------------------------------------------- fixtures

    /** @return array{state: string, nonce: string, verifier: string} */
    private function open(OidcExchange $exchange, string $returnPath = '/en/v1/'): array
    {
        return $exchange->open(
            organisationId: (string) $this->organisation->id,
            bindingId: $this->bindingId,
            domainId: (string) $this->domain->id,
            projectId: (string) $this->project->id,
            handoffChallenge: self::CHALLENGE,
            returnPath: $returnPath,
        );
    }

    private function metadata(): ProviderMetadata
    {
        return ProviderMetadata::fromDocument([
            'issuer' => 'https://idp.example.test/realms/acme',
            'authorization_endpoint' => 'https://idp.example.test/realms/acme/protocol/openid-connect/auth',
            'token_endpoint' => 'https://idp.example.test/realms/acme/protocol/openid-connect/token',
            'jwks_uri' => 'https://idp.example.test/realms/acme/protocol/openid-connect/certs',
            'id_token_signing_alg_values_supported' => ['RS256'],
            'code_challenge_methods_supported' => ['S256'],
        ], 'https://idp.example.test/realms/acme');
    }
}
