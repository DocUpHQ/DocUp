<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Auth\ApiTokens;
use App\Auth\Capability;
use App\Auth\Exceptions\TokenRejected;
use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Auth\Scope;
use App\Models\ApiToken;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use App\Support\Refusal;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * §8.19.2's bearer tokens (§8.19.1).
 *
 * 🛑 **The endpoint that nearly shipped as an escalation primitive.**
 * {@see ApiTokens::mint()} refuses to mint beyond the minter's capabilities,
 * resolved against the **user**, through
 * `RoleResolver::capabilitiesAnywhereIn()`. That is the complete rule in the
 * dashboard, where the actor *is* a person. Over §8.19.1's API the actor is a
 * credential, and the entire reason an operator issues a narrow one is that it
 * is narrower than they are: a CI token carrying `project.version.publish` and
 * `token.mint`, held by an organisation administrator, would have been able to
 * mint a token holding everything that administrator holds. One call, and the
 * narrowing bought nothing.
 *
 * The finding was recorded before this endpoint existed, which is why it is
 * tested here rather than fixed here: a rule nothing could violate because
 * nothing could reach it has its first real test in the endpoint that can.
 */
final class TokenApiTest extends TestCase
{
    use DatabaseTransactions;

    private OrganisationContext $context;

    private User $operator;

    private Organisation $organisation;

    protected function setUp(): void
    {
        parent::setUp();

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $this->operator = User::query()->create([
            'name' => 'Operator',
            'email' => 'tokens-'.bin2hex(random_bytes(4)).'@example.test',
            'password' => 'x',
        ]);

        DB::table('role_assignments')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => null,
            'subject_type' => 'user',
            'subject_id' => $this->operator->id,
            'scope_type' => 'installation',
            'scope_id' => null,
            'role' => Role::InstallationOwner->value,
            'source' => 'manual',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->organisation = Organisation::query()->create([
            'slug' => 'tokens-'.bin2hex(random_bytes(4)),
            'name' => 'Token Co',
            'default_timezone' => 'UTC',
        ]);

        $this->context->forget();
    }

    protected function tearDown(): void
    {
        $this->context->forget();

        parent::tearDown();
    }

    /**
     * 🛑 The escalation, refused — and the second half of this test is what
     * makes the first half mean anything.
     *
     * A credential carrying two capabilities asks for a third its **holder**
     * holds. Refused. Then the same capability is minted through the dashboard
     * path by the same person and succeeds, which proves the refusal was the
     * credential's limit rather than the user's.
     */
    public function test_a_narrow_credential_cannot_mint_a_capability_its_holder_holds(): void
    {
        [, $narrow] = $this->mintFor([Capability::TokenMint, Capability::ProjectView]);

        $this->withToken($narrow)
            ->postJson('/api/v3/tokens', [
                'name' => 'Escalated',
                'capabilities' => [Capability::ProjectDelete->value],
            ])
            ->assertStatus(422)
            ->assertJsonPath('error', 'token.exceeds_credential')
            ->assertJsonPath('message', 'This credential does not carry project.delete.');

        $this->assertSame(0, $this->tokensNamed('Escalated'), 'nothing was minted');

        /*
         * 🛑 The same capability, the same person, through the path whose clamp
         * is the user's. It succeeds — so the 422 above was not "you may not
         * have this", it was "this credential may not grant it".
         */
        $this->context->for($this->organisation->id);

        [$direct] = app(ApiTokens::class)->mint(
            user: $this->operator,
            organisation: $this->organisation,
            name: 'Dashboard',
            capabilities: [Capability::ProjectDelete],
        );

        $this->context->forget();

        $this->assertTrue($direct->grants(Capability::ProjectDelete));
    }

    /**
     * 🛑 A credential may narrow its scope and never widen it.
     *
     * Separate from the capability clamp because the capability lists here are
     * identical and only the reach differs — a comparison of capabilities sees
     * nothing wrong with this request.
     */
    public function test_a_credential_cannot_widen_its_scope_past_its_own(): void
    {
        [, $token] = $this->mintFor([Capability::TokenMint, Capability::ProjectView]);

        $this->withToken($token)
            ->postJson('/api/v3/tokens', [
                'name' => 'Installation wide',
                'capabilities' => [Capability::ProjectView->value],
                'scope' => Scope::Installation->value,
            ])
            ->assertStatus(422)
            ->assertJsonPath('error', 'token.exceeds_credential_scope');

        /*
         * The identical request at the credential's own scope is created, so
         * the refusal was the widening and not the request.
         */
        $this->withToken($token)
            ->postJson('/api/v3/tokens', [
                'name' => 'Installation wide',
                'capabilities' => [Capability::ProjectView->value],
                'scope' => Scope::Organisation->value,
            ])
            ->assertCreated()
            ->assertJsonPath('data.scope', 'organisation');
    }

