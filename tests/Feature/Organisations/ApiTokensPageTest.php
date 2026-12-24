<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Organisations;

use App\Auth\ApiTokens;
use App\Auth\Capability;
use App\Auth\Exceptions\TokenRejection;
use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Auth\SessionStamps;
use App\Http\Controllers\Organisations\ApiTokenRotationController;
use App\Models\ApiToken;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use App\Projects\RefusalWording;
use App\Support\SecretToken;
use App\Support\Uuid;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * 🛑 §8.13.6's tokens in the dashboard (§17 P48 D3; RM-320).
 *
 * A token acts as the person who made it, so these hold the edges that would
 * turn the page into a way round §8.13.6: nothing beyond the holder, nothing
 * installation-wide, the secret shown once and stored hashed, nobody else's
 * token listed or touched, §8.13.5's five-minute window on handing out a
 * secret, and 404 for everyone the page is not for (§8.2.2).
 */
final class ApiTokensPageTest extends TestCase
{
    use DatabaseTransactions;

    private Organisation $organisation;

    private Project $project;

    private Project $hidden;

    protected function setUp(): void
    {
        parent::setUp();

        $context = app(OrganisationContext::class);
        $context->spanAllOrganisations();

        $this->organisation = Organisation::query()->create([
            'name' => 'Tokens Co',
            'slug' => 'tokens-'.bin2hex(random_bytes(4)),
        ]);

        $context->for($this->organisation->id);
        $this->project = Project::query()->create(['slug' => 'guide', 'name' => 'Guide', 'visibility' => 'members']);
        $this->hidden = Project::query()->create(['slug' => 'secret', 'name' => 'Secret', 'visibility' => 'members']);
        $context->forget();
    }

    /**
     * The page offers what the person may do here, and no installation-wide
     * capability even to an installation owner, because no token may hold
     * one (§8.13.6). Only their own tokens are listed.
     */
    public function test_the_page_offers_only_what_a_token_may_hold_and_lists_only_your_own(): void
    {
        $admin = $this->personWith(Role::OrgAdmin);
        $mine = $this->mintFor($admin, 'mine', [Capability::ProjectView]);
        $this->mintFor($this->personWith(Role::OrgAdmin), 'theirs', [Capability::ProjectView]);

        DB::table('role_assignments')->insert($this->assignment($admin, Role::InstallationOwner, 'installation', null));

        $this->actingAs($admin)->get($this->url())->assertOk()->assertInertia(
            fn (AssertableInertia $page): AssertableInertia => $page
                ->component('Organisations/ApiTokens')
                ->where('organisation.slug', $this->organisation->slug)
                ->has('tokens', 1)
                ->where('tokens.0.id', $mine->uuid)
                ->where('tokens.0.name', 'mine')
                ->where('tokens.0.state', 'active')
                ->where('tokens.0.project', null)
                ->where('tokens.0.capabilities', ['project.view'])
                ->where('capabilities', function (Collection $offered): bool {
                    /** @var list<string> $ids */
                    $ids = $offered->pluck('id')->all();

                    $this->assertContains('token.mint', $ids);
                    $this->assertContains('organisation.domain.manage', $ids);
                    $this->assertNotContains('installation.settings.update', $ids);
                    $this->assertNotContains('installation.user.manage', $ids);

                    return true;
                })
                ->where('may', ['revoke' => true])
                ->missingFlash('issued')
                ->where('t.title', __('dashboard.tokens.title')),
        );
    }

