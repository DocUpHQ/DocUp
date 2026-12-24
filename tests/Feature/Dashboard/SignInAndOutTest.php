<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Dashboard;

use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Auth\SessionStamps;
use App\Http\Middleware\EnforceSessionLifetime;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Responses\SignedOut;
use App\Models\Organisation;
use App\Models\User;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * QA findings RM-329, RM-330 and RM-344: where signing in lands, and what the
 * person sees when a session ends.
 *
 * 🛑 The two endings were each a full-screen overlay: Inertia draws any
 * answer that is not one of its pages over the whole dashboard. Signing out
 * showed the public index in it (RM-330); the first click after the idle
 * limit showed a bare 401 (RM-344). These pin that an Inertia request is told
 * to load the sign-in page instead, and that the page says why.
 */
final class SignInAndOutTest extends TestCase
{
    use DatabaseTransactions;

    private OrganisationContext $context;

    protected function setUp(): void
    {
        parent::setUp();

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();
    }

    protected function tearDown(): void
    {
        $this->context->forget();

        parent::tearDown();
    }

    public function test_signing_in_lands_on_the_start_page(): void
    {
        $this->assertSame('/start', config('fortify.home'));

        $this->actingAs(User::factory()->create())->get('/')->assertRedirect(route('dashboard.start'));
    }

    public function test_a_person_in_one_organisation_starts_in_it(): void
    {
        $organisation = $this->organisation('Only');
        $person = User::factory()->create();
        $this->grant($person, $organisation);

        $this->actingAs($person)->get('/start')->assertRedirect('/o/'.$organisation->slug);
    }

    public function test_a_person_in_several_starts_in_the_one_they_last_worked_in(): void
    {
        $first = $this->organisation('Alpha');
        $second = $this->organisation('Beta');
        $person = User::factory()->create();
        $this->grant($person, $first);
        $this->grant($person, $second);

        $this->actingAs($person)->get('/start')->assertRedirect(route('dashboard'));

        $this->actingAs($person)->get('/o/'.$second->slug)->assertOk();

        $this->assertSame($second->id, $person->fresh()?->last_organisation_id);
        $this->actingAs($person)->get('/start')->assertRedirect('/o/'.$second->slug);
    }

    public function test_remembering_the_organisation_changes_nothing_the_audit_trail_reads(): void
    {
        $organisation = $this->organisation('Quiet');
        $person = User::factory()->create(['updated_at' => now()->subDay()]);
        $this->grant($person, $organisation);
        $before = $person->fresh()?->updated_at?->getTimestamp();

        $this->actingAs($person)->get('/o/'.$organisation->slug)->assertOk();

        $this->assertSame($before, $person->fresh()?->updated_at?->getTimestamp());
    }

    // 🛑 A role taken away is not given back by a remembered preference.
    public function test_a_remembered_organisation_the_person_has_lost_is_not_opened(): void
    {
        $kept = $this->organisation('Kept');
        $lost = $this->organisation('Lost');
        $other = $this->organisation('Other');
        $person = User::factory()->create();
        $this->grant($person, $kept);
        $this->grant($person, $other);
        $person->forceFill(['last_organisation_id' => $lost->id])->save();

        $this->actingAs($person)->get('/start')->assertRedirect(route('dashboard'));
    }

    public function test_the_list_of_organisations_is_still_one_click_away(): void
    {
        $organisation = $this->organisation('Listed');
        $person = User::factory()->create();
        $this->grant($person, $organisation);

        $this->actingAs($person)->get('/dashboard')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Dashboard/Home'));
    }

