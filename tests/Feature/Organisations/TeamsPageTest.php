<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Organisations;

use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Auth\SessionStamps;
use App\Models\Component;
use App\Models\Organisation;
use App\Models\Team;
use App\Models\TeamMember;
use App\Models\User;
use App\Organisations\TeamRejection;
use App\Organisations\Teams;
use App\Projects\RefusalWording;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * §8.2.3's teams in the dashboard (§17 P48 D3; RM-320).
 *
 * The same split as the API: anyone who views the organisation reads its
 * teams, and only `organisation.team.manage` changes them, in §8.13.5's
 * window. These hold that split, 404 for everyone else (§8.2.2), that only
 * the organisation's own people can join, and that every refusal has words.
 */
final class TeamsPageTest extends TestCase
{
    use DatabaseTransactions;

    private Organisation $organisation;

    private Team $team;

    protected function setUp(): void
    {
        parent::setUp();

        $context = app(OrganisationContext::class);
        $context->spanAllOrganisations();
        $this->organisation = Organisation::query()->create(['name' => 'Teams Co', 'slug' => 'teams-'.bin2hex(random_bytes(4))]);
        $context->forget();

        $this->team = app(Teams::class)->create($this->organisation->id, 'Writers', 'writers');
    }

    /** A member sees the teams and who is in one, and is offered no change. */
    public function test_a_member_reads_the_teams_and_changes_nothing(): void
    {
        $member = $this->personWith(Role::OrgMember);
        app(Teams::class)->addMember($this->team, $member);

        $this->actingAs($member)->get($this->url())->assertOk()->assertInertia(
            fn (AssertableInertia $page): AssertableInertia => $page
                ->component('Organisations/Teams')
                ->has('teams', 1)
                ->where('teams.0.slug', 'writers')
                ->where('teams.0.members', 1)
                ->where('teams.0.members_label', trans_choice('dashboard.teams.members_count', 1, ['count' => 1]))
                ->where('may', ['manage' => false]),
        );

        $this->actingAs($member)->get($this->url('/writers'))->assertOk()->assertInertia(
            fn (AssertableInertia $page): AssertableInertia => $page
                ->component('Organisations/Team')
                ->where('team.slug', 'writers')
                ->where('members.0.name', $member->name)
                // The organisation's membership list is a manager's to see.
                ->where('candidates', [])
                ->where('may', ['manage' => false]),
        );

        $this->actingAs($member)->post($this->url(), ['name' => 'Mine', 'slug' => 'mine'])->assertNotFound();
        $this->actingAs($member)->delete($this->url('/writers'))->assertNotFound();
        $this->assertSame(1, Team::query()->withoutGlobalScopes()->where('organisation_id', $this->organisation->id)->count());
    }

    /** 🛑 §8.2.2: somebody from elsewhere is told none of it exists. */
    public function test_an_outsider_is_told_nothing_exists(): void
    {
        $outsider = User::factory()->create();

        $this->actingAs($outsider)->get($this->url())->assertNotFound();
        $this->actingAs($outsider)->get($this->url('/writers'))->assertNotFound();

        $this->actingAs($this->personWith(Role::OrgAdmin))->get($this->url('/nobody'))->assertNotFound();
    }

