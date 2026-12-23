<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Auth\ApiTokens;
use App\Auth\Capability;
use App\Auth\Exceptions\TokenRejected;
use App\Auth\Exceptions\TokenRejection;
use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Auth\Scope;
use App\Models\ApiToken;
use App\Models\Organisation;
use App\Models\User;
use App\Support\Uuid;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

/**
 * 🛑 §8.13.6's tokens, driven through {@see ApiTokens} directly.
 *
 * The API tests show a token working or refused. They cannot show what a
 * mint records in the audit chain, which organisation a token belongs to
 * when the request is in another tenant's context, where each limit on a
 * CIDR binding falls, or which refusal a credential minting past its own
 * scope receives. This file asks the class itself.
 */
final class ApiTokensTest extends TestCase
{
    use DatabaseTransactions;

    private OrganisationContext $context;

    private Organisation $organisation;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $this->organisation = $this->organisation('tokens');
        $this->admin = User::query()->create([
            'name' => 'Token Admin',
            'email' => 'tokens-'.bin2hex(random_bytes(4)).'@example.test',
            'password' => 'x',
        ]);
        $this->grant($this->admin, $this->organisation);

        $this->context->forget();
    }

    protected function tearDown(): void
    {
        $this->context->forget();

        parent::tearDown();
    }

    // ------------------------------------------------------------ minting

    /**
     * A token belongs to the organisation it was minted for, even when the
     * request that minted it is in another tenant's context, and the mint
     * is audited with the powers it was given.
     */
    public function test_a_token_belongs_to_its_organisation_and_its_mint_is_audited(): void
    {
        $elsewhere = $this->organisation('elsewhere');
        $expires = Carbon::now()->addDays(30)->startOfSecond();

        $this->context->for($elsewhere->id);
        [$token, $plaintext] = app(ApiTokens::class)->mint(
            user: $this->admin,
            organisation: $this->organisation,
            name: 'ci',
            capabilities: [Capability::ProjectView, Capability::ProjectVersionPublish],
            expiresAt: $expires,
        );
        $this->context->forget();

        $row = DB::table('api_tokens')->where('id', $token->id)->first();
        $this->assertNotNull($row);
        $this->assertSame($this->organisation->id, $row->organisation_id, '🛑 the minting organisation, not the ambient one');
        $this->assertSame($this->admin->id, $row->user_id);
        $this->assertStringStartsWith('docup_pat', $plaintext);

        $event = $this->auditFor($token->id, 'token.minted');
        $this->assertSame('user', $event->actor_type);
        $this->assertSame($this->admin->id, $event->actor_id);
        $this->assertSame($this->organisation->id, $event->organisation_id);
        $this->assertSame('api_token', $event->subject_type);
        $this->assertSame(
            ['capabilities' => ['project.view', 'project.version.publish'], 'expires_at' => $expires->format('Y-m-d'), 'scope' => 'organisation'],
            $this->payloadOf($event),
        );
    }

    /**
     * 🛑 §8.13.6's CIDR binding is stored canonical, trimmed, each range
     * once, and a binding of only blanks is no binding.
     */
    public function test_a_cidr_binding_is_stored_canonical(): void
    {
        $this->assertSame('10.0.0.0/8,192.0.2.77/32', $this->mintBound(" 10.1.2.3/8 ,, \t,192.0.2.77, 10.0.0.0/8 ")->cidr_allowlist);
        $this->assertNull($this->mintBound('')->cidr_allowlist);
        $this->assertNull($this->mintBound(" \t ")->cidr_allowlist, 'blanks are no binding');
        $this->assertNull($this->mintBound(null)->cidr_allowlist);
    }

    /**
     * 🛑 At most ten ranges, and at most the column's 255 characters once
     * canonical: refused by name rather than discovered as a query exception
     * inside a transaction.
     */
    public function test_a_cidr_binding_is_refused_past_its_limits(): void
    {
        $ten = implode(',', array_map(static fn (int $i): string => '10.0.0.'.$i, range(1, 10)));
        $this->assertSame(10, substr_count((string) $this->mintBound($ten)->cidr_allowlist, ',') + 1, 'ten is the limit, not past it');
        $this->assertRefused(TokenRejection::CidrTooMany, fn () => $this->mintBound($ten.',10.0.0.11'));

        $this->assertRefused(TokenRejection::CidrInvalid, fn () => $this->mintBound('10.0.0.0/8,10.0.0.0/33'));

        /*
         * Five IPv6 ranges of 43 characters and one of 35, joined by five
         * commas: 255 exactly. One more character in the last range is 256.
         */
        $long = array_map(static fn (int $i): string => 'ffff:ffff:ffff:ffff:ffff:ffff:ffff:fff'.$i.'/128', range(1, 5));
        $fits = implode(',', [...$long, 'ffff:ffff:ffff:ffff:ffff:ff:f:f/128']);
        $over = implode(',', [...$long, 'ffff:ffff:ffff:ffff:ffff:fff:f:f/128']);

        $this->assertSame(255, strlen($fits));
        $this->assertSame(256, strlen($over));
        $this->assertSame($fits, $this->mintBound($fits)->cidr_allowlist, 'the column holds 255');
        $this->assertRefused(TokenRejection::CidrTooMany, fn () => $this->mintBound($over));
    }

    // ------------------------------------------------------------ rotating

    /**
     * 🛑 A rotation is audited with both secrets' ids and when the old one
     * stops: the overlap's end when one is given, and otherwise the
     * predecessor's own expiry.
     */
    public function test_a_rotation_is_audited_with_both_ids_and_the_overlap(): void
    {
        $tokens = app(ApiTokens::class);
        $first = $this->mintModel();
        $overlap = Carbon::now()->addDay()->startOfSecond();

        $this->context->for($this->organisation->id);
        [$successor] = $tokens->rotate($first, $this->admin, overlapUntil: $overlap);
        $this->context->forget();

        $event = $this->auditFor($successor->id, 'token.rotated');
        $this->assertSame('user', $event->actor_type);
        $this->assertSame($this->admin->id, $event->actor_id);
        $this->assertSame($this->organisation->id, $event->organisation_id);
        $this->assertSame('api_token', $event->subject_type);
        $this->assertSame(
            ['overlap_until' => $overlap->format('Y-m-d H:i:s'), 'rotated_from' => bin2hex($first->id)],
            $this->payloadOf($event),
        );

        $second = $this->mintModel();

        $this->context->for($this->organisation->id);
        [$next] = $tokens->rotate($second, $this->admin);
        $this->context->forget();

        $this->assertSame(
            $second->expires_at->format('Y-m-d H:i:s'),
            $this->payloadOf($this->auditFor($next->id, 'token.rotated'))['overlap_until'] ?? null,
        );
    }

    /**
     * 🛑 Two rotations at once leave one successor. The checks are made again
     * under a lock inside the transaction: here a successor appears after the
     * first check, as a second request's would, and this rotation is refused
     * (RM-787, B04-11).
     */
    public function test_a_rotation_racing_another_is_refused(): void
    {
        $token = $this->mintModel();
        $rival = $this->mintModel();
        $raced = false;
        $before = ApiToken::query()->withoutGlobalScopes()->count();

        Event::listen(TransactionBeginning::class, function () use ($token, $rival, &$raced): void {
            if (! $raced) {
                $raced = true;
                DB::table('api_tokens')->where('id', $rival->id)->update(['rotated_from_id' => $token->id]);
            }
        });

        $this->assertRefused(TokenRejection::AlreadyRotated, function () use ($token): void {
            $this->context->for($this->organisation->id);
            app(ApiTokens::class)->rotate($token, $this->admin);
        });
        $this->assertTrue($raced, 'the race was staged');
        // The refusal rolled the transaction back, the staged rival with it; what matters is that nothing was minted.
        $this->assertSame($before, ApiToken::query()->withoutGlobalScopes()->count(), 'a second successor was minted');
    }

    /**
     * 🛑 A successor is not rotated while its predecessor still works, which
     * would leave three live secrets in one family (RM-787, B58-4).
     */
    public function test_a_successor_waits_for_its_predecessor_to_stop(): void
    {
        $first = $this->mintModel();

        $this->context->for($this->organisation->id);
        [$second] = app(ApiTokens::class)->rotate($first, $this->admin);
        $this->context->forget();

        $this->assertRefused(TokenRejection::PredecessorLive, function () use ($second): void {
            $this->context->for($this->organisation->id);
            app(ApiTokens::class)->rotate($second, $this->admin);
        });

        DB::table('api_tokens')->where('id', $first->id)->update(['revoked_at' => now()]);

        $this->context->for($this->organisation->id);
        [$third] = app(ApiTokens::class)->rotate($second->fresh() ?? $second, $this->admin);
        $this->context->forget();

        $this->assertSame($second->id, $third->rotated_from_id);
    }

    /**
     * A token of an organisation deleted since it was minted is not
     * rotated, and the refusal is a refusal rather than a type error inside
     * the rotation's transaction.
     */
    public function test_a_token_of_a_deleted_organisation_is_not_rotated(): void
    {
        $token = $this->mintModel();
        $this->organisation->delete();

        $this->assertRefused(TokenRejection::NotRotatable, function () use ($token): void {
            $this->context->for($this->organisation->id);
            app(ApiTokens::class)->rotate($token, $this->admin);
        });
        $this->assertSame(0, ApiToken::query()->withoutGlobalScopes()->where('rotated_from_id', $token->id)->count());
    }

    // ------------------------------------------------------------ on behalf of a credential

    /**
     * 🛑 §8.19.2: an installation-scope credential may mint at organisation
     * scope; one narrowed to a project may mint only that project, and never
     * the same id at another level.
     */
    public function test_a_credential_mints_within_its_own_scope(): void
    {
        $tokens = app(ApiTokens::class);
        $installation = $this->mintModel(Scope::Installation);

        [$minted] = $tokens->mintOnBehalfOf($installation, 'from the installation', [Capability::ProjectView]);
        $this->assertSame(Scope::Organisation, $minted->scope_type);

        $projectId = Uuid::toBytes(Uuid::v7());
        $project = $this->mintModel(Scope::Project, $projectId);

        [$copy] = $tokens->mintOnBehalfOf($project, 'a copy', [Capability::ProjectView], scope: Scope::Project, scopeId: $projectId);
        $this->assertSame($projectId, $copy->scope_id);

        $this->assertRefused(
            TokenRejection::ExceedsCredentialScope,
            fn () => $tokens->mintOnBehalfOf($project, 'sideways', [Capability::ProjectView], scope: Scope::Collection, scopeId: $projectId),
        );

        // 🛑 The same level and another project's id: a CI token for project A minting one for B (RM-763, B53-6).
        $this->assertRefused(
            TokenRejection::ExceedsCredentialScope,
            fn () => $tokens->mintOnBehalfOf($project, 'next door', [Capability::ProjectView], scope: Scope::Project, scopeId: Uuid::toBytes(Uuid::v7())),
        );
    }

    /**
     * A credential whose organisation was deleted mints nothing, and one
     * whose holder is gone (which only a broken foreign key allows) is
     * refused rather than reaching the mint as a null.
     */
    public function test_a_credential_without_its_organisation_or_holder_mints_nothing(): void
    {
        $tokens = app(ApiTokens::class);
        $credential = $this->mintModel();
        $target = $this->mintModel();

        $this->orphan($credential);

        $this->assertRefused(TokenRejection::NotYours, fn () => $tokens->mintOnBehalfOf($credential->refresh(), 'orphaned', [Capability::ProjectView]));
        $this->assertRefused(TokenRejection::NotYours, fn () => $tokens->rotateOnBehalfOf($credential, $target));

        $survivor = $this->mintModel();
        $this->organisation->delete();

        $this->assertRefused(TokenRejection::NotYours, fn () => $tokens->mintOnBehalfOf($survivor, 'homeless', [Capability::ProjectView]));
    }

    // ------------------------------------------------------------ revoking

    /** A revocation is recorded on the token and in the audit chain. */
    public function test_a_revocation_is_audited(): void
    {
        $token = $this->mintModel();

        $this->context->for($this->organisation->id);
        app(ApiTokens::class)->revoke($token, $this->admin);
        $this->context->forget();

        $this->assertNotNull(DB::table('api_tokens')->where('id', $token->id)->value('revoked_at'));

        $event = $this->auditFor($token->id, 'token.revoked');
        $this->assertSame('user', $event->actor_type);
        $this->assertSame($this->admin->id, $event->actor_id);
        $this->assertSame($this->organisation->id, $event->organisation_id);
        $this->assertSame('api_token', $event->subject_type);
    }

    // ------------------------------------------------------------ fixtures

    private function organisation(string $slug): Organisation
    {
        return Organisation::query()->create(['name' => ucfirst($slug), 'slug' => $slug.'-'.bin2hex(random_bytes(4))]);
    }

    private function grant(User $user, Organisation $organisation): void
    {
        DB::table('role_assignments')->insert([
            'id' => Uuid::toBytes(Uuid::v7()),
            'organisation_id' => $organisation->id,
            'subject_type' => 'user',
            'subject_id' => $user->id,
            'scope_type' => 'organisation',
            'scope_id' => $organisation->id,
            'role' => Role::OrgAdmin->value,
            'source' => 'manual',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function mintModel(Scope $scope = Scope::Organisation, ?string $scopeId = null): ApiToken
    {
        $this->context->for($this->organisation->id);

        [$token] = app(ApiTokens::class)->mint(
            user: $this->admin,
            organisation: $this->organisation,
            name: 'token '.bin2hex(random_bytes(3)),
            capabilities: [Capability::ProjectView, Capability::TokenMint],
            scope: $scope,
            scopeId: $scopeId,
        );

        $this->context->forget();

        return $token;
    }

    private function mintBound(?string $cidrAllowlist): ApiToken
    {
        $this->context->for($this->organisation->id);

        try {
            [$token] = app(ApiTokens::class)->mint(
                user: $this->admin,
                organisation: $this->organisation,
                name: 'bound '.bin2hex(random_bytes(3)),
                capabilities: [Capability::ProjectView],
                cidrAllowlist: $cidrAllowlist,
            );
        } finally {
            $this->context->forget();
        }

        return $token;
    }

    /**
     * Points a token at a holder who does not exist, as only a broken foreign
     * key would allow. The checks are back on before anything else runs.
     */
    private function orphan(ApiToken $token): void
    {
        DB::statement('SET FOREIGN_KEY_CHECKS = 0');

        try {
            DB::table('api_tokens')->where('id', $token->id)->update(['user_id' => Uuid::toBytes(Uuid::v7())]);
        } finally {
            DB::statement('SET FOREIGN_KEY_CHECKS = 1');
        }
    }

    /** @param  \Closure(): mixed  $attempt */
    private function assertRefused(TokenRejection $expected, \Closure $attempt): void
    {
        try {
            $attempt();
        } catch (TokenRejected $rejected) {
            $this->assertSame($expected, $rejected->rejection);

            return;
        } finally {
            $this->context->forget();
        }

        $this->fail('nothing was refused; expected '.$expected->value);
    }

    private function auditFor(string $subjectId, string $action): \stdClass
    {
        $event = DB::table('audit_events')->where('action', $action)->where('subject_id', $subjectId)->first();
        $this->assertNotNull($event, $action);

        return $event;
    }

    /**
     * The event's payload, keys sorted: MySQL's JSON type stores an object's
     * keys by length and then by bytes, not in the order they were written.
     *
     * @return array<string, mixed>
     */
    private function payloadOf(\stdClass $event): array
    {
        $payload = json_decode((string) $event->payload, true);
        $this->assertIsArray($payload);
        ksort($payload);

        return $payload;
    }
}
