<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Versions;

use App\Audit\ActorType;
use App\Audit\Audit;
use App\Auth\AccessLevel;
use App\Auth\OrganisationContext;
use App\Automation\AutomationAction;
use App\Automation\AutomationTrigger;
use App\Builds\Jobs\RunBuild;
use App\Builds\RepositoryFanout;
use App\Models\AutomationRule;
use App\Models\BuildRequest;
use App\Models\Component;
use App\Models\ComponentMount;
use App\Models\ComponentSource;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\ProjectVersionManifest;
use App\Models\Repository;
use App\Versions\DiscoveredRef;
use App\Versions\RefKind;
use App\Versions\VersionOperations;
use App\Versions\VersionRefused;
use App\Webhooks\PushEvent;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * §8.6.15, §8.6.4, §8.2.8: what one repository's news does to a project's
 * versions (RM-449, RM-450, RM-451, RM-461, RM-466).
 *
 * Everything here goes through the container's {@see RepositoryFanout}, which is
 * what a webhook and the poll use. The defects these tests hold down were each
 * between two classes that were right on their own.
 */
final class RefListTest extends TestCase
{
    use DatabaseTransactions;

    private Organisation $organisation;

    private Project $project;

    /** The version that mounts both components, and is the project's default. */
    private ProjectVersion $main;

    private Repository $handbook;

    private Repository $reference;

    private RepositoryFanout $fanout;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        Storage::fake('artifacts');

        app(OrganisationContext::class)->spanAllOrganisations();
        $this->organisation = Organisation::query()->create(['name' => 'Refs Co', 'slug' => 'refs-'.bin2hex(random_bytes(4))]);
        app(OrganisationContext::class)->for($this->organisation->id);

