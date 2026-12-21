<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Seo;

use App\Auth\ApiTokens;
use App\Auth\Capability;
use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Models\Project;
use App\Models\User;
use App\Projects\AiCrawlerSettings;
use App\Seo\AiCrawlers;
use App\Seo\GeneratedArtifacts;
use App\Seo\GeneratedStore;
use App\Support\Uuid;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\PendingCommand;
use Tests\Support\CommitsSearchDocuments;
use Tests\Support\SearchFixture;
use Tests\TestCase;

/**
 * §8.24.17: "A project administrator MUST be able to allow or refuse,
 * separately, crawlers that collect for model training, AI search crawlers,
 * and agents fetching on a person's request. The generated `robots.txt`
 * carries a group for each known user agent … Every change is audited."
 *
 * Through a real publish and the real generator, and through each of the
 * three ways an administrator makes the change: the dashboard, API v3 and
 * the CLI.
 */
final class AiCrawlerPolicyTest extends TestCase
{
    use CommitsSearchDocuments;

    private SearchFixture $fixture;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('artifacts');
        Cache::flush();

        $this->fixture = $this->searchFixture('crawl');
        $version = $this->fixture->version('v1');
        $this->fixture->publish($version, ['html/index.html' => '<html><body><main><h1>Home</h1></main></body></html>']);
        $this->fixture->channels(default: $version, stable: $version, latest: $version);
    }

    protected function tearDown(): void
    {
        $this->cleanUpCommittedSearchData();

        parent::tearDown();
    }

    public function test_refusing_training_names_every_training_agent_and_no_other(): void
    {
        $this->set(['training' => 'refuse']);
        $robots = $this->robots();

        foreach ($this->tokens('training') as $token) {
            $this->assertStringContainsString("User-agent: {$token}\nDisallow: /\n", $robots, $token);
        }

        foreach ([...$this->tokens('search'), ...$this->tokens('user')] as $token) {
            $this->assertStringNotContainsString('User-agent: '.$token."\n", $robots, $token);
        }

        $this->assertStringContainsString("User-agent: *\nAllow: /", $robots, 'everyone else is still welcome');
    }

    public function test_refusing_search_or_user_agents_changes_only_their_own_groups(): void
    {
        $this->set(['search' => 'refuse']);
        $search = $this->robots();

        $this->set(['search' => 'allow', 'user' => 'refuse']);
        $user = $this->robots();

        foreach ($this->tokens('search') as $token) {
            $this->assertStringContainsString('User-agent: '.$token."\n", $search);
            $this->assertStringNotContainsString('User-agent: '.$token."\n", $user);
        }

        foreach ($this->tokens('user') as $token) {
            $this->assertStringContainsString('User-agent: '.$token."\n", $user);
            $this->assertStringNotContainsString('User-agent: '.$token."\n", $search);
        }

        foreach ($this->tokens('training') as $token) {
            $this->assertStringNotContainsString('User-agent: '.$token."\n", $search.$user);
        }
    }

    public function test_inherit_follows_the_installation_default(): void
    {
        $before = $this->robots();
        $this->assertStringNotContainsString('User-agent: GPTBot', $before, 'shipped as allow');

        config(['docup.ai_crawlers.training' => 'refuse']);
        app(GeneratedArtifacts::class)->regenerate($this->project());

        $this->assertStringContainsString("User-agent: GPTBot\nDisallow: /\n", $this->robots());
    }

    public function test_every_change_is_audited_with_what_it_was_and_what_it_became(): void
    {
        $this->set(['training' => 'refuse']);

        $row = DB::table('audit_events')
            ->where('action', 'project.ai_crawler_policy_updated')
            ->where('subject_id', $this->fixture->project->id)
            ->first();

        $this->assertNotNull($row);
        $payload = json_decode((string) $row->payload, true);
        $this->assertSame(['training' => 'inherit'], $payload['before'] ?? null);
        $this->assertSame(['training' => 'refuse'], $payload['after'] ?? null);
    }

    public function test_the_dashboard_saves_for_an_administrator_and_refuses_a_member(): void
    {
        $url = '/o/'.$this->fixture->organisation->slug.'/projects/'.$this->fixture->project->slug.'/agents';

        $this->actingAs($this->userWith(Role::OrgMember))->put($url, ['training' => 'refuse'])->assertNotFound();
        $this->assertSame('inherit', $this->project()->ai_training_crawlers);

        $this->actingAs($this->userWith(Role::OrgAdmin))->put($url, ['training' => 'refuse', 'user' => 'allow'])->assertRedirect();
        $this->assertSame('refuse', $this->project()->ai_training_crawlers);
        $this->assertSame('allow', $this->project()->ai_user_agents);

        $this->actingAs($this->userWith(Role::OrgAdmin))->put($url, ['training' => 'sometimes'])->assertSessionHasErrors('training');

        $page = $this->actingAs($this->userWith(Role::OrgAdmin))->get($url);
        $page->assertOk();
        $kinds = $page->viewData('page')['props']['crawlers']['kinds'];
        $this->assertSame(['training', 'search', 'user'], array_column($kinds, 'kind'));
        $this->assertSame('refuse', $kinds[0]['effective']);
    }

    public function test_the_cli_shows_and_sets_the_policy(): void
    {
        $admin = $this->userWith(Role::OrgAdmin);
        $subject = $this->fixture->organisation->slug.'/'.$this->fixture->project->slug;

        // Run explicitly: a PendingCommand held in a variable runs only when it
        // is destroyed, which would be after the assertions that follow.
        /** @var PendingCommand $refused */
        $refused = $this->artisan('docup:ai-crawlers', ['project' => $subject, '--search' => 'refuse']);
        $refused->assertFailed()->run();

        /** @var PendingCommand $set */
        $set = $this->artisan('docup:ai-crawlers', ['project' => $subject, '--search' => 'refuse', '--as' => $admin->email]);
        $set->assertSuccessful()->run();

        $this->assertSame('refuse', $this->project()->ai_search_crawlers);

        /** @var PendingCommand $shown */
        $shown = $this->artisan('docup:ai-crawlers', ['project' => $subject, '--json' => true]);
        $shown->expectsOutputToContain('"choice": "refuse"')->assertSuccessful()->run();
    }

    /** §8.19.1's parity: the same policy through API v3, read with `project.view`, written with `project.update`. */
    public function test_the_api_reads_and_writes_the_same_policy(): void
    {
        $admin = $this->userWith(Role::OrgAdmin);
        $url = '/api/v3/projects/'.$this->fixture->project->slug.'/ai-crawlers';

        $read = $this->withToken($this->token($admin, [Capability::ProjectView]))->getJson($url)->assertOk();
        $this->assertSame(['training', 'search', 'user'], array_column((array) $read->json('data.kinds'), 'kind'));
        $this->assertSame(AiCrawlers::list()['reviewed'], $read->json('data.reviewed'));

        $this->withToken($this->token($admin, [Capability::ProjectView]))->putJson($url, ['training' => 'refuse'])->assertForbidden();

        $this->withToken($this->token($admin, [Capability::ProjectUpdate]))
            ->putJson($url, ['training' => 'refuse'])
            ->assertOk()
            ->assertJsonPath('data.kinds.0.effective', 'refuse');

        $this->withToken($this->token($admin, [Capability::ProjectUpdate]))->putJson($url, ['training' => 'never'])->assertUnprocessable();
        $this->assertStringContainsString("User-agent: GPTBot\nDisallow: /\n", $this->robots());
    }

    /** @param  list<Capability>  $capabilities */
    private function token(User $user, array $capabilities): string
    {
        $context = app(OrganisationContext::class);
        $context->for($this->fixture->organisation->id);

        [, $plaintext] = app(ApiTokens::class)->mint(
            user: $user,
            organisation: $this->fixture->organisation,
            name: 'crawlers-'.bin2hex(random_bytes(3)),
            capabilities: $capabilities,
        );

        $context->forget();

        return $plaintext;
    }

    /** @param  array<string, string>  $choices */
    private function set(array $choices): void
    {
        app(AiCrawlerSettings::class)->set($this->project(), $choices, null);
    }

    private function project(): Project
    {
        return Project::withoutGlobalScopes()->findOrFail($this->fixture->project->id);
    }

    /** @return list<string> */
    private function tokens(string $kind): array
    {
        return array_values(array_map(
            static fn (array $agent): string => $agent['token'],
            array_filter(AiCrawlers::list()['agents'], static fn (array $agent): bool => $agent['category'] === $kind),
        ));
    }

    private function robots(): string
    {
        $mount = DB::table('domain_mounts')->where('project_id', $this->fixture->project->id)->first();
        $this->assertNotNull($mount);

        $robots = app(GeneratedStore::class)->get((string) $mount->id, (int) $mount->generated_revision, 'robots.txt');
        $this->assertIsString($robots);

        return $robots;
    }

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
