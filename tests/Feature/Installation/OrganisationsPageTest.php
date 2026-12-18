<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Installation;

use App\Auth\InstallationOwners;
use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Auth\SessionStamps;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use App\Projects\RefusalWording;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * The installation's organisations in the dashboard (§8.2.1, RM-321).
 *
 * For whoever holds `installation.organisation.create`, the installation
 * owner, and 404 for everyone else. These hold who gets in, that every
 * organisation is listed with its project count, and that an organisation
 * created here has its creator as administrator, so the page that opens next
 * is one they can use.
 */
final class OrganisationsPageTest extends TestCase
{
    use DatabaseTransactions;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create();
        app(InstallationOwners::class)->grant($this->owner, 'test');
    }

    protected function tearDown(): void
    {
        app(OrganisationContext::class)->forget();

        parent::tearDown();
    }

    /** Organisations are listed by name, with how many projects each has, and found by name or address. */
    public function test_the_owner_finds_organisations_and_their_projects(): void
    {
        $tag = bin2hex(random_bytes(4));
        $busy = $this->organisation("Busy {$tag}");
        $quiet = $this->organisation("Quiet {$tag}");
        $this->organisation('Elsewhere');
        $this->project($busy, 'one');
        $this->project($busy, 'two');

        $this->actingAs($this->owner)->get('/installation/organisations?q='.$tag)->assertOk()
            ->assertInertia(fn (AssertableInertia $p): AssertableInertia => $p
                ->component('Installation/Organisations')
                ->where('search', $tag)
                ->where('organisations', fn ($rows): bool => array_column(iterator_to_array($rows), 'name') === ["Busy {$tag}", "Quiet {$tag}"]
                    && $this->row($rows, $busy)['projects'] === 2
                    && $this->row($rows, $quiet)['projects'] === 0
                    && $this->row($rows, $busy)['timezone'] === 'UTC')
                ->where('pages.total', 2)
                ->where('pages.last', 1)
                ->where('pages.next', null)
                ->where('timezones', fn ($zones): bool => in_array('Europe/London', iterator_to_array($zones), true))
                ->where('t.title', 'Organisations'));

        // By address too.
        $this->actingAs($this->owner)->get('/installation/organisations?q='.$quiet->slug)
            ->assertInertia(fn (AssertableInertia $p): AssertableInertia => $p
                ->where('organisations', fn ($rows): bool => array_column(iterator_to_array($rows), 'slug') === [$quiet->slug]));
    }

    /** Fifty a page, with a link to the next that keeps the search. */
    public function test_the_list_is_paged(): void
    {
        $tag = bin2hex(random_bytes(4));

        for ($i = 0; $i < 51; $i++) {
            $this->organisation(sprintf('Paged %s %02d', $tag, $i));
        }

        $this->actingAs($this->owner)->get('/installation/organisations?q='.$tag)
            ->assertInertia(fn (AssertableInertia $p): AssertableInertia => $p
                ->has('organisations', 50)
                ->where('pages.current', 1)
                ->where('pages.last', 2)
                ->where('pages.total', 51)
                ->where('pages.previous', null)
                ->where('pages.next', fn ($url): bool => is_string($url) && str_contains($url, 'q='.$tag) && str_contains($url, 'page=2')));

        $this->actingAs($this->owner)->get('/installation/organisations?q='.$tag.'&page=2')
            ->assertInertia(fn (AssertableInertia $p): AssertableInertia => $p
                ->has('organisations', 1)
                ->where('organisations.0.name', "Paged {$tag} 50"));
    }

    /** A search is the text typed: `%` and `_` match only themselves. */
    public function test_a_search_is_not_a_pattern(): void
    {
        $tag = bin2hex(random_bytes(4));
        $this->organisation("Plain {$tag}");

        $this->actingAs($this->owner)->get('/installation/organisations?q='.urlencode('%'.$tag))
            ->assertInertia(fn (AssertableInertia $p): AssertableInertia => $p->has('organisations', 0)->where('pages.total', 0));
        $this->actingAs($this->owner)->get('/installation/organisations?q='.urlencode('Plain_'.$tag))
            ->assertInertia(fn (AssertableInertia $p): AssertableInertia => $p->has('organisations', 0));
    }

    /**
     * 🛑 The creator becomes the new organisation's administrator, so the page
     * the form opens is one they can use. An organisation created alone has
     * nobody in it (§12.1).
     */
    public function test_creating_an_organisation_makes_its_creator_the_administrator(): void
    {
        $slug = 'made-'.bin2hex(random_bytes(3));

        $this->actingAs($this->owner)
            ->post('/installation/organisations', ['name' => 'Made Here', 'slug' => $slug, 'default_timezone' => 'Europe/London'])
            ->assertRedirect('/o/'.$slug)
            ->assertSessionHas('status', 'Created Made Here. You are its administrator.');

        $organisation = $this->find($slug);
        $this->assertSame('Made Here', $organisation->name);
        $this->assertSame('Europe/London', $organisation->default_timezone);

        $this->assertSame(
            [Role::OrgAdmin->value],
            DB::table('role_assignments')->where('organisation_id', $organisation->id)->where('subject_id', $this->owner->id)->pluck('role')->all(),
        );
        // A grant also bumps the permission epoch (§12.1), which records itself.
        $actions = DB::table('audit_events')->where('organisation_id', $organisation->id)->orderBy('sequence')->pluck('action')->all();
        $this->assertSame(['organisation.created', 'role.granted'], array_values(array_diff($actions, ['epoch.bumped'])));

        $this->actingAs($this->owner)->get('/o/'.$slug)->assertOk();
        $this->actingAs($this->owner)->get('/o/'.$slug.'/members')->assertOk();
    }

    /** A taken or unusable address is refused in words, and nothing is created. */
    public function test_a_taken_or_unusable_address_is_refused(): void
    {
        $taken = $this->organisation('Taken Co');
        $before = Organisation::query()->count();

        $this->actingAs($this->owner)->from('/installation/organisations')
            ->post('/installation/organisations', ['name' => 'Again', 'slug' => $taken->slug, 'default_timezone' => 'UTC'])
            ->assertRedirect('/installation/organisations')
            ->assertSessionHasErrors(['slug' => RefusalWording::organisation('organisation.slug_taken')]);

        $this->actingAs($this->owner)->from('/installation/organisations')
            ->post('/installation/organisations', ['name' => 'Bad', 'slug' => 'Not A Slug', 'default_timezone' => 'UTC'])
            ->assertSessionHasErrors(['slug' => RefusalWording::organisation('organisation.slug_unusable')]);

        $this->actingAs($this->owner)
            ->post('/installation/organisations', ['name' => 'Zone', 'slug' => 'zone-'.bin2hex(random_bytes(3)), 'default_timezone' => 'Mars/Olympus'])
            ->assertSessionHasErrors('default_timezone');

        $this->assertSame($before, Organisation::query()->count());
        $this->assertStringContainsString('already uses that address', RefusalWording::organisation('organisation.slug_taken'));
    }

    /** 🛑 §8.2.2: anybody else, an organisation's own administrator included, gets 404 and creates nothing. */
    public function test_anybody_else_is_not_found(): void
    {
        $organisation = $this->organisation('Theirs');
        $admin = User::factory()->create();
        DB::table('role_assignments')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $organisation->id,
            'subject_type' => 'user',
            'subject_id' => $admin->id,
            'role' => Role::OrgAdmin->value,
            'scope_type' => 'organisation',
            'scope_id' => $organisation->id,
            'source' => 'manual',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $before = Organisation::query()->count();

        $this->get('/installation/organisations')->assertRedirect(route('login'));

        foreach ([User::factory()->create(), $admin] as $person) {
            $this->actingAs($person)->get('/installation/organisations')->assertNotFound();
            $this->actingAs($person)->post('/installation/organisations', ['name' => 'X', 'slug' => 'x-'.bin2hex(random_bytes(3)), 'default_timezone' => 'UTC'])->assertNotFound();
        }

        $this->assertSame($before, Organisation::query()->count());
    }

    /** §8.13.5: creating one waits for a recent step-up, as every administrative change does. */
    public function test_creating_one_waits_for_a_step_up(): void
    {
        $slug = 'stale-'.bin2hex(random_bytes(3));
        $stale = [...SessionStamps::fresh(), SessionStamps::CONFIRMED_AT => now()->subHours(2)->getTimestamp()];

        $this->actingAs($this->owner)->withSession($stale)
            ->post('/installation/organisations', ['name' => 'Stale', 'slug' => $slug, 'default_timezone' => 'UTC'])
            ->assertRedirect();

        $this->assertNull(Organisation::query()->where('slug', $slug)->first());
        $this->actingAs($this->owner)->withSession($stale)->get('/installation/organisations')->assertOk();
    }

    /** The shell offers the page, and the health page, only to whoever each lets in. */
    public function test_the_sidebar_offers_the_pages_only_to_the_owner(): void
    {
        $this->actingAs($this->owner)->get('/installation/organisations')
            ->assertInertia(fn (AssertableInertia $p): AssertableInertia => $p
                ->where('shell.can.installation_organisations', true)
                ->where('shell.can.health', true));

        $this->actingAs(User::factory()->create())->get('/dashboard')
            ->assertInertia(fn (AssertableInertia $p): AssertableInertia => $p
                ->where('shell.can.installation_organisations', false)
                ->where('shell.can.health', false));
    }

    /** Every word the page shows has a French twin. */
    public function test_every_message_has_both_languages(): void
    {
        $en = __('dashboard.installation_organisations', [], 'en');
        $fr = __('dashboard.installation_organisations', [], 'fr');

        $this->assertIsArray($en);
        $this->assertIsArray($fr);
        $this->assertSame(array_keys($en), array_keys($fr));
        $this->assertIsArray($en['refused']);
        $this->assertIsArray($fr['refused']);
        $this->assertSame(array_keys($en['refused']), array_keys($fr['refused']));
    }

    private function organisation(string $name): Organisation
    {
        $context = app(OrganisationContext::class);
        $context->spanAllOrganisations();

        try {
            return Organisation::query()->create(['name' => $name, 'slug' => 'o-'.bin2hex(random_bytes(4))]);
        } finally {
            $context->forget();
        }
    }

    private function project(Organisation $organisation, string $slug): void
    {
        $context = app(OrganisationContext::class);
        $context->for($organisation->id);

        try {
            Project::query()->create(['organisation_id' => $organisation->id, 'slug' => $slug, 'name' => ucfirst($slug)]);
        } finally {
            $context->forget();
        }
    }

    private function find(string $slug): Organisation
    {
        $context = app(OrganisationContext::class);
        $context->spanAllOrganisations();

        try {
            return Organisation::query()->where('slug', $slug)->firstOrFail();
        } finally {
            $context->forget();
        }
    }

    /**
     * One organisation's row on the page.
     *
     * @return array<string, mixed>
     */
    private function row(mixed $rows, Organisation $organisation): array
    {
        foreach (is_iterable($rows) ? $rows : [] as $row) {
            if (is_array($row) && ($row['slug'] ?? null) === $organisation->slug) {
                return $row;
            }
        }

        $this->fail('no row for '.$organisation->slug);
    }
}
