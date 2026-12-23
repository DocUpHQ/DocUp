<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Versions;

use App\Auth\AccessLevel;
use App\Auth\ApiTokens;
use App\Auth\Capability;
use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Automation\AutomationAction;
use App\Automation\AutomationEngine;
use App\Automation\AutomationTrigger;
use App\Models\AutomationRule;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\User;
use App\Support\Uuid;
use App\Versions\SyncOutcome;
use App\Versions\VersionOperations;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 🛑 §12.3's version-level access level has **one** writer, and §10.8 says what
 * that writer owes.
 *
 * Two things were found wrong together. `project_versions.visibility` had no
 * API surface at all — a version created and published through §8.19.1's floor
 * was a 404 for every reader with no way to open it — and the one place that
 * *did* write the column, `AutomationEngine`, was not bumping `authz_epoch`.
 *
 * 🛑 The missing bump is the serious half. §10.8's table names "visibility
 * change" among the four causes of an `authz_epoch` bump, and without it a
 * version made **private** goes on being readable from the decision caches:
 * one request at Tier A/B, and a grant's entire TTL at Tier C (§8.12.11).
 * §8.6.3 says making a project public must never retroactively expose a
 * version; the same sentence read in the disclosure direction is this test, and
 * it was the direction with no invalidation.
 */
final class VersionVisibilityTest extends TestCase
{
    use DatabaseTransactions;

    private OrganisationContext $context;

    private Organisation $organisation;

    private Project $project;

    private ProjectVersion $version;

    private User $operator;

    private VersionOperations $versions;

    protected function setUp(): void
    {
        parent::setUp();

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $this->organisation = Organisation::query()->create([
            'name' => 'Visibility Co',
            'slug' => 'vis-'.bin2hex(random_bytes(4)),
        ]);

        $this->operator = User::query()->create([
            'name' => 'Operator',
            'email' => 'vis-'.bin2hex(random_bytes(4)).'@example.test',
            'password' => 'x',
        ]);

        DB::table('role_assignments')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'subject_type' => 'user',
            'subject_id' => $this->operator->id,
            'scope_type' => 'organisation',
            'scope_id' => $this->organisation->id,
            'role' => Role::OrgAdmin->value,
            'source' => 'manual',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->context->for($this->organisation->id);

        $this->project = Project::query()->create([
            'slug' => 'docs',
            'name' => 'Docs',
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
        ])->save();

        $this->versions = app(VersionOperations::class);

        $this->context->forget();
    }

    protected function tearDown(): void
    {
        $this->context->forget();

        parent::tearDown();
    }

    // ------------------------------------------------------------ §10.8's bump

    /**
     * 🛑 Making a version private moves `authz_epoch`.
     *
     * The decision caches are keyed on it (§10.8), so without the bump the
     * reader who could read this version a second ago still can.
     */
    public function test_closing_a_version_bumps_the_authz_epoch(): void
    {
        $this->context->for($this->organisation->id);

        $before = (int) $this->project->refresh()->authz_epoch;

        $changed = $this->versions->setVisibility(
            $this->version,
            AccessLevel::Restricted,
            $this->operator->id,
        );

        $this->assertTrue($changed);
        $this->assertGreaterThan(
            $before,
            (int) $this->project->refresh()->authz_epoch,
            '§10.8 names "visibility change" among the causes; without the bump a version made '
            .'private stays readable from the decision caches.',
        );

        $this->context->forget();
    }