    /**
     * 🛑 The secret is shown on the one view that follows, and never again;
     * only its hash is stored.
     */
    public function test_a_new_token_shows_its_secret_once_and_stores_only_its_hash(): void
    {
        $admin = $this->personWith(Role::OrgAdmin);

        $this->actingAs($admin)->from($this->url())
            ->post($this->url(), [
                'name' => 'release pipeline',
                'capabilities' => ['project.version.publish', 'project.view'],
                'project' => $this->project->uuid,
                'expires_on' => now()->addDays(30)->toDateString(),
                'cidr_allowlist' => '203.0.113.0/24',
            ])
            ->assertRedirect($this->url())
            ->assertSessionHasNoErrors();

        $token = $this->tokens()->sole();
        $this->assertSame('release pipeline', $token->name);
        $this->assertSame(['project.version.publish', 'project.view'], $token->capabilities);
        $this->assertSame('project', $token->scope_type->value);
        $this->assertSame($this->project->id, $token->scope_id);
        $this->assertSame(now()->addDays(30)->endOfDay()->getTimestamp(), $token->expires_at->getTimestamp());
        $this->assertSame(['203.0.113.0/24'], $token->cidrRanges());

        $secret = null;
        $this->actingAs($admin)->get($this->url())->assertInertia(
            function (AssertableInertia $page) use (&$secret): AssertableInertia {
                $secret = $page->toArray()['flash']['issued']['secret'] ?? null;

                // 🛑 RM-694 (§8.13.6): flash data, which Inertia keeps out of history; never a prop.
                return $page
                    ->hasFlash('issued.name', 'release pipeline')
                    ->missing('issued')
                    ->where('tokens.0.project', 'Guide');
            },
        );

        $this->assertIsString($secret);
        $this->assertTrue(hash_equals($token->token_hash, SecretToken::hash($secret)), 'the flashed secret is not the token\'s');
        $this->assertSame(0, DB::table('api_tokens')->where('token_hash', $secret)->count(), 'the plaintext is stored');

        $this->actingAs($admin)->get($this->url())->assertInertia(
            fn (AssertableInertia $page): AssertableInertia => $page->missingFlash('issued'),
        );
    }

    /**
     * 🛑 §8.13.6: a token may not do more than its holder. A project
     * administrator holds `token.mint` on their project, so the page is
     * theirs, and an organisation-wide capability is refused in words that
     * end with the API's identifier.
     */
    public function test_a_token_cannot_do_more_than_the_person_making_it(): void
    {
        $projectAdmin = $this->personWith(Role::ProjectAdmin, $this->project);

        $this->actingAs($projectAdmin)->get($this->url())->assertOk();

        $this->actingAs($projectAdmin)->from($this->url())
            ->post($this->url(), ['name' => 'wide', 'capabilities' => ['organisation.update']])
            ->assertRedirect($this->url())
            ->assertSessionHasErrors(['token' => RefusalWording::token('token.exceeds_minter')]);

        $this->actingAs($projectAdmin)->from($this->url())
            ->post($this->url(), ['name' => 'root', 'capabilities' => ['installation.settings.update']])
            ->assertSessionHasErrors(['token' => RefusalWording::token('token.installation_administrative')]);

        $this->actingAs($projectAdmin)->from($this->url())
            ->post($this->url(), ['name' => 'made up', 'capabilities' => ['project.everything']])
            ->assertSessionHasErrors(['capabilities' => RefusalWording::token('token.capability_unknown')]);

        $this->actingAs($projectAdmin)->from($this->url())
            ->post($this->url(), [
                'name' => 'forever',
                'capabilities' => ['project.view'],
                'expires_on' => now()->addDays(ApiTokens::MAXIMUM_LIFETIME_DAYS + 2)->toDateString(),
            ])
            ->assertSessionHasErrors(['expires_on' => RefusalWording::token('token.expiry_too_far')]);

        // RM-785 (B39-11): a refusal about one field is keyed to that field, so it is shown there.
        $this->actingAs($projectAdmin)->from($this->url())
            ->post($this->url(), ['name' => 'net', 'capabilities' => ['project.view'], 'cidr_allowlist' => 'not a range'])
            ->assertSessionHasErrors('cidr_allowlist');

        $this->assertSame(0, $this->tokens()->count());
    }

