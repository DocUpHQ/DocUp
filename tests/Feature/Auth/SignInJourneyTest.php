<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * RM-21 (D1-09) and RM-24 (O-03): a person can sign in to the dashboard and
 * land somewhere.
 *
 * 🛑 Every journey here FOLLOWS its redirects, with a hop limit. Tests that
 * assert only the first hop are how a `/` → `/login` → `/` cycle after every
 * successful sign-in once went unnoticed for a long time. Laravel's own
 * `followingRedirects()` would loop forever on that cycle rather than fail,
 * so {@see self::follow()} records each hop and fails on the first repeat.
 *
 * What an HTTP test cannot see is the Vue page itself: that the form really
 * posts and that the branding really renders. The browser test owns that.
 */
final class SignInJourneyTest extends TestCase
{
    use DatabaseTransactions;

    private OrganisationContext $context;

    protected function setUp(): void
    {
        parent::setUp();

        $this->context = app(OrganisationContext::class);

        // An enrolment demand is a legitimate stop on the way in, but not the
        // subject here. `MfaEnforcementTest` owns it.
        Config::set('docup.mfa.required', false);
    }

    protected function tearDown(): void
    {
        $this->context->forget();

        parent::tearDown();
    }

    public function test_signing_in_through_the_login_page_lands_on_a_page_that_answers_200(): void
    {
        $organisation = $this->organisation('Journey Co');
        $person = $this->holding(Role::OrgMember, $organisation);

        $this->get('/login')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Auth/Login')
                ->has('branding.installation')
                ->where('t.forgot', __('auth.login.forgot')));

        $landing = $this->follow($this->post('/login', [
            'email' => $person->email,
            'password' => 'password',
        ]));