    /**
     * 🛑 And so does the **automation** path, which is where the omission was.
     *
     * `AutomationEngine` held the only copy of this write and did not bump.
     * The action now goes through the same writer, and this asserts it rather
     * than the delegation — a future author who inlines the column write again
     * fails here, where a test on the call graph would not.
     */
    public function test_the_automation_action_bumps_it_too(): void
    {
        $this->context->for($this->organisation->id);

        $rule = new AutomationRule;
        $rule->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'project_id' => $this->project->id,
            'position' => 1,
            'label' => 'close it',
            'trigger' => AutomationTrigger::VersionCreated->value,
            'action' => AutomationAction::MakePrivate->value,
            'ref_kind' => 'any',
            'enabled' => true,
            'continue_matching' => false,
        ])->save();

        $before = (int) $this->project->refresh()->authz_epoch;

        app(AutomationEngine::class)->apply($this->project, new SyncOutcome(created: [$this->version]));

        $this->assertSame(
            AccessLevel::Restricted,
            $this->version->refresh()->visibility,
            'the rule did not fire, so this test proves nothing about the bump',
        );

        $this->assertGreaterThan($before, (int) $this->project->refresh()->authz_epoch);

        $this->context->forget();
    }

    /** A no-op change writes nothing and moves no epoch. */
    public function test_setting_the_level_it_already_has_changes_nothing(): void
    {
        $this->context->for($this->organisation->id);

        $before = (int) $this->project->refresh()->authz_epoch;

        $this->assertFalse(
            $this->versions->setVisibility($this->version, AccessLevel::Public, $this->operator->id),
        );

        $this->assertSame($before, (int) $this->project->refresh()->authz_epoch);

        $this->context->forget();
    }

    // -------------------------------------------------------- §8.6.3's latch

    /**
     * 🛑 §8.6.3: the latch is set when a version goes non-public and is **never**
     * cleared.
     *
     * "A newly discovered version MUST inherit `private` whenever the project
     * has **ever** had a non-public access rule, so that making a project
     * public can never retroactively expose a version." *Ever* — so going back
     * to public must not unlatch it, or the next branch is born public.
     */
    public function test_the_latch_is_set_on_closing_and_survives_reopening(): void
    {
        $this->context->for($this->organisation->id);

        $this->assertNotTrue($this->project->refresh()->has_ever_been_guarded);

        $this->versions->setVisibility($this->version, AccessLevel::Members, $this->operator->id);

        $this->assertTrue($this->project->refresh()->has_ever_been_guarded);

        $this->versions->setVisibility($this->version, AccessLevel::Public, $this->operator->id);

        $this->assertTrue(
            $this->project->refresh()->has_ever_been_guarded,
            '§8.6.3 says "ever": a version going public again must not unlatch the project.',
        );

        $this->context->forget();
    }

    // ------------------------------------------------------------ the endpoint

    /** The level a reader is judged against is reachable through the API (§8.19.1). */
    public function test_the_endpoint_sets_the_level_and_presents_it(): void
    {
        $token = $this->mint([Capability::ProjectVisibilityUpdate, Capability::ProjectView]);

        $this->withToken($token)
            ->putJson('/api/v3/projects/docs/versions/latest/visibility', ['visibility' => 'members'])
            ->assertOk()
            ->assertJsonPath('data.visibility', 'members');

        $this->context->for($this->organisation->id);
        $this->assertSame(AccessLevel::Members, $this->version->refresh()->visibility);
        $this->context->forget();
    }

    /**
     * 🛑 And `project.update` alone does not reach it.
     *
     * §12.2 separates `project.visibility.update` because changing who may read
     * documentation is not the same act as editing it. A token that could open
     * a version while holding only the editing capability would make the split
     * decorative.
     */
    public function test_a_token_holding_only_project_update_is_refused(): void
    {
        $token = $this->mint([Capability::ProjectUpdate, Capability::ProjectView]);

        /*
         * Asking for a level the version is not at, so a handler that wrote
         * before it refused would show: the version starts public and the
         * request asks for members (RM-768, B66-2). Asking for public, as
         * this did, could not tell.
         */
        $this->context->for($this->organisation->id);
        $this->assertSame(AccessLevel::Public, $this->version->refresh()->visibility, 'the premise');
        $this->context->forget();

        $this->withToken($token)
            ->putJson('/api/v3/projects/docs/versions/latest/visibility', ['visibility' => 'members'])
            ->assertForbidden();

        $this->context->for($this->organisation->id);
        $this->assertSame(
            AccessLevel::Public,
            $this->version->refresh()->visibility,
            'the refusal has to happen before the write, not after it',
        );
        $this->context->forget();
    }

    /** @param list<Capability> $capabilities */
    private function mint(array $capabilities): string
    {
        $this->context->for($this->organisation->id);

        [, $plaintext] = app(ApiTokens::class)->mint(
            user: $this->operator,
            organisation: $this->organisation,
            name: 'vis-'.bin2hex(random_bytes(3)),
            capabilities: $capabilities,
        );

        $this->context->forget();

        return (string) $plaintext;
    }
}