        $this->handbook = $this->repository('handbook');
        $this->reference = $this->repository('reference');
        [$this->project, $this->main] = $this->projectOn([$this->handbook, $this->reference]);
        $this->fanout = app(RepositoryFanout::class);
    }

    protected function tearDown(): void
    {
        app(OrganisationContext::class)->forget();

        parent::tearDown();
    }

    // ------------------------------------------------------------ one push

    /** 🛑 RM-461: a push names one ref, and says nothing about the others. */
    public function test_a_push_to_one_branch_leaves_every_other_version_alone(): void
    {
        $this->ruleOn(AutomationTrigger::VersionDisappeared, AutomationAction::DeleteVersion);
        $this->poll($this->handbook, ['main', 'v1.0.0', 'v2.0.0']);

        $this->push($this->handbook, 'main', RefKind::Branch);

        foreach (['v1.0.0', 'v2.0.0'] as $slug) {
            $version = $this->version($slug);

            $this->assertNotNull($version, '🛑 a push to main deleted '.$slug);
            $this->assertTrue($version->listed, $slug.' left the version menu');
            $this->assertNull($version->ref_disappeared_at);
        }

        $this->assertSame('v2.0.0', $this->channel('stable'));
        $this->assertSame(0, $this->audited('version.ref_disappeared'));
    }

    /** 🛑 RM-449: a repository's whole list speaks for that repository. */
    public function test_one_repository_does_not_hide_the_versions_of_another(): void
    {
        $this->ruleOn(AutomationTrigger::VersionDisappeared, AutomationAction::DeleteVersion);
        $this->poll($this->handbook, ['main', 'v1.0.0']);
        $this->poll($this->reference, ['main', '2024']);

        $this->assertTrue($this->version('v1.0.0')?->listed, '🛑 the other repository hid it');
        $this->assertTrue($this->version('2024')?->listed);

        // A ref both have is gone when the last of them says so.
        $this->poll($this->reference, ['main', '2024', 'v1.0.0']);
        $this->poll($this->handbook, ['main']);
        $this->assertTrue($this->version('v1.0.0')?->listed, 'the reference still has it');

        $this->poll($this->reference, ['main', '2024']);
        $this->assertNull($this->version('v1.0.0'), 'and now nobody does, so the rule deletes it');
        $this->assertNotNull($this->version('2024'));
    }

    /**
     * A project from before the lists were kept: a version nobody has claimed is
     * not called gone until every repository of the project has been compared.
     */
    public function test_a_version_no_list_has_claimed_waits_for_every_repository(): void
    {
        $this->poll($this->handbook, ['main', 'v1.0.0']);
        $this->poll($this->reference, ['main', '2024']);
        DB::table('project_refs')->where('project_id', $this->project->id)->delete();
        $this->reference->forceFill(['refs_compared_at' => null])->save();

        $this->poll($this->handbook, ['main', 'v1.0.0']);
        $this->assertTrue($this->version('2024')?->listed, '🛑 it may be the other repository\'s');

        $this->poll($this->reference, ['main']);
        $this->assertFalse($this->version('2024')?->listed, 'and once that one has answered, it is not');
        $this->assertTrue($this->version('v1.0.0')?->listed);
    }

    /** Both repositories have a `main`, each with its own commit. */
    public function test_a_branch_both_repositories_have_is_not_built_on_every_poll(): void
    {
        $this->poll($this->handbook, ['main'], '1');
        $this->poll($this->reference, ['main'], '2');
        BuildRequest::query()->where('project_version_id', $this->main->id)->delete();

        $this->poll($this->handbook, ['main'], '1');
        $this->poll($this->reference, ['main'], '2');
        $this->assertSame(0, $this->requestsFor($this->main), '🛑 nothing moved in either repository');

        $this->poll($this->reference, ['main'], '3');
        $this->assertSame(2, $this->requestsFor($this->main), 'nothing is published yet, so both of its parts are built');
    }

    // ------------------------------------------------------------ a return

    /** A version a sync hid is listed again when its ref returns. One a person hid is not. */
    public function test_a_returning_ref_undoes_only_what_the_sync_did(): void
    {
        $this->poll($this->handbook, ['main', 'v1.0.0', 'v2.0.0', 'v3.0.0']);
        $hidden = $this->version('v2.0.0');
        $this->assertInstanceOf(ProjectVersion::class, $hidden);
        app(VersionOperations::class)->setListed($hidden, false);

        $this->poll($this->handbook, ['main']);
        $this->assertFalse($this->version('v1.0.0')?->listed);

        // Hidden by the sync, and then by a person, which is a decision.
        $decided = $this->version('v3.0.0');
        $this->assertInstanceOf(ProjectVersion::class, $decided);
        app(VersionOperations::class)->setListed($decided, false);

        $this->poll($this->handbook, ['main', 'v1.0.0', 'v2.0.0', 'v3.0.0']);

        $this->assertTrue($this->version('v1.0.0')?->listed, 'only the sync had hidden it');
        $this->assertFalse($this->version('v2.0.0')?->listed, 'a person hid it before');
        $this->assertFalse($this->version('v3.0.0')?->listed, 'a person hid it while it was gone');
        $this->assertSame(3, $this->audited('version.ref_returned'));
    }

    /** 🛑 The repair: what earlier syncs hid by mistake comes back with the first comparison. */
    public function test_versions_hidden_by_mistake_are_listed_again_after_the_upgrade(): void
    {
        $this->poll($this->handbook, ['main', 'v1.0.0', 'v2.0.0', 'v3.0.0']);
        $byPerson = $this->version('v3.0.0');
        $this->assertInstanceOf(ProjectVersion::class, $byPerson);
        app(VersionOperations::class)->setListed($byPerson, false);

        // As the old sync left them: one still "gone", one returned and still hidden.
        ProjectVersion::query()->whereIn('slug', ['v1.0.0', 'v3.0.0'])->where('project_id', $this->project->id)->update(['listed' => false, 'ref_disappeared_at' => now()]);
        ProjectVersion::query()->where('slug', 'v2.0.0')->where('project_id', $this->project->id)->update(['listed' => false]);
        Audit::record(action: 'version.ref_disappeared', actorType: ActorType::System, subjectType: 'project_version', subjectId: (string) $this->version('v2.0.0')?->id, organisationId: $this->organisation->id);

        $this->repair('markVersionsASyncHid');

        $this->poll($this->handbook, ['main', 'v1.0.0', 'v2.0.0', 'v3.0.0']);

        $this->assertTrue($this->version('v1.0.0')?->listed);
        $this->assertTrue($this->version('v2.0.0')?->listed);
        $this->assertFalse($this->version('v3.0.0')?->listed, 'a person hid this one');
    }

    /**
     * 🛑 The other half of the repair: a version deleted before the upgrade. One a
     * rule deleted by mistake comes back, and one a person deleted does not.
     */
    public function test_versions_deleted_before_the_upgrade_are_told_apart(): void
    {
        $this->poll($this->handbook, ['main', 'v1.0.0', 'v2.0.0']);
        ProjectVersion::query()->where('slug', 'v1.0.0')->where('project_id', $this->project->id)->update(['listed' => false, 'ref_disappeared_at' => now()]);
        $this->deleteVersion('v1.0.0');
        $this->deleteVersion('v2.0.0');
        DB::table('version_slug_reservations')->where('project_id', $this->project->id)->delete();
        DB::table('project_refs')->where('project_id', $this->project->id)->delete();

        $this->repair('reserveDeletedSlugs');
        $this->poll($this->handbook, ['main', 'v1.0.0', 'v2.0.0']);

        $this->assertTrue($this->version('v1.0.0')?->listed, '🛑 a push elsewhere had it deleted');
        $this->assertNull($this->version('v2.0.0'), 'a person deleted this one');
    }

    // ---------------------------------------------------------- a deletion

    /**
     * 🛑 RM-450: deleting a version whose branch is still there neither stops
     * later syncs nor brings the version back, and the next project on the
     * repository is still synchronised.
     */
    public function test_a_deleted_version_stays_deleted_while_its_branch_exists(): void
    {
        [$other] = $this->projectOn([$this->handbook]);
        $this->poll($this->handbook, ['main', 'v1.0.0']);
        $this->deleteVersion('v1.0.0');

        $this->push($this->handbook, 'v1.0.0', RefKind::Tag);
        $this->poll($this->handbook, ['main', 'v1.0.0', 'v2.0.0']);

        $this->assertNull($this->version('v1.0.0'), 'somebody deleted it on purpose');
        $this->assertNotNull($this->version('v2.0.0'), '🛑 and the sync went on');
        $this->assertNotNull($this->version('v2.0.0', $other), '🛑 and reached the next project');
    }

    /** 🛑 §8.2.8: the address of a deleted version is nobody else's, before the purge or after. */
    public function test_a_deleted_versions_address_is_not_reused(): void
    {
        $this->poll($this->handbook, ['main', 'v1.0.0']);
        $this->deleteVersion('v1.0.0');

        foreach (['deleted', 'purged'] as $state) {
            if ($state === 'purged') {
                ProjectVersion::onlyTrashed()->where('project_id', $this->project->id)->forceDelete();
            }

            foreach ([
                fn (): ProjectVersion => app(VersionOperations::class)->create($this->project, 'v1.0.0'),
                fn (): ProjectVersion => app(VersionOperations::class)->rename($this->main, 'v1.0.0'),
            ] as $attempt) {
                try {
                    $attempt();
                    $this->fail('the address of a '.$state.' version was given away');
                } catch (VersionRefused $refused) {
                    $this->assertStringContainsString('slug_taken', $refused->getMessage());
                }
            }

            $this->poll($this->handbook, ['main', 'v1.0.0', 'V1.0.0']);
            $this->assertNull($this->version('v1.0.0'), 'nor by a tag that reduces to it, when '.$state);
        }

        $this->assertSame(1, ProjectVersion::query()->where('project_id', $this->project->id)->where('ref_name', 'V1.0.0')->count());
    }

    /**
     * A branch that went, had its version deleted by a rule, and is pushed again:
     * the same documentation at the address readers know.
     */
    public function test_a_branch_that_returns_after_its_version_was_deleted_has_its_address_back(): void
    {
        $this->ruleOn(AutomationTrigger::VersionDisappeared, AutomationAction::DeleteVersion);

        foreach (['deleted', 'purged'] as $state) {
            $this->poll($this->handbook, ['main', 'v1.0.0']);
            $this->assertNotNull($this->version('v1.0.0'));
            $this->poll($this->handbook, ['main']);
            $this->assertNull($this->version('v1.0.0'));

            if ($state === 'purged') {
                ProjectVersion::onlyTrashed()->where('project_id', $this->project->id)->forceDelete();
            }

            // The project was closed in the meantime.
            $this->project->forceFill(['has_ever_been_guarded' => $state === 'deleted'])->save();
            $this->poll($this->handbook, ['main', 'v1.0.0']);

            $back = $this->version('v1.0.0');
            $this->assertInstanceOf(ProjectVersion::class, $back, 'the branch is back, when '.$state);
            $this->assertTrue($back->listed);
            $this->assertFalse($back->published, 'its files went with the deletion');

            if ($state === 'deleted') {
                $this->assertSame(AccessLevel::Restricted, $back->visibility, '🛑 §8.6.3: no wider than a new version');
                $back->forceFill(['visibility' => AccessLevel::Public->value])->save();
            }
        }
    }

    /** The branch of a deleted version goes, and a later one of that name is new. */
    public function test_a_deleted_versions_branch_may_be_made_again(): void
    {
        $this->poll($this->handbook, ['main', 'v1.0.0']);
        $this->deleteVersion('v1.0.0');

        // The other repository not having it means nothing.
        $this->poll($this->reference, ['main']);
        $this->poll($this->handbook, ['main', 'v1.0.0']);
        $this->assertNull($this->version('v1.0.0'));

        $this->poll($this->handbook, ['main']);
        $this->poll($this->handbook, ['main', 'v1.0.0']);
        $this->assertNotNull($this->version('v1.0.0'));
    }

    // ------------------------------------------------------------ channels

    /** 🛑 RM-451: the sync itself moves `stable`, `latest` and the default. */
    public function test_a_pushed_tag_moves_stable_without_anybodys_help(): void
    {
        $this->project->forceFill(['default_version_id' => null])->save();
        $this->poll($this->handbook, ['main', 'v1.9.0']);

        $this->assertSame('v1.9.0', $this->channel('stable'));
        $this->assertSame('main', $this->channel('latest'), 'the repository\'s default branch');
        $this->assertNotNull($this->project->refresh()->default_version_id, '§8.6.14: a stated fallback');

        $epoch = (int) DB::table('projects')->where('id', $this->project->id)->value('routing_epoch');
        $this->push($this->handbook, 'v2.0.0', RefKind::Tag);

        $this->assertSame('v2.0.0', $this->channel('stable'), '🛑 the release is pushed and the old one is still stable');
        $this->assertGreaterThan($epoch, (int) DB::table('projects')->where('id', $this->project->id)->value('routing_epoch'));
    }

    /** `latest` is the default branch of the repository that owns the root. */
    public function test_a_second_repository_does_not_move_latest(): void
    {
        $this->reference->forceFill(['default_branch' => 'trunk'])->save();
        $this->poll($this->handbook, ['main']);
        $this->poll($this->reference, ['trunk']);

        $this->assertSame('main', $this->channel('latest'));
    }

    /** 🛑 §8.20.1: a fork chooses its branch names, and none of them is ours. */
    public function test_a_fork_s_branch_name_moves_nothing(): void
    {
        $this->poll($this->handbook, ['main', 'v1.0.0']);
        $preview = $this->main->replicate(['id', 'id_text']);
        $preview->forceFill(['slug' => 'pr-7', 'kind' => 'preview', 'ref_name' => 'stable', 'listed' => false])->save();

        $this->ruleOn(AutomationTrigger::VersionDisappeared, AutomationAction::DeleteVersion);
        $this->poll($this->handbook, ['main', 'v1.0.0']);
        $this->assertSame('v1.0.0', $this->channel('stable'), '🛑 an unreviewed preview became stable');
        $this->assertNotNull($this->version('pr-7'), 'and no list of ours says it is gone');

        $preview->forceFill(['ref_name' => 'main'])->save();
        $this->project->forceFill(['preview_policy' => 'all_dependent_versions'])->save();
        BuildRequest::query()->where('project_version_id', $this->main->id)->delete();
        $this->push($this->handbook, 'main', RefKind::Branch);
        $this->assertSame(0, $this->requestsFor($preview), 'a push to our main is not a push to theirs');
        $this->assertSame(2, $this->requestsFor($this->main), 'one for each of its parts');
    }

    // ------------------------------------------------- the parts of a site

    /**
     * 🛑 RM-455: the second repository calls its branch `master`. The build has
     * always taken that one; no push to it ever asked for the build.
     */
    public function test_a_push_to_the_second_repository_builds_its_part_and_no_other(): void
    {
        $this->reference->forceFill(['default_branch' => 'master'])->save();
        $part = $this->componentFrom($this->reference);
        ComponentMount::query()->where('component_id', $part->id)->update(['selector_kind' => 'latest_success', 'selector_value' => null]);
        $this->publishSomething($this->main);

        $this->push($this->reference, 'master', RefKind::Branch);
        $this->assertSame([$part->id], $this->componentsAskedFor($this->main), '🛑 the wrong part was built, or none');

        $this->push($this->reference, 'a-topic', RefKind::Branch);
        $this->assertSame([], $this->componentsAskedFor($this->main), 'a branch this site does not use');

        $this->push($this->handbook, 'main', RefKind::Branch);
        $this->assertSame([$this->componentFrom($this->handbook)->id], $this->componentsAskedFor($this->main));

        // The poll reads it the same way, and once.
        $this->poll($this->reference, ['master'], '4');
        $this->componentsAskedFor($this->main);
        $this->poll($this->reference, ['master'], '4');
        $this->assertSame([], $this->componentsAskedFor($this->main), 'nothing moved');
        $this->poll($this->reference, ['master'], '5');
        $this->assertSame([$part->id], $this->componentsAskedFor($this->main));
    }

    /** A mount that names its branch is built by a push to that branch, in whichever version it is. */
    public function test_a_push_builds_the_versions_whose_mount_names_the_branch(): void
    {
        $this->project->forceFill(['preview_policy' => 'all_dependent_versions'])->save();
        $part = $this->componentFrom($this->reference);
        $this->publishSomething($this->main);
        ComponentMount::query()->where('component_id', $part->id)->update(['selector_kind' => 'track_branch', 'selector_value' => 'stable-docs']);

        $this->push($this->reference, 'stable-docs', RefKind::Branch);
        $this->assertSame([$part->id], $this->componentsAskedFor($this->main));

        ComponentMount::query()->where('component_id', $part->id)->update(['selector_kind' => 'pinned_commit', 'selector_value' => str_repeat('a', 40)]);
        $this->push($this->reference, 'stable-docs', RefKind::Branch);
        $this->assertSame([], $this->componentsAskedFor($this->main), 'a pinned commit does not move');
    }

    /** One push to a shared repository does not rebuild every release that falls back to its default branch. */
    public function test_only_the_default_version_follows_the_default_branch(): void
    {
        $this->project->forceFill(['preview_policy' => 'all_dependent_versions'])->save();
        $this->reference->forceFill(['default_branch' => 'master'])->save();
        $this->push($this->handbook, 'v1.0.0', RefKind::Tag);
        $release = $this->version('v1.0.0');
        $this->assertInstanceOf(ProjectVersion::class, $release);
        $this->componentsAskedFor($release);
        ComponentMount::query()->where('component_id', $this->componentFrom($this->reference)->id)->update(['selector_kind' => 'latest_success', 'selector_value' => null]);

        $this->push($this->reference, 'master', RefKind::Branch);

        $this->assertSame([], $this->componentsAskedFor($release));
        $this->assertNotSame([], $this->componentsAskedFor($this->main));
    }

    // ------------------------------------------------------- a build action

    /** 🛑 RM-466: a `build` rule builds, through the wiring production uses. */
    public function test_a_build_rule_builds_the_new_version(): void
    {
        $this->ruleOn(AutomationTrigger::VersionCreated, AutomationAction::Build, '^v');

        $this->push($this->handbook, 'v2.0.0', RefKind::Tag);

        $version = $this->version('v2.0.0');
        $this->assertInstanceOf(ProjectVersion::class, $version);
        $this->assertSame(1, $this->requestsFor($version), '🛑 recorded as fired, and nothing was built');
        Queue::assertPushed(RunBuild::class, 1);
    }

    /** The push that created the version does not build it a second time. */
    public function test_a_build_rule_and_the_push_do_not_both_build(): void
    {
        $this->project->forceFill(['preview_policy' => 'all_dependent_versions'])->save();
        $this->ruleOn(AutomationTrigger::VersionCreated, AutomationAction::Build);

        $this->push($this->handbook, 'v2.0.0', RefKind::Tag);

        Queue::assertPushed(RunBuild::class, 1);
    }

    // ------------------------------------------------------------- helpers

    /** @param  list<string>  $refs  a name starting with a digit or a `v` is a tag */
    private function poll(Repository $repository, array $refs, string $sha = '1'): void
    {
        $this->fanout->poll($repository->refresh(), array_map(
            static fn (string $name): DiscoveredRef => new DiscoveredRef(
                $name,
                preg_match('/^(v|\d)/i', $name) === 1 ? RefKind::Tag : RefKind::Branch,
                str_repeat($sha, 40),
            ),
            $refs,
        ));
    }

    private function push(Repository $repository, string $ref, RefKind $kind): void
    {
        $this->fanout->dispatch($repository->refresh(), new PushEvent(
            deliveryId: bin2hex(random_bytes(8)),
            event: 'push',
            repositoryIdentifier: $repository->provider_repo_id,
            refName: $ref,
            refKind: $kind,
            commitSha: str_repeat('f', 40),
        ));
    }

    /** One step of the migration that repairs an existing installation. */
    private function repair(string $step): void
    {
        $migration = require database_path('migrations/2026_12_23_050000_record_which_repository_showed_each_ref.php');
        (new \ReflectionMethod($migration, $step))->invoke($migration);
    }

    private function version(string $slug, ?Project $project = null): ?ProjectVersion
    {
        return ProjectVersion::query()->where('project_id', ($project ?? $this->project)->id)->where('slug', $slug)->first();
    }

    private function deleteVersion(string $slug): void
    {
        $version = $this->version($slug);
        $this->assertInstanceOf(ProjectVersion::class, $version);

        app(VersionOperations::class)->delete($version);
    }

    private function channel(string $name): ?string
    {
        $id = $this->project->refresh()->getAttribute('resolved_'.$name.'_version_id');

        return ProjectVersion::query()->whereKey($id)->first()?->slug;
    }

    private function requestsFor(ProjectVersion $version): int
    {
        return BuildRequest::query()->where('project_version_id', $version->id)->count();
    }

    /**
     * The components asked for since the last time this was read.
     *
     * @return list<string|null>
     */
    private function componentsAskedFor(ProjectVersion $version): array
    {
        $requests = BuildRequest::query()->where('project_version_id', $version->id);
        $asked = array_values((clone $requests)->orderBy('id')->pluck('component_id')->all());
        $requests->delete();

        return $asked;
    }

    /** A version that serves something builds only what changed. */
    private function publishSomething(ProjectVersion $version): void
    {
        $manifest = new ProjectVersionManifest;
        $manifest->forceFill([
            'organisation_id' => $version->organisation_id,
            'project_version_id' => $version->id,
            'revision' => 1,
            'mounts_json' => ['mounts' => []],
        ])->save();
        $version->forceFill(['published_manifest_id' => $manifest->id])->save();
    }

    private function audited(string $action): int
    {
        return DB::table('audit_events')->where('organisation_id', $this->organisation->id)->where('action', $action)->count();
    }

    private function ruleOn(AutomationTrigger $trigger, AutomationAction $action, ?string $pattern = null): void
    {
        (new AutomationRule)->forceFill([
            'organisation_id' => $this->organisation->id,
            'project_id' => $this->project->id,
            'position' => 1,
            'label' => $action->value,
            'trigger' => $trigger->value,
            'action' => $action->value,
            'ref_kind' => 'any',
            'ref_pattern' => $pattern,
            'enabled' => true,
        ])->save();
    }

    private function repository(string $name): Repository
    {
        $repository = new Repository;
        $repository->forceFill([
            'organisation_id' => $this->organisation->id,
            'provider' => 'github',
            'provider_host' => 'github.com',
            'clone_url' => 'https://github.com/docup/'.$name.'.git',
            'normalised_url' => 'https://github.com/docup/'.$name,
            'default_branch' => 'main',
            'provider_repo_id' => $name,
            'webhook_state' => 'provisioned',
        ])->save();

        return $repository;
    }

    /**
     * A public project whose `main` mounts one component from each repository,
     * the first at the root.
     *
     * @param  list<Repository>  $repositories
     * @return array{0: Project, 1: ProjectVersion}
     */
    private function projectOn(array $repositories): array
    {
        $project = Project::query()->create(['slug' => 'docs-'.bin2hex(random_bytes(3)), 'name' => 'Docs', 'visibility' => 'public']);

        $version = new ProjectVersion;
        $version->forceFill([
            'organisation_id' => $this->organisation->id,
            'project_id' => $project->id,
            'slug' => 'main',
            'kind' => 'channel',
            'language' => 'en',
            'visibility' => AccessLevel::Public->value,
            'ref_name' => 'main',
            'ref_kind' => 'branch',
            'ref_commit_sha' => str_repeat('0', 40),
        ])->save();
        $project->forceFill(['default_version_id' => $version->id])->save();

        foreach ($repositories as $index => $repository) {
            $component = $this->componentFrom($repository);

            (new ComponentMount)->forceFill([
                'organisation_id' => $this->organisation->id,
                'project_version_id' => $version->id,
                'component_id' => $component->id,
                'mount_path' => $index === 0 ? '/' : '/part-'.$index,
                'selector_kind' => 'pinned_ref',
                'selector_value' => 'main',
                'is_required' => true,
                'is_primary' => $index === 0,
                'min_access_snapshot' => AccessLevel::Public->value,
            ])->save();
        }

        return [$project, $version];
    }

    /** The one component a repository's root is, shared by the projects that mount it. */
    private function componentFrom(Repository $repository): Component
    {
        $source = ComponentSource::query()->where('repository_id', $repository->id)->first();

        if ($source instanceof ComponentSource) {
            return Component::query()->whereKey($source->component_id)->sole();
        }

        $component = new Component;
        $component->forceFill([
            'organisation_id' => $this->organisation->id,
            'key' => 'part-'.bin2hex(random_bytes(3)),
            'name' => 'Part',
            'min_access' => AccessLevel::Public->value,
        ])->save();

        (new ComponentSource)->forceFill([
            'organisation_id' => $this->organisation->id,
            'component_id' => $component->id,
            'repository_id' => $repository->id,
            'source_path' => '',
            'module' => 'ROOT',
            'priority' => 0,
            'state' => 'active',
        ])->save();

        return $component;
    }
}
