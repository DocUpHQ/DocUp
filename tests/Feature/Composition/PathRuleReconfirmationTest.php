<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Composition;

use App\Access\ReaderPolicies;
use App\Auth\AccessLevel;
use App\Auth\ApiTokens;
use App\Auth\Capability;
use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Composition\Components;
use App\Composition\CompositionRefused;
use App\Composition\CompositionRejection;
use App\Composition\Mounts;
use App\Models\Component;
use App\Models\ComponentMount;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\Team;
use App\Models\TeamMember;
use App\Models\User;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\AbuseCorpus;
use Tests\TestCase;

/**
 * 🛑 §12.3: "Changing a mount prefix therefore invalidates dependent path
 * rules and MUST require re-confirmation — otherwise a prefix edit silently
 * re-scopes an access rule." (C-19)
 *
 * A mount moves by being detached and attached elsewhere, so both are
 * asked. Each refusal is shown with its control: the same change, naming
 * the rule, goes through.
 */
final class PathRuleReconfirmationTest extends TestCase
{
    use DatabaseTransactions;

    private OrganisationContext $context;

    private Organisation $organisation;

    private Project $project;

    private ProjectVersion $version;

    protected function setUp(): void
    {
        parent::setUp();

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $this->organisation = Organisation::query()->create([
            'name' => 'Rules Co',
            'slug' => 'rules-'.bin2hex(random_bytes(4)),
        ]);

        $this->context->for($this->organisation->id);

        $this->project = Project::query()->create([
            'slug' => 'manual-'.bin2hex(random_bytes(3)),
            'name' => 'Manual',
            'visibility' => AccessLevel::Public->value,
        ]);

        $this->version = new ProjectVersion;
        $this->version->forceFill([
            'organisation_id' => $this->organisation->id,
            'project_id' => $this->project->id,
            'slug' => 'latest',
            'kind' => 'channel',
            'language' => 'en',
            'visibility' => AccessLevel::Public->value,
            'publish_mode' => ProjectVersion::defaultPublishModeFor('channel'),
        ])->save();

        app(ReaderPolicies::class)->createFor($this->project);
    }

    protected function tearDown(): void
    {
        $this->context->forget();

        parent::tearDown();
    }

    /**
     * Attaching a component where a rule points re-scopes the rule to it.
     * Refused with the rule's id, nothing written; named, it mounts.
     */
    public function test_attaching_where_a_path_rule_points_needs_the_rule_reconfirmed(): void
    {
        $rule = $this->pathRule('/api');
        $component = $this->registerComponent('api-reference');

        try {
            app(Mounts::class)->attach($this->version, $component, 'api', isPrimary: false);
            $this->fail('🛑 §12.3: a mount re-scoped a path rule nobody re-confirmed');
        } catch (CompositionRefused $refused) {
            $this->assertSame(CompositionRejection::PathRulesNeedReconfirmation, $refused->rejection);
            $this->assertStringContainsString($rule, $refused->getMessage(), 'the refusal names the rule to re-confirm');
        }

        $this->assertSame(0, $this->mountsAt('api'), 'a refused mount leaves no row');

        app(Mounts::class)->attach($this->version, $component, 'api', isPrimary: false, confirmedPathRules: [$rule]);

        $this->assertSame(1, $this->mountsAt('api'));
    }

    /**
     * A rule that contains the mount depends on it as much as one inside it:
     * moving `docs/api` out from under `/docs` takes it out of the rule.
     */
    public function test_a_rule_containing_the_mount_depends_on_it_too(): void
    {
        $rule = $this->pathRule('/docs');

        $this->expectRefusal(fn () => app(Mounts::class)->attach(
            $this->version,
            $this->registerComponent('docs-api'),
            'docs/api',
            isPrimary: false,
        ));

        $this->assertStringContainsString($rule, $this->lastRefusal);
    }

    /**
     * Detaching a mount a rule points into leaves the rule protecting nothing,
     * and whatever is mounted there next inherits it. Refused, the mount
     * stays; named, it goes.
     */
    public function test_detaching_a_mount_a_path_rule_points_into_needs_the_rule_reconfirmed(): void
    {
        $rule = $this->pathRule('/reference/internal');

        $mount = app(Mounts::class)->attach(
            $this->version,
            $this->registerComponent('reference'),
            'reference',
            isPrimary: false,
            confirmedPathRules: [$rule],
        );

        $this->expectRefusal(fn () => app(Mounts::class)->detach($mount));
        $this->assertSame(1, $this->mountsAt('reference'), 'a refused detach leaves the mount');

        app(Mounts::class)->detach($mount, confirmedPathRules: [$rule]);

        $this->assertSame(0, $this->mountsAt('reference'));
    }

    /**
     * The control: rules the change does not re-scope ask for nothing. A
     * rule over the whole version covers the mount wherever it sits; a
     * disjoint prefix, another version's rule and another language's rule
     * do not reach it.
     */
    public function test_rules_the_change_does_not_rescope_ask_for_nothing(): void
    {
        $this->pathRule('/');
        $this->pathRule('/guide');
        $this->pathRule('/api', versionSlugs: ['other']);
        $this->pathRule('/api', languages: ['ja']);
        $this->pathRule('/apis');

        $mount = app(Mounts::class)->attach($this->version, $this->registerComponent('api'), 'api', isPrimary: false);
        app(Mounts::class)->detach($mount);

        $this->assertSame(0, $this->mountsAt('api'));
    }