    /**
     * A manager creates a team, adds one of the organisation's people,
     * renames it, takes the person out and deletes it, each through
     * `Teams` and each written to the audit chain.
     */
    public function test_a_manager_runs_a_team_from_start_to_end(): void
    {
        $admin = $this->personWith(Role::OrgAdmin);
        $person = $this->personWith(Role::OrgMember);

        $this->actingAs($admin)->post($this->url(), ['name' => 'Reviewers', 'slug' => 'reviewers'])
            ->assertRedirect($this->url('/reviewers'));

        $this->actingAs($admin)->get($this->url('/reviewers'))->assertInertia(
            fn (AssertableInertia $page): AssertableInertia => $page
                ->where('may', ['manage' => true])
                ->where('candidates', fn (Collection $candidates): bool => $candidates->contains('id', Uuid::toText($person->id))),
        );

        $this->actingAs($admin)->from($this->url('/reviewers'))
            ->post($this->url('/reviewers/members'), ['user' => Uuid::toText($person->id)])
            ->assertRedirect($this->url('/reviewers'))
            ->assertSessionHas('status', 'added');

        $this->actingAs($admin)
            ->patch($this->url('/reviewers'), ['name' => 'Editors', 'slug' => 'editors'])
            ->assertRedirect($this->url('/editors'));

        $membership = TeamMember::query()->withoutGlobalScopes()->where('user_id', $person->id)->sole();
        $this->actingAs($admin)->from($this->url('/editors'))
            ->delete($this->url('/editors/members/'.$membership->uuid))
            ->assertSessionHas('status', 'removed');

        $this->actingAs($admin)->delete($this->url('/editors'))->assertSessionHasNoErrors()->assertRedirect($this->url());

        // Deleted teams are kept, marked deleted (§8.2.3), so only the live ones count.
        $live = Team::query()->withoutGlobalScopes()->where('organisation_id', $this->organisation->id)->whereNull('deleted_at');
        $this->assertSame(['writers'], $live->pluck('slug')->all());
        // Every change is on the audit chain, in order, after the team this test began with.
        $actions = DB::table('audit_events')
            ->where('chain_key', $this->organisation->id)
            ->where('action', 'like', 'team.%')
            ->orderBy('sequence')
            ->pluck('action')
            ->all();
        $this->assertCount(6, $actions);
        $this->assertSame('team.created', $actions[1]);
        $this->assertSame('team.deleted', $actions[5]);

        // §8.22.5 (RM-520): slugs, never the names somebody typed.
        $payloads = DB::table('audit_events')->where('chain_key', $this->organisation->id)
            ->where('action', 'like', 'team.%')->pluck('payload')->implode(' ');
        $this->assertStringNotContainsString('Reviewers', $payloads);
        $this->assertStringNotContainsString('Editors', $payloads);
        $this->assertStringContainsString('editors', $payloads);
    }

    /**
     * 🛑 §8.2.2: another organisation's team membership, sent to this
     * organisation's team of the same slug by its own administrator, is 404
     * and untouched (RM-771, B60-10).
     */
    public function test_another_organisations_membership_is_not_found_here(): void
    {
        $context = app(OrganisationContext::class);
        $context->spanAllOrganisations();
        $other = Organisation::query()->create(['name' => 'Elsewhere', 'slug' => 'elsewhere-'.bin2hex(random_bytes(4))]);
        $context->forget();

        $theirTeam = app(Teams::class)->create($other->id, 'Writers', 'writers');
        $theirs = app(Teams::class)->addMember($theirTeam, $this->personWith(Role::OrgMember, in: $other));

        $admin = $this->personWith(Role::OrgAdmin);

        $this->actingAs($admin)->delete($this->url('/writers/members/'.$theirs->uuid))->assertNotFound();

        $this->assertTrue(
            TeamMember::query()->withoutGlobalScopes()->whereKey($theirs->id)->exists(),
            'their membership is untouched',
        );
    }

    /**
     * Only somebody with a role here can join. Somebody from another
     * organisation, and an identifier that is nobody, are refused in the
     * same words, so the form reveals nothing about either.
     */
    public function test_only_the_organisations_own_people_can_join(): void
    {
        $admin = $this->personWith(Role::OrgAdmin);
        $stranger = User::factory()->create();
        $notInOrganisation = RefusalWording::team(TeamRejection::UserNotInOrganisation->value);

        $this->actingAs($admin)->from($this->url('/writers'))
            ->post($this->url('/writers/members'), ['user' => Uuid::toText($stranger->id)])
            ->assertSessionHasErrors(['team' => $notInOrganisation]);

        $this->actingAs($admin)->from($this->url('/writers'))
            ->post($this->url('/writers/members'), ['user' => '01900000-0000-7000-8000-000000000000'])
            ->assertSessionHasErrors(['team' => $notInOrganisation]);

        $this->assertSame(0, TeamMember::query()->withoutGlobalScopes()->where('team_id', $this->team->id)->count());
    }