    public function test_signing_out_from_a_dashboard_page_loads_the_sign_in_page_which_says_so(): void
    {
        $this->actingAs(User::factory()->create())
            ->post('/logout', [], $this->inertia())
            ->assertStatus(409)
            ->assertHeader('X-Inertia-Location', route('login'));

        $this->assertGuest();

        $this->get('/login')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Auth/Login')
            ->where('signedOut', SignedOut::BY_CHOICE)
            ->where('t.signed_out.choice', 'You have signed out.'));
    }

    /**
     * 🛑 RM-694 (§8.13.6): a secret a page showed once does not come back from
     * the browser after the session ends. Signed-in pages are never stored,
     * their history is encrypted, and signing out has the browser forget the
     * key to it.
     */
    public function test_signed_in_pages_are_not_kept_and_signing_out_clears_their_history(): void
    {
        $page = $this->actingAs(User::factory()->create())->get('/dashboard')->assertOk();

        $this->assertStringContainsString('no-store', (string) $page->headers->get('Cache-Control'), '🛑 the back/forward cache may restore a signed-in page');
        $this->assertTrue($page->viewData('page')['encryptHistory'] ?? false, '🛑 the page history is kept in the clear');

        $this->post('/logout', [], $this->inertia())->assertStatus(409);
        $signIn = $this->get('/login')->assertOk();

        $this->assertTrue($signIn->viewData('page')['clearHistory'] ?? false, '🛑 the signed-out browser keeps the key to the old history');
    }

    public function test_signing_out_without_inertia_redirects_to_the_sign_in_page(): void
    {
        $this->actingAs(User::factory()->create())->post('/logout')->assertRedirect(route('login'));
    }

    public function test_the_first_click_after_the_idle_limit_loads_the_sign_in_page_not_a_401(): void
    {
        $this->actingAs(User::factory()->create())
            ->withSession($this->stamps(lastActivityMinutesAgo: EnforceSessionLifetime::IDLE_MINUTES + 1))
            ->get('/account', $this->inertia())
            ->assertStatus(409)
            ->assertHeader('X-Inertia-Location', route('login'));

        $this->assertGuest();

        $this->get('/login')->assertInertia(fn (Assert $page) => $page
            ->where('signedOut', SignedOut::IDLE)
            ->where('t.signed_out.idle', fn (string $text) => str_contains($text, EnforceSessionLifetime::IDLE_MINUTES.' minutes')));
    }

    public function test_the_absolute_limit_says_which_limit_it_was(): void
    {
        $this->actingAs(User::factory()->create())
            ->withSession([
                SessionStamps::AUTHENTICATED_AT => now()->subHours(EnforceSessionLifetime::ABSOLUTE_HOURS)->getTimestamp(),
                SessionStamps::LAST_ACTIVITY_AT => now()->getTimestamp(),
            ])
            ->get('/account', $this->inertia())
            ->assertStatus(409);

        $this->get('/login')->assertInertia(fn (Assert $page) => $page->where('signedOut', SignedOut::ABSOLUTE));
    }

    public function test_a_click_after_the_session_ended_elsewhere_loads_the_sign_in_page(): void
    {
        $this->get('/account', $this->inertia())
            ->assertStatus(409)
            ->assertHeader('X-Inertia-Location', route('login'));

        $this->get('/login')->assertInertia(fn (Assert $page) => $page->where('signedOut', SignedOut::ENDED));
    }

    // The JSON contract the dashboard's own scripts read is unchanged.
    public function test_a_json_request_after_the_idle_limit_still_gets_a_401(): void
    {
        $this->actingAs(User::factory()->create())
            ->withSession($this->stamps(lastActivityMinutesAgo: EnforceSessionLifetime::IDLE_MINUTES + 1))
            ->getJson('/account')
            ->assertUnauthorized();
    }

    public function test_an_ordinary_visit_to_the_sign_in_page_says_nothing_about_signing_out(): void
    {
        $this->get('/login')->assertInertia(fn (Assert $page) => $page->where('signedOut', null));
    }

    /**
     * The headers a dashboard click sends, with the current asset version so
     * Inertia's own version check does not answer first.
     *
     * @return array<string, string>
     */
    private function inertia(): array
    {
        return [
            'X-Inertia' => 'true',
            'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request()),
            'X-Requested-With' => 'XMLHttpRequest',
            'Accept' => '*/*',
        ];
    }

    /**
     * @return array<string, int>
     */
    private function stamps(int $lastActivityMinutesAgo): array
    {
        return [
            SessionStamps::AUTHENTICATED_AT => now()->subMinutes($lastActivityMinutesAgo + 1)->getTimestamp(),
            SessionStamps::LAST_ACTIVITY_AT => now()->subMinutes($lastActivityMinutesAgo)->getTimestamp(),
        ];
    }

    private function organisation(string $name): Organisation
    {
        return Organisation::query()->create([
            'name' => $name,
            'slug' => 'start-'.bin2hex(random_bytes(4)),
        ]);
    }

    private function grant(User $person, Organisation $organisation): void
    {
        DB::table('role_assignments')->insert([
            'id' => Uuid::toBytes(Uuid::v7()),
            'organisation_id' => $organisation->id,
            'subject_type' => 'user',
            'subject_id' => $person->id,
            'scope_type' => 'organisation',
            'scope_id' => $organisation->id,
            'role' => Role::OrgAdmin->value,
            'source' => 'manual',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