    /**
     * 🛑 §8.2.2: the page and every action on it are a 404 for somebody who
     * may not make tokens here, and for somebody from another organisation.
     * A project the person cannot see is a 404 too, not a token for it.
     */
    public function test_everyone_the_page_is_not_for_is_told_it_does_not_exist(): void
    {
        $member = $this->personWith(Role::OrgMember);
        $this->actingAs($member)->get($this->url())->assertNotFound();
        $this->actingAs($member)->post($this->url(), ['name' => 'x', 'capabilities' => ['project.view']])->assertNotFound();

        $outsider = User::factory()->create();
        $this->actingAs($outsider)->get($this->url())->assertNotFound();

        $projectAdmin = $this->personWith(Role::ProjectAdmin, $this->project);
        $this->actingAs($projectAdmin)
            ->post($this->url(), ['name' => 'x', 'capabilities' => ['project.view'], 'project' => $this->hidden->uuid])
            ->assertNotFound();

        $this->assertSame(0, $this->tokens()->count());
    }

    /**
     * 🛑 §8.13.5: creating or replacing a token hands out a secret, so each
     * needs a password typed in the last five minutes. Revoking only narrows
     * access, and needs none.
     */
    public function test_handing_out_a_secret_needs_a_password_typed_in_the_last_five_minutes(): void
    {
        $admin = $this->personWith(Role::OrgAdmin);
        $token = $this->mintFor($admin, 'old', [Capability::ProjectView]);
        $tenMinutesAgo = [...SessionStamps::fresh(), SessionStamps::CONFIRMED_AT => now()->subMinutes(10)->getTimestamp()];

        $this->actingAs($admin)->withSession($tenMinutesAgo)
            ->post($this->url(), ['name' => 'late', 'capabilities' => ['project.view']])
            ->assertRedirect();
        $this->actingAs($admin)->withSession($tenMinutesAgo)
            ->post($this->url('/'.$token->uuid.'/rotate'))
            ->assertRedirect();

        $this->assertSame(1, $this->tokens()->count());
        $this->assertFalse($token->successor()->exists());

        $this->actingAs($admin)->withSession($tenMinutesAgo)->from($this->url())
            ->delete($this->url('/'.$token->uuid))
            ->assertRedirect($this->url());

        $this->assertNotNull($token->refresh()->revoked_at);
    }

    /**
     * Revoking and replacing touch the person's own token only. Somebody
     * else's is a 404, never a 403, and is left as it was (§8.2.2).
     */
    public function test_only_your_own_token_can_be_revoked_or_replaced(): void
    {
        $admin = $this->personWith(Role::OrgAdmin);
        $theirs = $this->mintFor($this->personWith(Role::OrgAdmin), 'theirs', [Capability::ProjectView]);

        $this->actingAs($admin)->delete($this->url('/'.$theirs->uuid))->assertNotFound();
        $this->actingAs($admin)->post($this->url('/'.$theirs->uuid.'/rotate'))->assertNotFound();
        $this->actingAs($admin)->delete($this->url('/not-a-token'))->assertNotFound();

        $this->assertNull($theirs->refresh()->revoked_at);
        $this->assertFalse($theirs->successor()->exists());
    }