    /**
     * 🛑 RM-497: a network-bound credential cannot mint its way out of its
     * network or past its own expiry. Leaving the range out inherits it,
     * naming a wider one is refused, and the new token expires with the
     * credential. The record names the token that minted it.
     */
    public function test_a_bound_credential_mints_only_inside_its_network_and_lifetime(): void
    {
        $this->context->for($this->organisation->id);

        [$bound] = app(ApiTokens::class)->mint(
            user: $this->operator,
            organisation: $this->organisation,
            name: 'Runner',
            capabilities: [Capability::TokenMint, Capability::ProjectView],
            expiresAt: now()->addDay(),
            cidrAllowlist: '10.0.0.0/8',
        );

        try {
            app(ApiTokens::class)->mintOnBehalfOf(
                credential: $bound,
                name: 'Longer lived',
                capabilities: [Capability::ProjectView],
                expiresAt: now()->addMonth(),
            );
            $this->fail('a token outlived the credential that minted it');
        } catch (TokenRejected $refused) {
            $this->assertSame('token.exceeds_credential_lifetime', $refused->identifier());
        }

        [$inherited] = app(ApiTokens::class)->mintOnBehalfOf(
            credential: $bound,
            name: 'Child',
            capabilities: [Capability::ProjectView],
        );
        $this->assertSame('10.0.0.0/8', $inherited->cidr_allowlist, 'the range is inherited');
        $this->assertFalse($inherited->expires_at->greaterThan($bound->expires_at), 'and the lifetime capped');
        $this->assertTrue(DB::table('audit_events')->where('action', 'token.minted')->where('subject_id', $inherited->id)
            ->where('payload->via_token', Uuid::toText($bound->id))->exists());

        [$narrower] = app(ApiTokens::class)->mintOnBehalfOf(
            credential: $bound,
            name: 'Narrower',
            capabilities: [Capability::ProjectView],
            cidrAllowlist: '10.1.0.0/16',
        );
        $this->assertSame('10.1.0.0/16', $narrower->cidr_allowlist);

        foreach (['0.0.0.0/0', '10.0.0.0/7', '192.168.0.0/24'] as $wider) {
            try {
                app(ApiTokens::class)->mintOnBehalfOf(
                    credential: $bound,
                    name: 'Wider',
                    capabilities: [Capability::ProjectView],
                    cidrAllowlist: $wider,
                );
                $this->fail("a /8 credential minted {$wider}");
            } catch (TokenRejected $refused) {
                $this->assertSame('token.exceeds_credential_network', $refused->identifier());
            }
        }
    }

    /**
     * 🛑 The service refuses a narrowed credential too, independently of the
     * middleware.
     *
     * `Capability::TokenMint` applies at organisation scope, so
     * `ApiToken::reaches()` already refuses a project-scoped credential this
     * route — its own comment names minting as the example. This asserts the
     * **second** derivation: the clamp in the service, reached directly, so the
     * day somebody gives `token.mint` a narrower scope the refusal does not
     * depend on a middleware nobody re-read.
     */
    public function test_the_service_refuses_a_project_scoped_credential_minting_wider(): void
    {
        [, $broad] = $this->mintFor([Capability::TokenMint, Capability::ProjectCreate, Capability::ProjectView]);

        $this->withToken($broad)
            ->postJson('/api/v3/projects', ['slug' => 'widget', 'name' => 'Widget'])
            ->assertCreated();

        $this->context->for($this->organisation->id);

        $project = Project::query()->where('slug', 'widget')->sole();

        [$scoped] = app(ApiTokens::class)->mint(
            user: $this->operator,
            organisation: $this->organisation,
            name: 'Project CI',
            capabilities: [Capability::TokenMint, Capability::ProjectView],
            scope: Scope::Project,
            scopeId: $project->id,
        );

        try {
            app(ApiTokens::class)->mintOnBehalfOf(
                credential: $scoped,
                name: 'Widened',
                capabilities: [Capability::ProjectView],
                scope: Scope::Organisation,
            );

            $this->fail('a project-scoped credential minted an organisation-scoped token');
        } catch (TokenRejected $refused) {
            $this->assertSame('token.exceeds_credential_scope', $refused->identifier());
        }

        /* Its own scope and its own subject is permitted: that is a copy. */
        [$copy] = app(ApiTokens::class)->mintOnBehalfOf(
            credential: $scoped,
            name: 'Copy',
            capabilities: [Capability::ProjectView],
            scope: Scope::Project,
            scopeId: $project->id,
        );

        $this->assertSame($project->id, $copy->scope_id);

        $this->context->forget();
    }

