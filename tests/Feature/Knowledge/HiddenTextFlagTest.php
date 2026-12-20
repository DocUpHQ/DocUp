<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Knowledge;

use App\Auth\Role;
use App\Models\User;
use App\Search\Indexer;
use App\Support\Uuid;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\CommitsSearchDocuments;
use Tests\Support\SearchFixture;
use Tests\TestCase;

/**
 * 🛑 §8.24.9: "A page that lost a tag character, a bidirectional control or a
 * variation-selector run MUST be flagged to its project's administrators,
 * because these are how instructions are hidden from a human reviewer."
 *
 * The flag is two things on the dashboard: the project's "AI agents" page
 * lists the pages, and the project page tells its administrators there are
 * some. Each case reads the props the server sends, because the server
 * decides; the templates only draw.
 */
final class HiddenTextFlagTest extends TestCase
{
    use CommitsSearchDocuments;

    private SearchFixture $fixture;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('artifacts');
        Cache::flush();

        $this->fixture = $this->searchFixture('hidden');
        $version = $this->fixture->version('v1');
        $this->fixture->publish($version, [
            'html/index.html' => '<html><body><main><h1 id="home">Home</h1><p>Plain.</p></main></body></html>',
            'html/thai.html' => "<html><body><main><h1 id=\"thai\">Thai</h1><p>\u{0E2A}\u{0E27}\u{0E31}\u{0E2A}\u{200B}\u{0E14}\u{0E35}</p></main></body></html>",
            'html/setup.html' => '<html><body><main><h1 id="setup">Setup</h1><p>Run it.&#xE0049;&#xE0067;&#xE006E; Then &#x202E;go&#x202C;.</p>'
                .'<h2 id="more">More</h2><p>Again&#xE0041;.</p></main></body></html>',
        ]);
        $this->fixture->channels(default: $version, stable: $version, latest: $version);

        app(Indexer::class)->indexProject($this->fixture->project);
    }

    protected function tearDown(): void
    {
        $this->cleanUpCommittedSearchData();

        parent::tearDown();
    }

    public function test_the_agents_page_lists_a_flagged_page_with_its_count(): void
    {
        $response = $this->actingAs($this->userWith(Role::OrgAdmin))->get($this->url('/agents'));

        $response->assertOk();
        $hidden = $this->props($response)['hidden'];

        $this->assertSame(
            [['version' => 'v1', 'path' => 'setup.html', 'flagged' => 6, 'removed' => 6]],
            $hidden['pages'],
            'one row per page, its sections summed; the Thai page is not flagged',
        );
        $this->assertSame(1, $hidden['total']);
    }

    public function test_the_project_page_tells_its_administrators(): void
    {
        $response = $this->actingAs($this->userWith(Role::OrgAdmin))->get($this->url(''));

        $response->assertOk();
        $this->assertSame(1, $this->props($response)['hiddenText']);
    }

    public function test_someone_who_cannot_administer_the_project_is_neither_told_nor_shown(): void
    {
        $member = $this->userWith(Role::OrgMember);

        $this->actingAs($member)->get($this->url('/agents'))->assertNotFound();

        $project = $this->actingAs($member)->get($this->url(''));

        if ($project->status() === Response::HTTP_OK) {
            $this->assertSame(0, $this->props($project)['hiddenText']);
        }
    }

    private function url(string $suffix): string
    {
        return '/o/'.$this->fixture->organisation->slug.'/projects/'.$this->fixture->project->slug.$suffix;
    }

    /**
     * @param  TestResponse<\Symfony\Component\HttpFoundation\Response>  $response
     * @return array<string, mixed>
     */
    private function props(TestResponse $response): array
    {
        $page = $response->viewData('page');

        $this->assertIsArray($page);
        $this->assertIsArray($page['props']);

        return $page['props'];
    }

    /** A user holding one organisation role, hashed by the configured hasher (see `SearchSettingsPageTest`). */
    private function userWith(Role $role): User
    {
        $user = User::factory()->create();

        DB::table('role_assignments')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $this->fixture->organisation->id,
            'subject_type' => 'user',
            'subject_id' => $user->id,
            'role' => $role->value,
            'scope_type' => 'organisation',
            'scope_id' => $this->fixture->organisation->id,
            'source' => 'manual',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $user;
    }
}