    /**
     * Replacing gives a new secret, shown once, and keeps the old one for its
     * overlap; a token is replaced once, and the second try is refused in
     * words. Revoking ends a token at once.
     */
    public function test_a_token_is_replaced_once_and_revoked_at_once(): void
    {
        $admin = $this->personWith(Role::OrgAdmin);
        $token = $this->mintFor($admin, 'ci', [Capability::ProjectView]);

        $this->actingAs($admin)->from($this->url())
            ->post($this->url('/'.$token->uuid.'/rotate'))
            ->assertRedirect($this->url())
            ->assertSessionHas('tokens.issued.name', 'ci');

        $successor = $token->successor()->sole();
        $this->assertTrue($token->refresh()->isUsable(), 'the old secret stops before its overlap ends');

        // 🛑 RM-691 (§8.13.6): the overlap is the day the page says, not the old token's whole life.
        $this->assertLessThanOrEqual(
            now()->addHours(ApiTokenRotationController::OVERLAP_HOURS)->addMinute()->getTimestamp(),
            $token->expires_at->getTimestamp(),
            '🛑 the replaced secret keeps working long after the page said it would stop',
        );

        $this->actingAs($admin)->from($this->url())
            ->post($this->url('/'.$token->uuid.'/rotate'))
            ->assertSessionHasErrors(['token' => RefusalWording::token('token.already_rotated')]);

        $this->actingAs($admin)->get($this->url())->assertInertia(
            fn (AssertableInertia $page): AssertableInertia => $page
                ->has('tokens', 2)
                ->where('tokens.1.state', 'rotated'),
        );

        $this->actingAs($admin)->from($this->url())
            ->delete($this->url('/'.$successor->uuid))
            ->assertRedirect($this->url())
            ->assertSessionHas('status', 'revoked');

        $this->assertFalse($successor->refresh()->isUsable());

        // 🛑 RM-692: and the replaced token, whose secret still works, can be revoked from the page at once.
        $this->actingAs($admin)->from($this->url())->delete($this->url('/'.$token->uuid))->assertSessionHas('status', 'revoked');
        $this->assertFalse($token->refresh()->isUsable());
    }

    /**
     * Every refusal the page words is one DocUp can give, in English and in
     * French alike, and ends with the API's identifier (§8.19.1). One nobody
     * has worded still names its identifier.
     */
    public function test_every_worded_refusal_is_a_real_one_in_both_languages(): void
    {
        $real = array_map(static fn (TokenRejection $case): string => $case->identifier(), TokenRejection::cases());

        foreach (['en', 'fr'] as $locale) {
            app()->setLocale($locale);

            $worded = array_diff(array_keys((array) __('dashboard.tokens.refused')), ['other']);
            $this->assertNotEmpty($worded);

            foreach ($worded as $key) {
                $identifier = 'token.'.substr((string) $key, strlen('token_'));

                $this->assertContains($identifier, $real, $locale.': '.$key.' words a refusal that does not exist');
                $this->assertStringEndsWith(' ('.$identifier.')', RefusalWording::token($identifier));
            }
        }

        app()->setLocale('en');
        $this->assertSame(
            __('dashboard.tokens.refused.other', ['code' => 'token.not_a_refusal']),
            RefusalWording::token('token.not_a_refusal'),
        );
    }

    private function url(string $path = ''): string
    {
        return '/o/'.$this->organisation->slug.'/tokens'.$path;
    }

    /** @return Builder<ApiToken> */
    private function tokens(): Builder
    {
        return ApiToken::query()->withoutGlobalScopes()->where('organisation_id', $this->organisation->id);
    }

    /** @param  list<Capability>  $capabilities */
    private function mintFor(User $user, string $name, array $capabilities): ApiToken
    {
        [$token] = app(ApiTokens::class)->mint($user, $this->organisation, $name, $capabilities);

        return $token;
    }

    /** A role on the organisation when no project is given, on that project otherwise. */
    private function personWith(Role $role, ?Project $project = null): User
    {
        $user = User::factory()->create();

        DB::table('role_assignments')->insert($project === null
            ? $this->assignment($user, $role, 'organisation', $this->organisation->id)
            : $this->assignment($user, $role, 'project', $project->id));

        return $user;
    }

    /** @return array<string, mixed> */
    private function assignment(User $user, Role $role, string $scope, ?string $scopeId): array
    {
        return [
            'id' => Uuid::v7(),
            'organisation_id' => $scope === 'installation' ? null : $this->organisation->id,
            'subject_type' => 'user',
            'subject_id' => $user->id,
            'role' => $role->value,
            'scope_type' => $scope,
            'scope_id' => $scopeId,
            'source' => 'manual',
            'created_at' => now(),
            'updated_at' => now(),
        ];
    }
}