    /**
     * 🛑 Nothing derived from the secret is ever published, and the key set is
     * asserted **whole** rather than field by field.
     *
     * A list of `assertArrayNotHasKey` calls only forbids the fields somebody
     * thought of; a column added to this table in a later phase would appear in
     * the response and pass every one of them. `token_hash_prefix` is the trap
     * here — it reads as a harmless display aid and is twelve published
     * characters of the hash, which is an offline oracle.
     */
    public function test_the_response_never_carries_anything_derived_from_the_secret(): void
    {
        [, $plaintext] = $this->mintFor([Capability::TokenMint, Capability::ProjectView]);

        $created = $this->withToken($plaintext)
            ->postJson('/api/v3/tokens', [
                'name' => 'CI',
                'capabilities' => [Capability::ProjectView->value],
            ])
            ->assertCreated()
            ->json();

        $this->assertIsArray($created);
        $this->assertIsArray($created['data']);

        $this->assertSame(
            [
                'id', 'name', 'scope', 'scope_id', 'capabilities', 'cidr_allowlist',
                'usable', 'expires_at', 'last_used_at', 'revoked_at', 'rotated_from',
                'created_at',
            ],
            array_keys($created['data']),
            '🛑 §8.19.2: the token body is a positive list, so a new column is absent until named',
        );

        $listing = $this->withToken($plaintext)->getJson('/api/v3/tokens')->assertOk();

        $this->context->for($this->organisation->id);
        $minted = ApiToken::query()->where('name', 'CI')->sole();
        $this->context->forget();

        $body = $listing->content();

        $this->assertStringNotContainsString($minted->token_hash, $body);
        $this->assertStringNotContainsString($minted->token_hash_prefix, $body);
        $this->assertStringNotContainsString($plaintext, $body);
        $this->assertArrayNotHasKey('token', (array) $listing->json());
    }

    /**
     * The plaintext is returned once, by the mint, and it works.
     *
     * Asserting that it authenticates is the part worth keeping: a response
     * that carried a truncated or re-encoded secret would pass every assertion
     * about its shape.
     */
    public function test_the_plaintext_is_returned_once_and_authenticates(): void
    {
        [, $plaintext] = $this->mintFor([Capability::TokenMint, Capability::OrganisationView]);

        $minted = $this->withToken($plaintext)
            ->postJson('/api/v3/tokens', [
                'name' => 'Reader',
                'capabilities' => [Capability::OrganisationView->value],
            ])
            ->assertCreated()
            ->json();

        $this->assertIsArray($minted);
        $this->assertIsString($minted['token']);
        $this->assertStringStartsWith('docup_pat_', $minted['token']);

        $this->withToken($minted['token'])
            ->getJson('/api/v3/organisation')
            ->assertOk();

        $this->assertIsArray($minted['data']);

        $shown = $this->withToken($plaintext)
            ->getJson('/api/v3/tokens/'.$minted['data']['id'])
            ->assertOk()
            ->json();

        $this->assertIsArray($shown);
        $this->assertArrayNotHasKey('token', $shown);
    }

    /**
     * 🛑 Rotation returns a plaintext, so it carries the same escalation as a
     * mint — and the caller names no capabilities at all, which is exactly why
     * the clamp is easy to omit here.
     */
    public function test_a_rotation_is_clamped_to_the_credential_that_asks(): void
    {
        $this->context->for($this->organisation->id);

        [$broad] = app(ApiTokens::class)->mint(
            user: $this->operator,
            organisation: $this->organisation,
            name: 'Broad',
            capabilities: [Capability::ProjectDelete, Capability::ProjectView],
        );

        $this->context->forget();

        [, $narrow] = $this->mintFor([Capability::TokenMint, Capability::ProjectView]);

        $this->withToken($narrow)
            ->postJson('/api/v3/tokens/'.$broad->uuid.'/rotate')
            ->assertStatus(422)
            ->assertJsonPath('error', 'token.exceeds_credential');

        $this->assertNull($broad->successor()->first(), 'nothing was rotated');

        /* A credential that does carry the set may rotate it. */
        [, $capable] = $this->mintFor([
            Capability::TokenMint,
            Capability::ProjectDelete,
            Capability::ProjectView,
        ]);

        $this->withToken($capable)
            ->postJson('/api/v3/tokens/'.$broad->uuid.'/rotate')
            ->assertCreated()
            ->assertJsonPath('data.rotated_from', $broad->uuid);
    }