        // RM-329: a person with one organisation lands in it.
        $this->assertAuthenticatedAs($person);
        $landing->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Organisations/Overview')
            ->where('organisation.slug', $organisation->slug));

        $this->get('/o/'.$organisation->slug.'/projects')->assertOk();
    }

    public function test_a_wrong_password_returns_to_the_login_page_with_the_error(): void
    {
        $person = $this->holding(Role::OrgMember, $this->organisation('Wrong Co'));

        $page = $this->from('/login')->follow($this->from('/login')->post('/login', [
            'email' => $person->email,
            'password' => 'not-the-password',
        ]));

        $this->assertGuest();
        $page->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Auth/Login')
            ->where('errors.email', __('auth.failed')));
    }

    /**
     * 🛑 The cycle itself. `/` and the guest-guarded `/login` both have to
     * send a signed-in person to the landing page, and the landing page must
     * not send them anywhere.
     */
    public function test_the_root_and_the_login_page_send_a_signed_in_person_to_the_landing_page(): void
    {
        $person = $this->holding(Role::OrgMember, $this->organisation('Cycle Co'));

        // RM-329: `/` and `/login` land in the person's only organisation;
        // `/dashboard` stays the list of them, so it is always reachable.
        foreach (['/' => 'Organisations/Overview', '/login' => 'Organisations/Overview', '/dashboard' => 'Dashboard/Home'] as $path => $component) {
            $this->follow($this->actingAs($person)->get($path))
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page->component($component));
        }
    }

    public function test_a_guest_is_sent_to_sign_in_rather_than_shown_the_landing_page(): void
    {
        $this->get('/dashboard')->assertRedirect(route('login'));
    }

    /**
     * 🛑 The list is exactly the organisations `ResolveOrganisation` admits,
     * so a role at project scope lists its organisation, a stranger's
     * organisation is absent, and every listed organisation opens.
     */
    public function test_the_landing_page_lists_only_the_organisations_a_role_names_and_each_opens(): void
    {
        $byOrganisation = $this->organisation('Alpha Co');
        $byProject = $this->organisation('Beta Co');
        $stranger = $this->organisation('Gamma Co');

        $person = $this->holding(Role::OrgMember, $byOrganisation);
        $this->grant($person, Role::ProjectReader, $byProject, $this->project($byProject));

        $page = $this->actingAs($person)->get('/dashboard')->assertOk();

        $slugs = $this->slugs($page);
        sort($slugs);
        $expected = [$byOrganisation->slug, $byProject->slug];
        sort($expected);

        $this->assertSame($expected, $slugs);

        foreach ($slugs as $slug) {
            $this->get('/o/'.$slug.'/projects')->assertOk();
        }

        $this->get('/o/'.$stranger->slug.'/projects')->assertNotFound();
    }

    /** §12.1: an installation-scope role bears on every organisation. */
    public function test_an_installation_role_lists_every_organisation(): void
    {
        $first = $this->organisation('Delta Co');
        $second = $this->organisation('Epsilon Co');

        $owner = User::factory()->create();
        $this->grant($owner, Role::InstallationOwner, null, null);

        $slugs = $this->slugs($this->actingAs($owner)->get('/dashboard')->assertOk());

        $this->assertContains($first->slug, $slugs);
        $this->assertContains($second->slug, $slugs);
        $this->assertCount(Organisation::query()->count(), $slugs);
    }

    public function test_a_person_with_no_role_is_told_so_rather_than_sent_away(): void
    {
        $this->organisation('Zeta Co');

        $this->actingAs(User::factory()->create())
            ->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard/Home')
                ->has('organisations', 0)
                ->where('can_create_organisation', false)
                ->where('t.empty', __('dashboard.home.empty')));
    }

    /**
     * RM-316: the owner of a new installation is told how to create the first
     * organisation, not to wait for an invitation nobody can send.
     */
    public function test_an_owner_with_no_organisation_is_told_how_to_create_one(): void
    {
        $owner = User::factory()->create();
        $this->grant($owner, Role::InstallationOwner, null, null);

        // The list is every organisation for an owner, so whether it is empty
        // depends on the database; the flag and the words do not.
        $this->actingAs($owner)
            ->get('/dashboard')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Dashboard/Home')
                ->where('can_create_organisation', true)
                ->where('t.empty_owner_command', __('dashboard.home.empty_owner_command')));

        $this->assertStringContainsString('docup:organisations:create', __('dashboard.home.empty_owner_command'));
    }

    /**
     * Follow redirects to the end, failing on the first repeated location.
     *
     * @param  TestResponse<Response>  $response
     * @return TestResponse<Response>
     */
    private function follow(TestResponse $response): TestResponse
    {
        $seen = [];

        while ($response->isRedirect()) {
            $location = (string) $response->headers->get('Location');

            $this->assertNotContains($location, $seen, 'redirect cycle: '.implode(' → ', [...$seen, $location]));
            $this->assertLessThan(5, count($seen), 'more than five redirects: '.implode(' → ', $seen));

            $seen[] = $location;
            $response = $this->get($location);
        }

        return $response;
    }

    /**
     * @param  TestResponse<Response>  $page
     * @return list<string>
     */
    private function slugs(TestResponse $page): array
    {
        /** @var list<array{slug: string}> $organisations */
        $organisations = $page->viewData('page')['props']['organisations'];

        return array_map(static fn (array $organisation): string => $organisation['slug'], $organisations);
    }

    private function organisation(string $name): Organisation
    {
        return Organisation::query()->create([
            'name' => $name,
            'slug' => 'journey-'.bin2hex(random_bytes(4)),
        ]);
    }

    private function project(Organisation $organisation): Project
    {
        $this->context->for($organisation->id);

        $project = Project::query()->create([
            'organisation_id' => $organisation->id,
            'slug' => 'p-'.bin2hex(random_bytes(3)),
            'name' => 'A project',
            'visibility' => 'public',
        ]);

        $this->context->forget();

        return $project;
    }

    private function holding(Role $role, Organisation $organisation): User
    {
        $person = User::factory()->create();
        $this->grant($person, $role, $organisation, null);

        return $person;
    }

    private function grant(User $person, Role $role, ?Organisation $organisation, ?Project $project): void
    {
        [$scopeType, $scopeId] = match (true) {
            $project !== null => ['project', $project->id],
            $organisation !== null => ['organisation', $organisation->id],
            default => ['installation', null],
        };

        DB::table('role_assignments')->insert([
            'id' => Uuid::toBytes(Uuid::v7()),
            'organisation_id' => $organisation?->id,
            'subject_type' => 'user',
            'subject_id' => $person->id,
            'scope_type' => $scopeType,
            'scope_id' => $scopeId,
            'role' => $role->value,
            'source' => 'manual',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