    /**
     * Somebody whose only role here has expired has no role, so a manager is
     * not offered them; somebody already in the team is not offered twice.
     */
    public function test_only_people_with_a_live_role_are_offered(): void
    {
        $admin = $this->personWith(Role::OrgAdmin);
        $lapsed = $this->personWith(Role::OrgMember);
        DB::table('role_assignments')->where('subject_id', $lapsed->id)->update(['expires_at' => now()->subDay()]);
        $already = $this->personWith(Role::OrgMember);
        app(Teams::class)->addMember($this->team, $already);

        $this->actingAs($admin)->get($this->url('/writers'))->assertInertia(
            fn (AssertableInertia $page): AssertableInertia => $page->where(
                'candidates',
                fn (Collection $candidates): bool => $candidates->pluck('id')->all() === [Uuid::toText($admin->id)],
            ),
        );
    }

    /** A taken short name and a team that still owns things are refused in words. */
    public function test_the_refusals_a_manager_meets_are_worded(): void
    {
        $admin = $this->personWith(Role::OrgAdmin);

        $this->actingAs($admin)->from($this->url())
            ->post($this->url(), ['name' => 'Again', 'slug' => 'writers'])
            ->assertSessionHasErrors(['team' => RefusalWording::team('team.slug_taken')]);

        $this->actingAs($admin)->from($this->url())
            ->post($this->url(), ['name' => 'Bad', 'slug' => 'Not A Slug'])
            ->assertSessionHasErrors(['team' => RefusalWording::team('team.slug_unusable')]);

        $component = new Component;
        $component->forceFill([
            'organisation_id' => $this->organisation->id,
            'key' => 'owned',
            'name' => 'Owned',
            'owner_team_id' => $this->team->id,
        ])->save();

        $this->actingAs($admin)->from($this->url('/writers'))
            ->delete($this->url('/writers'))
            ->assertSessionHasErrors(['team' => RefusalWording::team('team.still_owns_components')]);
    }

    /** 🛑 §8.13.5: a change needs a password typed in the window; reading does not. */
    public function test_every_change_needs_a_recent_password(): void
    {
        $admin = $this->personWith(Role::OrgAdmin);
        $stale = [...SessionStamps::fresh(), SessionStamps::CONFIRMED_AT => now()->subHours(2)->getTimestamp()];

        $this->actingAs($admin)->withSession($stale)->post($this->url(), ['name' => 'Late', 'slug' => 'late'])->assertRedirect();
        $this->actingAs($admin)->withSession($stale)->delete($this->url('/writers'))->assertRedirect();
        $this->actingAs($admin)->withSession($stale)->get($this->url('/writers'))->assertOk();

        $this->assertSame(1, Team::query()->withoutGlobalScopes()->where('organisation_id', $this->organisation->id)->count());
    }

    /** Every worded refusal is a real one, in both languages. */
    public function test_every_worded_refusal_is_a_real_one_in_both_languages(): void
    {
        $real = array_map(static fn (TeamRejection $case): string => $case->value, TeamRejection::cases());

        foreach (['en', 'fr'] as $locale) {
            app()->setLocale($locale);

            $worded = array_diff(array_keys((array) __('dashboard.teams.refused')), ['other']);
            $this->assertNotEmpty($worded);

            foreach ($worded as $key) {
                $identifier = 'team.'.substr((string) $key, strlen('team_'));

                $this->assertContains($identifier, $real, $locale.': '.$key.' words a refusal that does not exist');
                $this->assertStringEndsWith(' ('.$identifier.')', RefusalWording::team($identifier));
            }
        }
    }

    private function url(string $path = ''): string
    {
        return '/o/'.$this->organisation->slug.'/teams'.$path;
    }

    private function personWith(Role $role, ?Organisation $in = null): User
    {
        $user = User::factory()->create();
        $organisation = $in ?? $this->organisation;

        DB::table('role_assignments')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $organisation->id,
            'subject_type' => 'user',
            'subject_id' => $user->id,
            'role' => $role->value,
            'scope_type' => 'organisation',
            'scope_id' => $organisation->id,
            'source' => 'manual',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $user;
    }
}