    /**
     * Another holder's token is **not found**, not forbidden.
     *
     * §8.2.2's rule applied inside a tenant: what is being concealed is not a
     * project in another organisation but whether a colleague holds a
     * credential by that identifier.
     */
    public function test_another_holders_token_is_not_found(): void
    {
        $this->context->spanAllOrganisations();

        $colleague = User::query()->create([
            'name' => 'Colleague',
            'email' => 'tokens-'.bin2hex(random_bytes(4)).'@example.test',
            'password' => 'x',
        ]);

        DB::table('role_assignments')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'subject_type' => 'user',
            'subject_id' => $colleague->id,
            'scope_type' => 'organisation',
            'scope_id' => $this->organisation->id,
            'role' => Role::OrgAdmin->value,
            'source' => 'manual',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->context->for($this->organisation->id);

        [$theirs] = app(ApiTokens::class)->mint(
            user: $colleague,
            organisation: $this->organisation,
            name: 'Theirs',
            capabilities: [Capability::ProjectView],
        );

        $this->context->forget();

        [, $mine] = $this->mintFor([Capability::TokenMint, Capability::TokenRevoke]);

        $this->withToken($mine)
            ->getJson('/api/v3/tokens/'.$theirs->uuid)
            ->assertNotFound()
            ->assertJsonPath('error', 'not_found');

        $this->withToken($mine)
            ->deleteJson('/api/v3/tokens/'.$theirs->uuid)
            ->assertNotFound();

        $this->assertNull($theirs->refresh()->revoked_at, 'their credential is untouched');

        $listed = $this->withToken($mine)->getJson('/api/v3/tokens')->assertOk()->json('data');

        $this->assertIsArray($listed);

        foreach ($listed as $row) {
            $this->assertIsArray($row);
            $this->assertNotSame($theirs->uuid, $row['id']);
        }
    }

    /** Revocation takes its own capability, and the revoked secret stops working. */
    public function test_revocation_takes_its_own_capability_and_stops_the_secret(): void
    {
        [, $mintOnly] = $this->mintFor([Capability::TokenMint, Capability::OrganisationView]);

        $minted = $this->withToken($mintOnly)
            ->postJson('/api/v3/tokens', [
                'name' => 'Doomed',
                'capabilities' => [Capability::OrganisationView->value],
            ])
            ->assertCreated()
            ->json();

        $this->assertIsArray($minted);
        $this->assertIsArray($minted['data']);
        $this->assertIsString($minted['token']);

        $this->withToken($mintOnly)
            ->deleteJson('/api/v3/tokens/'.$minted['data']['id'])
            ->assertForbidden();

        [, $revoker] = $this->mintFor([Capability::TokenMint, Capability::TokenRevoke, Capability::OrganisationView]);

        $this->withToken($revoker)
            ->deleteJson('/api/v3/tokens/'.$minted['data']['id'])
            ->assertNoContent();

        /*
         * 🛑 The revoked secret answers the same 401 a secret that never
         * existed does — `ApiTokens::find()`'s rule, asserted from outside.
         */
        $this->withToken($minted['token'])
            ->getJson('/api/v3/organisation')
            ->assertUnauthorized();
    }

    /**
     * The vocabulary and the limits are published, and the vocabulary is asked
     * of the enum.
     *
     * 🛑 So §8.13.6's prohibition is published from the same predicate that
     * enforces it: a capability added in a later phase and marked
     * installation-administrative is absent here the day it exists, without
     * anybody editing a list.
     */
    public function test_the_vocabulary_and_the_limits_are_published(): void
    {
        [$credential, $plaintext] = $this->mintFor([Capability::TokenMint, Capability::ProjectView]);

        $body = $this->withToken($plaintext)->getJson('/api/v3/tokens')->assertOk()->json();

        $this->assertIsArray($body);
        $this->assertIsArray($body['capabilities']);
        $this->assertNotSame([], $body['capabilities']);

        foreach ($body['capabilities'] as $value) {
            $this->assertIsString($value);
            $capability = Capability::tryFrom($value);
            $this->assertNotNull($capability, $value.' is not a capability');
            $this->assertFalse(
                $capability->isInstallationAdministrative(),
                '🛑 §8.13.6: '.$value.' is installation-administrative and no token may hold it',
            );
        }

        $this->assertSame($credential->capabilities, $body['mintable']);
        $this->assertSame(ApiTokens::DEFAULT_LIFETIME_DAYS, $body['limits']['default_lifetime_days']);
        $this->assertSame(ApiTokens::MAXIMUM_LIFETIME_DAYS, $body['limits']['maximum_lifetime_days']);
        $this->assertSame(ApiTokens::MAX_CIDR_ENTRIES, $body['limits']['max_cidr_entries']);

        /* A capability this build does not define is a stable 422, not a 500. */
        $this->withToken($plaintext)
            ->postJson('/api/v3/tokens', [
                'name' => 'Typo',
                'capabilities' => ['project.publish'],
            ])
            ->assertStatus(422)
            ->assertJsonPath('error', 'token.capability_unknown');

        $this->withToken($plaintext)
            ->postJson('/api/v3/tokens', [
                'name' => 'Typo',
                'capabilities' => [Capability::ProjectView->value],
                'scope' => 'galaxy',
            ])
            ->assertStatus(422)
            ->assertJsonPath('error', 'token.scope_unknown');
    }