    /**
     * 🛑 The exit criterion over the API: an unconfirmed attach and detach are
     * 422 with the identifier, and the same requests naming the rule in
     * `confirm_path_rules` succeed.
     */
    public function test_the_api_refuses_an_unconfirmed_mount_change_and_accepts_a_confirmed_one(): void
    {
        $rule = $this->pathRule('/api');
        [$token, $team] = $this->adminToken();

        $this->context->for($this->organisation->id);
        $component = (new Components)->register(
            organisationId: $this->organisation->id,
            key: 'api-'.bin2hex(random_bytes(3)),
            name: 'API',
            minAccess: AccessLevel::Public,
            ownerTeamId: $team,
        );
        $this->context->forget();

        $url = "/api/v3/projects/{$this->project->slug}/versions/{$this->version->slug}/mounts";
        $body = ['component' => Uuid::toText($component->id), 'mount_path' => 'api', 'is_primary' => false];

        $this->withToken($token)
            ->postJson($url, $body)
            ->assertStatus(422)
            ->assertJsonPath('error', AbuseCorpus::expect('composition-014'));

        $this->assertSame(0, $this->mountsAt('api'));

        $created = $this->withToken($token)
            ->postJson($url, [...$body, 'confirm_path_rules' => [$rule]])
            ->assertCreated()
            ->json('data.id');

        $this->assertIsString($created);

        $this->withToken($token)
            ->deleteJson($url.'/'.$created)
            ->assertStatus(422)
            ->assertJsonPath('error', CompositionRejection::PathRulesNeedReconfirmation->value);

        $this->withToken($token)
            ->deleteJson($url.'/'.$created, ['confirm_path_rules' => [$rule]])
            ->assertNoContent();

        $this->assertSame(0, $this->mountsAt('api'));
    }

    // ----------------------------------------------------------------- helpers

    private string $lastRefusal = '';

    /** @param  \Closure(): mixed  $change */
    private function expectRefusal(\Closure $change): void
    {
        try {
            $change();
            $this->fail('🛑 §12.3: a mount change re-scoped a path rule nobody re-confirmed');
        } catch (CompositionRefused $refused) {
            $this->assertSame(CompositionRejection::PathRulesNeedReconfirmation, $refused->rejection);
            $this->lastRefusal = $refused->getMessage();
        }
    }

    /**
     * @param  list<string>  $versionSlugs
     * @param  list<string>  $languages
     * @return string the rule's id, UUID text
     */
    private function pathRule(string $prefix, array $versionSlugs = [], array $languages = []): string
    {
        return Uuid::toText(app(ReaderPolicies::class)->addRule(
            $this->project,
            label: 'rule at '.$prefix,
            allow: true,
            requirement: ['leaf' => 'public'],
            versionSlugs: $versionSlugs,
            languages: $languages,
            pathPatterns: [$prefix],
        ));
    }

    private function registerComponent(string $key): Component
    {
        return (new Components)->register(
            organisationId: $this->organisation->id,
            key: $key.'-'.bin2hex(random_bytes(3)),
            name: $key,
            minAccess: AccessLevel::Public,
        );
    }

    /**
     * Counted without the tenancy scope, by the organisation explicitly, so
     * the API test can ask between requests without declaring a context the
     * middleware must declare for itself.
     */
    private function mountsAt(string $path): int
    {
        return ComponentMount::withoutGlobalScopes()
            ->where('organisation_id', $this->organisation->id)
            ->where('project_version_id', $this->version->id)
            ->where('mount_path', $path)
            ->count();
    }

    /**
     * A project admin's token, and a team they are in, so a component the
     * team owns is theirs to mount (§8.7.8) and only the rule is in question.
     *
     * @return array{0: string, 1: string} the token, and the team's id (raw bytes)
     */
    private function adminToken(): array
    {
        $this->context->spanAllOrganisations();

        $admin = User::query()->create([
            'name' => 'Admin',
            'email' => 'admin-'.bin2hex(random_bytes(4)).'@example.test',
            'password' => 'x',
        ]);

        DB::table('role_assignments')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'subject_type' => 'user',
            'subject_id' => $admin->id,
            'scope_type' => 'project',
            'scope_id' => $this->project->id,
            'role' => Role::ProjectAdmin->value,
            'source' => 'manual',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->context->for($this->organisation->id);

        $team = new Team;
        $team->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'name' => 'Writers',
            'slug' => 'writers-'.bin2hex(random_bytes(3)),
        ])->save();

        $member = new TeamMember;
        $member->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'team_id' => $team->id,
            'user_id' => $admin->id,
        ])->save();

        [, $plaintext] = app(ApiTokens::class)->mint(
            user: $admin,
            organisation: $this->organisation,
            name: 'mounter-'.bin2hex(random_bytes(3)),
            capabilities: [Capability::ProjectUpdate],
        );

        // Forgotten before any request runs: the middleware declares the
        // context itself.
        $this->context->forget();

        return [(string) $plaintext, $team->id];
    }
}