    /**
     * 🛑 Every refusal this service states arrives as a 422 with its
     * identifier, not a 500.
     *
     * The reason the whole family was turned into a {@see Refusal}
     * this phase: twelve factories with no identifier rendered as 500, and a
     * 500 is the answer a CI script retries.
     */
    public function test_the_lifetime_cap_is_a_422_with_its_identifier(): void
    {
        [, $plaintext] = $this->mintFor([Capability::TokenMint, Capability::ProjectView]);

        $this->withToken($plaintext)
            ->postJson('/api/v3/tokens', [
                'name' => 'Forever',
                'capabilities' => [Capability::ProjectView->value],
                'expires_at' => now()->addDays(ApiTokens::MAXIMUM_LIFETIME_DAYS + 10)->toJSON(),
            ])
            ->assertStatus(422)
            ->assertJsonPath('error', 'token.expiry_too_far')
            ->assertJsonPath('message', 'Token lifetime is capped at 365 days.');

        $this->withToken($plaintext)
            ->postJson('/api/v3/tokens', [
                'name' => 'Bound to nothing',
                'capabilities' => [Capability::ProjectView->value],
                'cidr_allowlist' => 'office',
            ])
            ->assertStatus(422)
            ->assertJsonPath('error', 'token.cidr_invalid');
    }

    /**
     * 🛑 A project token with no project is refused, and no row is written.
     * It stored the organisation's id in its place: a secret shown once that
     * every later call refused (RM-805, B19-13).
     */
    public function test_a_project_scope_without_a_project_is_refused(): void
    {
        [, $plaintext] = $this->mintFor([Capability::TokenMint, Capability::ProjectView]);

        $this->withToken($plaintext)
            ->postJson('/api/v3/tokens', [
                'name' => 'Nowhere',
                'capabilities' => [Capability::ProjectView->value],
                'scope' => 'project',
            ])
            ->assertStatus(422);

        $this->assertSame(0, $this->tokensNamed('Nowhere'));
    }

    /**
     * Using a token moves `last_used_at` and leaves `updated_at`, which says
     * when the token was last changed. Every request rewrote it (RM-808,
     * B22-12).
     */
    public function test_using_a_token_leaves_updated_at_alone(): void
    {
        [$token, $plaintext] = $this->mintFor([Capability::OrganisationView]);
        $this->travel(5)->minutes();

        $this->withToken($plaintext)->getJson('/api/v3/organisation')->assertOk();

        $row = DB::table('api_tokens')->where('id', $token->id)->first(['updated_at', 'last_used_at']);
        $this->assertNotNull($row);
        $this->assertSame((string) $token->updated_at?->format('Y-m-d H:i:s'), substr((string) $row->updated_at, 0, 19), 'using the token rewrote updated_at');
        $this->assertNotNull($row->last_used_at);
        $this->assertGreaterThan((string) $row->updated_at, (string) $row->last_used_at);
    }

    /** How many live rows carry a name, spanning the tenant the request left behind. */
    private function tokensNamed(string $name): int
    {
        $this->context->spanAllOrganisations();

        $count = ApiToken::query()->where('name', $name)->count();

        $this->context->forget();

        return $count;
    }

    /**
     * @param  list<Capability>  $capabilities
     * @return array{0: ApiToken, 1: string}
     */
    private function mintFor(array $capabilities): array
    {
        $this->context->for($this->organisation->id);

        [$token, $plaintext] = app(ApiTokens::class)->mint(
            user: $this->operator,
            organisation: $this->organisation,
            name: 'cred-'.bin2hex(random_bytes(3)),
            capabilities: $capabilities,
        );

        $this->context->forget();

        return [$token, (string) $plaintext];
    }
}
