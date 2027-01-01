<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Retention;

use App\Artifacts\ArtifactStore;
use App\Auth\OrganisationContext;
use App\Auth\Providers\Bindings;
use App\Auth\Role;
use App\Auth\RoleAssignments;
use App\Auth\Scope;
use App\Branding\Assets\AssetStore;
use App\Console\Commands\PurgeCommand;
use App\Models\Build;
use App\Models\BuildSource;
use App\Models\Component;
use App\Models\ComponentSource;
use App\Models\DomainTombstone;
use App\Models\ManifestBuild;
use App\Models\NotificationSuppression;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\Repository;
use App\Models\Team;
use App\Models\TeamMember;
use App\Models\User;
use App\Organisations\Teams;
use App\Retention\Purgeable;
use App\Retention\Retention;
use App\Retention\RetentionClass;
use App\Retention\RetentionSweep;
use App\Support\SecretToken;
use App\Support\Uuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

/**
 * 🛑 §8.22.6's mandatory hard purge, for every model that soft-deletes.
 *
 * "`deleted_at` MUST be a recovery window, not a state: a mandatory scheduled
 * hard purge at 30 days, not operator-optional, documented as the erasure
 * latency floor."
 *
 * This was first proved for `projects` and `organisations`, the only
 * soft-deletable models then. Later there were seven and the purge still
 * reached two — so a deleted team's membership rows, personal data under
 * §8.22.7's own register, sat behind a `deleted_at` indefinitely while
 * `docup:purge` reported success. These tests are what would have failed.
 */
final class HardPurgeTest extends TestCase
{
    use DatabaseTransactions;

    private OrganisationContext $context;

    protected function setUp(): void
    {
        parent::setUp();

        // 🛑 docup:purge reads the whole artifact store (RM-820): never the real one.
        Storage::fake('artifacts');

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /**
     * 🛑 Every soft-deletable model is reached, one row at a time.
     *
     * Each model is deleted on its own and purged on its own, so a failure
     * names the model rather than "something in the purge". The parent is left
     * alive in each case: this is the purge reaching a child, not a cascade
     * doing it on the way past.
     */
    public function test_each_soft_deletable_model_is_hard_purged_past_the_window(): void
    {
        $window = app(Retention::class)->days(RetentionClass::SoftDeletedRows);

        foreach (array_keys(Purgeable::MODELS) as $class) {
            $row = $this->makeOne($class);
            $table = $row->getTable();
            $key = (string) $row->getKey();

            $row->delete();

            $this->assertSame(
                1,
                $this->countTrashed($class, $key),
                $table.' did not soft-delete, so this case proves nothing',
            );

            Carbon::setTestNow(now()->addDays($window + 1));

            $this->assertSame(0, Artisan::call('docup:purge', [], new BufferedOutput));

            $this->assertSame(
                0,
                $this->countTrashed($class, $key),
                '🛑 '.$table.' soft-deletes and is never hard-purged, so §8.22.6\'s 30-day floor '
                    .'does not apply to it: "deleted" means "hidden"',
            );

            Carbon::setTestNow();
        }
    }

    /**
     * 🛑 RM-227 (§10.8): purging an organisation regenerates its members'
     * dashboard sessions. The cascade that removes their role assignments and
     * team memberships calls no code, so before the fix no permission epoch
     * moved and a member kept a session the organisation had granted. An
     * outsider's epoch does not move.
     */
    /**
     * 🛑 RM-682 (§8.5.1): purging a disconnected repository keeps the
     * sources of builds made from it, with where they came from. The
     * cascade deleted them, and with them the ref and commit each served
     * build was pinned to.
     */
    public function test_purging_a_repository_keeps_the_sources_of_its_builds(): void
    {
        $organisation = $this->organisation();
        $repository = $this->repository($organisation);
        $build = $this->build($organisation);
        $this->context->for($organisation->id);
        $source = new BuildSource;
        $source->forceFill([
            'organisation_id' => $organisation->id,
            'build_id' => $build,
            'repository_id' => $repository->id,
            'ref' => 'main',
            'commit_sha' => str_repeat('a', 40),
            'source_path' => '',
        ])->save();
        $this->context->spanAllOrganisations();

        $this->assertSame($repository->normalised_url, $source->refresh()->repository_url, 'the source does not name where it came from');

        $repository->delete();
        Carbon::setTestNow(now()->addDays(app(Retention::class)->days(RetentionClass::SoftDeletedRows) + 1));
        $this->assertSame(0, Artisan::call('docup:purge', [], new BufferedOutput));
        Carbon::setTestNow();

        $this->assertSame(0, DB::table('repositories')->where('id', $repository->id)->count(), 'the repository was not purged, so this proves nothing');
        $kept = DB::table('build_sources')->where('id', $source->id)->first();
        $this->assertNotNull($kept, '🛑 purging a repository deleted the sources of a published build');
        $this->assertNull($kept->repository_id);
        $this->assertSame($repository->normalised_url, $kept->repository_url);
        $this->assertSame(str_repeat('a', 40), $kept->commit_sha);
    }

    /**
     * 🛑 RM-683 (§8.22.6): an organisation with reader sign-in is purged. A
     * binding a reader had signed in through, or a share link named, held
     * the delete in place, so it threw and every sweep after it was skipped.
     */
    public function test_an_organisation_with_reader_sign_in_is_purged(): void
    {
        $organisation = $this->organisation();
        $this->context->for($organisation->id);
        $project = Project::query()->create(['slug' => 'p-'.bin2hex(random_bytes(3)), 'name' => 'P', 'visibility' => 'members']);
        $binding = app(Bindings::class)->create(
            scopeType: 'project',
            scopeId: $project->id,
            type: 'password',
            name: 'readers',
            secrets: ['password' => 'Reading-Room-42'],
            organisationId: $organisation->id,
        );
        DB::table('reader_identities')->insert([
            'id' => Uuid::v7(), 'organisation_id' => $organisation->id, 'binding_id' => $binding,
            'subject_hash' => random_bytes(32), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $secret = SecretToken::generate('docup_rlink');
        DB::table('reader_credentials')->insert([
            'id' => Uuid::v7(), 'organisation_id' => $organisation->id, 'project_id' => $project->id, 'binding_id' => $binding,
            'kind' => 'shared_link', 'label' => 'auditors', 'secret_hash' => SecretToken::hash($secret),
            'secret_hash_prefix' => SecretToken::prefix($secret), 'version_selector' => '[]', 'path_patterns' => '[]',
            'expires_at' => now()->addWeek(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->context->spanAllOrganisations();

        $organisation->delete();
        Carbon::setTestNow(now()->addDays(app(Retention::class)->days(RetentionClass::SoftDeletedRows) + 1));
        $output = new BufferedOutput;
        $this->assertSame(0, Artisan::call('docup:purge', [], $output), $output->fetch());
        Carbon::setTestNow();

        $this->assertSame(0, DB::table('organisations')->where('id', $organisation->id)->count(), '🛑 the organisation could not be purged');
        $this->assertSame(0, DB::table('auth_provider_bindings')->where('id', $binding)->count());
        $this->assertSame(0, DB::table('reader_identities')->where('binding_id', $binding)->count());
    }

    /**
     * 🛑 RM-683: one phase that fails does not skip the others, and the
     * command says so with its exit code.
     */
    public function test_a_failing_sweep_skips_nothing_else_and_fails_the_command(): void
    {
        $this->app->bind(RetentionSweep::class, static fn () => throw new \RuntimeException('the sweep broke'));

        $organisation = $this->organisation();
        $organisation->delete();
        Carbon::setTestNow(now()->addDays(app(Retention::class)->days(RetentionClass::SoftDeletedRows) + 1));
        $output = new BufferedOutput;
        $status = Artisan::call('docup:purge', [], $output);
        Carbon::setTestNow();

        $this->assertSame(0, DB::table('organisations')->where('id', $organisation->id)->count(), 'the purge before the broken sweep did not run');
        $this->assertSame(1, $status, 'a broken sweep reported success');
    }

    /**
     * 🛑 RM-685 (§8.22.6): a purged project takes what names it by scope: its
     * sign-in method and its sealed secret, the readers that method vouched
     * for, its roles, tokens, flag overrides, theme and subscriptions. They
     * outlived it, out of reach of every page and command.
     */
    public function test_a_purged_project_leaves_nothing_that_names_it(): void
    {
        $organisation = $this->organisation();
        $this->context->for($organisation->id);
        $project = Project::query()->create(['slug' => 'p-'.bin2hex(random_bytes(3)), 'name' => 'P', 'visibility' => 'members']);
        $binding = app(Bindings::class)->create(
            scopeType: 'project',
            scopeId: $project->id,
            type: 'password',
            name: 'readers',
            secrets: ['password' => 'Reading-Room-42'],
            organisationId: $organisation->id,
        );
        DB::table('reader_identities')->insert([
            'id' => Uuid::v7(), 'organisation_id' => $organisation->id, 'binding_id' => $binding,
            'subject_hash' => random_bytes(32), 'display_label' => 'A reader', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $member = User::factory()->create();
        app(RoleAssignments::class)->grant($member, Role::ProjectReader, Scope::Project, $project->id, $organisation->id, 'manual');
        DB::table('feature_flag_overrides')->insert([
            'id' => Uuid::v7(), 'scope_type' => 'project', 'scope_id' => $project->id,
            'flag' => 'analytics', 'enabled' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('notification_subscriptions')->insert([
            'id' => Uuid::v7(), 'organisation_id' => $organisation->id, 'user_id' => $member->id, 'project_id' => $project->id,
            'channel' => 'mail', 'digest' => 'daily', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->context->spanAllOrganisations();

        $project->delete();
        Carbon::setTestNow(now()->addDays(app(Retention::class)->days(RetentionClass::SoftDeletedRows) + 1));
        $output = new BufferedOutput;
        $this->assertSame(0, Artisan::call('docup:purge', [], $output), $output->fetch());
        Carbon::setTestNow();

        $this->assertSame(0, DB::table('projects')->where('id', $project->id)->count(), 'the project was not purged, so this proves nothing');
        $this->assertSame(0, DB::table('auth_provider_bindings')->where('id', $binding)->count(), '🛑 the project\'s sign-in method and its secret outlived it');
        $this->assertSame(0, DB::table('reader_identities')->where('binding_id', $binding)->count(), '🛑 its readers\' names outlived it');
        $this->assertSame(0, DB::table('role_assignments')->where('scope_type', 'project')->where('scope_id', $project->id)->count());
        $this->assertSame(0, DB::table('feature_flag_overrides')->where('scope_type', 'project')->where('scope_id', $project->id)->count());
        $this->assertSame(0, DB::table('notification_subscriptions')->where('project_id', $project->id)->count());
    }

    /**
     * 🛑 RM-833 (§8.22.6): a purged project's uploaded files go too, once no
     * row names them. The store is content-addressed, so a file another scope
     * still names stays, and so does one an upload has only just written.
     */
    public function test_the_purge_collects_theme_asset_files_no_row_names(): void
    {
        Storage::fake('theme-assets');
        $store = AssetStore::make();
        $organisation = $this->organisation();
        $this->context->for($organisation->id);
        $project = Project::query()->create(['slug' => 'p-'.bin2hex(random_bytes(3)), 'name' => 'P', 'visibility' => 'members']);
        $this->context->spanAllOrganisations();

        $files = [];

        foreach (['project only' => [['project', $project->id]], 'shared' => [['project', $project->id], ['organisation', $organisation->id]], 'just written' => []] as $name => $owners) {
            $hash = hash('sha256', $name);
            $store->put($hash, 'png', $name);
            $files[$name] = AssetStore::path($hash, 'png');

            foreach ($owners as [$scope, $scopeId]) {
                DB::table('theme_assets')->insert([
                    'id' => Uuid::v7(), 'organisation_id' => $organisation->id, 'scope_type' => $scope, 'scope_id' => $scopeId,
                    'kind' => 'logo', 'content_hash' => $hash, 'media_type' => 'image/png', 'source_media_type' => 'image/png',
                    'byte_size' => strlen($name), 'label' => $name, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }

            if ($name !== 'just written') {
                touch(Storage::disk('theme-assets')->path($files[$name]), time() - PurgeCommand::THEME_ASSET_GRACE_SECONDS - 60);
            }
        }

        $project->delete();
        Carbon::setTestNow(now()->addDays(app(Retention::class)->days(RetentionClass::SoftDeletedRows) + 1));
        $output = new BufferedOutput;
        $this->assertSame(0, Artisan::call('docup:purge', [], $output), $output->fetch());
        Carbon::setTestNow();

        $disk = Storage::disk('theme-assets');
        $this->assertFalse($disk->exists($files['project only']), '🛑 the purged project\'s file outlived every row that named it');
        $this->assertTrue($disk->exists($files['shared']), '🛑 a file the organisation still names was deleted');
        $this->assertTrue($disk->exists($files['just written']), 'a file an upload has just written was deleted before its row could commit');
    }

    public function test_purging_an_organisation_bumps_its_members_permission_epochs(): void
    {
        $organisation = $this->organisation();
        $byRole = User::factory()->create();
        $byTeam = User::factory()->create();
        $outsider = User::factory()->create();

        app(RoleAssignments::class)->grant($byRole, Role::OrgAdmin, Scope::Organisation, $organisation->id, $organisation->id, 'manual');
        // Written directly: Teams::addMember() wants the user in the
        // organisation first, and this user is a member by team alone.
        $member = new TeamMember;
        $member->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $organisation->id,
            'team_id' => app(Teams::class)->create($organisation->id, 'Writers', 'writers-'.bin2hex(random_bytes(3)))->id,
            'user_id' => $byTeam->id,
        ])->save();

        $before = DB::table('users')->whereIn('id', [$byRole->id, $byTeam->id, $outsider->id])->pluck('permission_epoch', 'id');

        $organisation->delete();
        Carbon::setTestNow(now()->addDays(app(Retention::class)->days(RetentionClass::SoftDeletedRows) + 1));
        $this->assertSame(0, Artisan::call('docup:purge', [], new BufferedOutput));
        Carbon::setTestNow();

        $this->assertSame(0, DB::table('organisations')->where('id', $organisation->id)->count(), 'the organisation was not purged, so this case proves nothing');

        $after = DB::table('users')->whereIn('id', [$byRole->id, $byTeam->id, $outsider->id])->pluck('permission_epoch', 'id');

        $this->assertSame((int) $before[$byRole->id] + 1, (int) $after[$byRole->id], '🛑 the org admin keeps a session the purged organisation granted');
        $this->assertSame((int) $before[$byTeam->id] + 1, (int) $after[$byTeam->id], '🛑 the team member keeps a session the purged organisation granted');
        $this->assertSame((int) $before[$outsider->id], (int) $after[$outsider->id], 'a user outside the organisation was bumped');
    }

    /**
     * 🛑 §8.7.9: a purged version's builds go with it, and one that another
     * project serves does not. Its row names the version that caused it, which
     * is not everybody who serves it.
     */
    public function test_a_purged_version_takes_only_the_files_nobody_else_serves(): void
    {
        Storage::fake('artifacts');
        $store = app(ArtifactStore::class);
        $version = $this->makeOne(ProjectVersion::class);
        $this->assertInstanceOf(ProjectVersion::class, $version);
        $this->context->for($version->organisation_id);
        $component = $this->makeComponent(Organisation::query()->findOrFail($version->organisation_id));

        $builds = [];

        foreach (['shared', 'alone'] as $name) {
            $builds[$name] = $this->save(new Build, [
                'organisation_id' => $version->organisation_id,
                'project_version_id' => $version->id,
                'component_id' => $component->id,
                'content_key' => hash('sha256', $name.bin2hex(random_bytes(8))),
                'state' => 'published',
            ]);
            $store->put($store->keyFor((string) $builds[$name]->getKey(), 'html/index.html'), '<!doctype html>');
        }

        $other = $this->save(new ProjectVersion, [
            'organisation_id' => $version->organisation_id,
            'project_id' => $version->project_id,
            'slug' => 'other',
            'kind' => 'release',
        ]);
        $manifest = Uuid::v7();
        DB::table('project_version_manifests')->insert([
            'id' => $manifest,
            'organisation_id' => $version->organisation_id,
            'project_version_id' => $other->getKey(),
            'revision' => 1,
            'mounts_json' => json_encode([]),
            'created_at' => now(),
        ]);
        $this->save(new ManifestBuild, [
            'organisation_id' => $version->organisation_id,
            'manifest_id' => $manifest,
            'build_id' => $builds['shared']->getKey(),
            'component_id' => $component->id,
        ]);
        $other->forceFill(['published_manifest_id' => $manifest])->save();

        $version->delete();
        $this->context->spanAllOrganisations();
        Carbon::setTestNow(now()->addDays(app(Retention::class)->days(RetentionClass::SoftDeletedRows) + 1));
        $this->assertSame(0, Artisan::call('docup:purge', [], new BufferedOutput));

        $this->assertNotSame([], $store->list($store->prefixFor((string) $builds['shared']->getKey())), 'the other version lost its pages');
        $this->assertSame([], $store->list($store->prefixFor((string) $builds['alone']->getKey())));
    }

    /**
     * 🛑 RM-516 (§8.2.8): a purged project takes its versions' files with it.
     * Its versions go by cascade, which never ran the branch that discards
     * bytes, and their builds were then kept as retained copies for ever.
     */
    public function test_a_purged_project_takes_its_versions_files(): void
    {
        Storage::fake('artifacts');
        $store = app(ArtifactStore::class);
        $project = $this->makeOne(Project::class);
        $this->assertInstanceOf(Project::class, $project);
        $version = $this->save(new ProjectVersion, [
            'organisation_id' => $project->organisation_id,
            'project_id' => $project->id,
            'slug' => 'latest',
            'kind' => 'release',
        ]);
        $component = $this->makeComponent(Organisation::query()->findOrFail($project->organisation_id));

        $builds = [];

        foreach (range(1, 4) as $copy) {
            $builds[] = $build = $this->save(new Build, [
                'organisation_id' => $project->organisation_id,
                'project_version_id' => $version->getKey(),
                'component_id' => $component->id,
                'content_key' => hash('sha256', $copy.bin2hex(random_bytes(8))),
                'state' => 'published',
                'finished_at' => now()->subHours(5 - $copy),
            ]);
            $store->put($store->keyFor((string) $build->getKey(), 'html/index.html'), '<!doctype html>');
        }

        $project->delete();
        $this->context->spanAllOrganisations();
        Carbon::setTestNow(now()->addDays(app(Retention::class)->days(RetentionClass::SoftDeletedRows) + 1));
        $this->assertSame(0, Artisan::call('docup:purge', [], new BufferedOutput));
        $this->assertSame(0, Artisan::call('docup:purge', [], new BufferedOutput), 'a second night keeps nothing either');

        foreach ($builds as $build) {
            $this->assertSame([], $store->list($store->prefixFor((string) $build->getKey())), '🛑 a purged project left its pages in the store');
        }
    }

    /**
     * 🛑 RM-643 (§8.8.9): a purged component takes its builds' files with it.
     * Its builds went by cascade, and the collector works from build rows, so
     * the documentation stayed in storage for ever.
     */
    public function test_a_purged_component_takes_its_builds_files(): void
    {
        Storage::fake('artifacts');
        $store = app(ArtifactStore::class);
        $organisation = $this->organisation();
        $component = $this->makeComponent($organisation);

        $build = $this->save(new Build, [
            'organisation_id' => $organisation->id,
            'component_id' => $component->id,
            'content_key' => hash('sha256', bin2hex(random_bytes(8))),
            'state' => 'published',
            'finished_at' => now()->subHour(),
        ]);
        $store->put($store->keyFor((string) $build->getKey(), 'html/index.html'), '<!doctype html>');

        $component->delete();
        $this->context->spanAllOrganisations();
        Carbon::setTestNow(now()->addDays(app(Retention::class)->days(RetentionClass::SoftDeletedRows) + 1));
        $this->assertSame(0, Artisan::call('docup:purge', [], new BufferedOutput));

        $this->assertSame([], $store->list($store->prefixFor((string) $build->getKey())), '🛑 a purged component left its pages in the store');
    }

    /** And nothing inside the window is touched, for any of them. */
    public function test_nothing_inside_the_window_is_purged(): void
    {
        $window = app(Retention::class)->days(RetentionClass::SoftDeletedRows);

        foreach (array_keys(Purgeable::MODELS) as $class) {
            $row = $this->makeOne($class);
            $key = (string) $row->getKey();
            $row->delete();

            Carbon::setTestNow(now()->addDays($window - 1));

            $this->assertSame(0, Artisan::call('docup:purge', [], new BufferedOutput));

            $this->assertSame(
                1,
                $this->countTrashed($class, $key),
                $row->getTable().' was purged a day early, which destroys the recovery window the '
                    .'deletion flow promised',
            );

            Carbon::setTestNow();
        }
    }

    /**
     * 🛑 An audit event describes every purged row, written while the row
     * still existed.
     *
     * §8.22.1 retains audit events past the data they describe, which is only
     * possible if the event exists while the subject does. An event written
     * afterwards would have nothing to name.
     */
    public function test_every_purged_row_leaves_an_audit_event(): void
    {
        $window = app(Retention::class)->days(RetentionClass::SoftDeletedRows);

        // Every purgeable model, not one (RM-765, B62-10).
        foreach (array_keys(Purgeable::MODELS) as $class) {
            $row = $this->makeOne($class);
            $id = (string) $row->getKey();
            $row->delete();

            Carbon::setTestNow(now()->addDays($window + 1));
            $this->assertSame(0, Artisan::call('docup:purge', [], new BufferedOutput));
            Carbon::setTestNow();

            /** @var list<object{action: string}> $events */
            $events = DB::select('SELECT `action` FROM `audit_events` WHERE `subject_id` = ? ORDER BY `sequence`', [$id]);

            $this->assertContains(
                Purgeable::actionFor($class),
                array_map(static fn (object $event): string => $event->action, $events),
                '🛑 '.$class.' was purged with no audit event naming it',
            );
        }

        // 🛑 And the chain still verifies: the purge writes events, it does not
        // rewrite them. This is the Phase 35 exit criterion in miniature.
        $this->assertSame(0, Artisan::call('docup:audit:verify', [], new BufferedOutput));
    }

    /** `--dry-run` reports and destroys nothing. */
    public function test_a_dry_run_destroys_nothing(): void
    {
        $window = app(Retention::class)->days(RetentionClass::SoftDeletedRows);

        $team = $this->makeOne(Team::class);
        $key = (string) $team->getKey();
        $team->delete();

        Carbon::setTestNow(now()->addDays($window + 1));

        $output = new BufferedOutput;
        $this->assertSame(0, Artisan::call('docup:purge', ['--dry-run' => true, '--json' => true], $output));

        /** @var array{dry_run: bool, purged: array<string, int>} $report */
        $report = json_decode($output->fetch(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertTrue($report['dry_run']);
        $this->assertSame(1, $report['purged']['teams'], 'a dry run must still say what it would destroy');
        $this->assertSame(1, $this->countTrashed(Team::class, $key));
    }

    /**
     * 🛑 The report names who sweeps every §20.3 class, including the classes
     * nothing sweeps.
     *
     * §8.22.8's "one purge job" is a claim about accountability. A job that
     * swept its own tables and said nothing about the rest would leave an
     * operator with no way to tell a delegated class from an unenforced one.
     */
    public function test_the_report_accounts_for_every_class(): void
    {
        $output = new BufferedOutput;
        $this->assertSame(0, Artisan::call('docup:purge', ['--json' => true, '--dry-run' => true], $output));

        /** @var array{owned: list<string>, delegated: array<string, string>, unswept: list<string>} $report */
        $report = json_decode($output->fetch(), true, 512, JSON_THROW_ON_ERROR);

        $accounted = array_merge(
            $report['owned'],
            array_keys($report['delegated']),
            $report['unswept'],
        );

        sort($accounted);

        $classes = array_map(static fn (RetentionClass $class): string => $class->value, RetentionClass::cases());
        sort($classes);

        $this->assertSame(
            $classes,
            $accounted,
            'a §20.3 class appears in none of owned, delegated or unswept, so nothing says what happens to it',
        );

        $this->assertSame('maintenance-principal', $report['delegated']['audit_events']);
        $this->assertSame([], $report['unswept']);
    }

    /**
     * 🛑 A permanent unsubscribe is never swept.
     *
     * The sweep deletes LAPSED TEMPORARY suppressions only. Sweeping
     * suppressions by age would resume mail to somebody who asked it to stop,
     * which turns a retention policy into a consent violation — the same
     * defect §8.18.4 records, re-made by a different route. A permanent
     * suppression has no `expires_at` and is therefore not a row with a
     * retention period at all.
     */
    public function test_the_sweep_leaves_a_permanent_suppression_alone(): void
    {
        $organisation = $this->organisation();

        $permanent = $this->suppression($organisation, null, 400);
        $lapsed = $this->suppression($organisation, now()->subDays(2), 400);
        $current = $this->suppression($organisation, now()->addDays(30), 400);

        $this->assertSame(0, Artisan::call('docup:purge', [], new BufferedOutput));

        $this->assertSame(
            1,
            NotificationSuppression::query()->whereKey($permanent)->count(),
            '🛑 a permanent unsubscribe was swept, which resumes mail to somebody who asked it to stop',
        );
        $this->assertSame(
            1,
            NotificationSuppression::query()->whereKey($current)->count(),
            'a suppression still in force is not a lapsed one',
        );
        $this->assertSame(
            0,
            NotificationSuppression::query()->whereKey($lapsed)->count(),
            'a temporary suppression that expired two days ago is a row with no purpose left',
        );
    }

    /** A tombstone past its configured window is swept; a fresh one is not. */
    public function test_a_lapsed_domain_tombstone_is_swept(): void
    {
        $organisation = $this->organisation();
        $days = app(Retention::class)->days(RetentionClass::DomainTombstones);

        $lapsed = 'lapsed-'.bin2hex(random_bytes(4)).'.example.test';
        $fresh = 'fresh-'.bin2hex(random_bytes(4)).'.example.test';

        foreach ([[$lapsed, $days + 2], [$fresh, 1]] as [$host, $age]) {
            $tombstone = new DomainTombstone;
            $tombstone->forceFill([
                'id' => Uuid::v7(),
                'organisation_id' => $organisation->id,
                'host' => $host,
                'released_at' => now()->subDays($age),
                'expires_at' => now()->subDays($age)->addDays($days),
            ])->save();
        }

        $this->assertSame(0, Artisan::call('docup:purge', [], new BufferedOutput));

        $this->assertSame(
            0,
            DomainTombstone::query()->where('host', $lapsed)->count(),
            '§20.3 publishes a 90-day period for domain tombstones',
        );
        $this->assertSame(
            1,
            DomainTombstone::query()->where('host', $fresh)->count(),
            'a tombstone still inside its window still reserves the hostname (§8.10.13)',
        );
    }

    /**
     * 🛑 A `build_steps` row past the build-log period is swept.
     *
     * §20.3 gives build logs 90 days with a 7-day floor. While nothing applied
     * it, an installation three years old carried every build step it had
     * ever run — including the step output §8.5.9 redacts, which is
     * only redacted on a best-effort basis and was therefore the longest-lived
     * copy of anything a build printed.
     */
    public function test_a_lapsed_build_step_is_swept(): void
    {
        $days = app(Retention::class)->days(RetentionClass::BuildLogs);

        $organisation = $this->organisation();
        $build = $this->build($organisation);

        $old = Uuid::v7();
        $recent = Uuid::v7();
        $sequence = 0;

        // Distinct stages: `build_steps` is unique on (build, stage, attempt).
        foreach ([[$old, $days + 5, 'fetch'], [$recent, 1, 'build']] as [$id, $age, $stage]) {
            DB::table('build_steps')->insert([
                'id' => $id,
                'organisation_id' => $organisation->id,
                'build_id' => $build,
                'stage' => $stage,
                'sequence' => ++$sequence,
                'state' => 'succeeded',
                'created_at' => now()->subDays($age),
                'updated_at' => now()->subDays($age),
            ]);
        }

        $this->assertSame(0, Artisan::call('docup:purge', [], new BufferedOutput));

        $this->assertSame(0, DB::table('build_steps')->where('id', $old)->count());
        $this->assertSame(1, DB::table('build_steps')->where('id', $recent)->count());

        // 🛑 And the build survives its log. §20.3 expires the log, not the
        // record that the build happened — a build row that vanished with its
        // steps would take the version's history with it.
        $this->assertSame(1, DB::table('builds')->where('id', $build)->count());
    }

    /**
     * One `builds` row for a step to hang from, with the component the
     * foreign key requires.
     *
     * The build itself is NOT swept: §20.3 retains a build's record and
     * expires its log, so a step going while its build stays is the behaviour
     * rather than an accident of the fixture.
     *
     * @return string the build's key
     */
    private function build(Organisation $organisation): string
    {
        $component = $this->makeComponent($organisation);
        $build = Uuid::v7();

        DB::table('builds')->insert([
            'id' => $build,
            'organisation_id' => $organisation->id,
            'component_id' => $component->id,
            'content_key' => bin2hex(random_bytes(16)),
            'state' => 'published',
            'created_at' => now()->subDays(400),
            'updated_at' => now()->subDays(400),
        ]);

        return $build;
    }

    /**
     * One suppression row, aged, with the given expiry.
     *
     * @return string the row's key
     */
    private function suppression(Organisation $organisation, ?Carbon $expires, int $ageDays): string
    {
        $id = Uuid::v7();

        $suppression = new NotificationSuppression;
        $suppression->forceFill([
            'id' => $id,
            'organisation_id' => $organisation->id,
            'address' => bin2hex(random_bytes(5)).'@example.test',
            'reason' => 'unsubscribed',
            'expires_at' => $expires,
            'created_at' => now()->subDays($ageDays),
            'updated_at' => now()->subDays($ageDays),
        ])->save();

        return $id;
    }

    /** The organisation every fixture hangs from. */
    private function organisation(): Organisation
    {
        $organisation = new Organisation;
        $organisation->forceFill([
            'id' => Uuid::v7(),
            'name' => 'Purge',
            'slug' => 'purge-'.bin2hex(random_bytes(5)),
        ])->save();

        $this->context->for($organisation->id);

        return $organisation;
    }

    /**
     * One saved row of the given purgeable model, with whatever parents it
     * needs — written with `forceFill` against the schema rather than through
     * a service, so a fixture cannot be the thing that fails.
     *
     * @param  class-string  $class
     */
    private function makeOne(string $class): Model
    {
        $organisation = $this->organisation();

        if ($class === Organisation::class) {
            $this->context->spanAllOrganisations();

            return $organisation;
        }

        $project = new Project;
        $project->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $organisation->id,
            'slug' => 'p-'.bin2hex(random_bytes(4)),
            'name' => 'Purgeable',
        ])->save();

        $row = match ($class) {
            Project::class => $project,
            Team::class => $this->save(new Team, [
                'organisation_id' => $organisation->id,
                'name' => 'Team '.bin2hex(random_bytes(3)),
                'slug' => 't-'.bin2hex(random_bytes(4)),
            ]),
            Repository::class => $this->repository($organisation),
            ProjectVersion::class => $this->save(new ProjectVersion, [
                'organisation_id' => $organisation->id,
                'project_id' => $project->id,
                'slug' => 'v-'.bin2hex(random_bytes(4)),
                'kind' => 'release',
                'ref_kind' => 'branch',
                'ref_name' => 'main',
            ]),
            Component::class => $this->makeComponent($organisation),
            ComponentSource::class => $this->save(new ComponentSource, [
                'organisation_id' => $organisation->id,
                'component_id' => $this->makeComponent($organisation)->id,
                'repository_id' => $this->repository($organisation)->id,
                'source_path' => 'docs',
            ]),
            default => throw new \LogicException('no fixture for '.$class),
        };

        $this->context->spanAllOrganisations();

        return $row;
    }

    private function repository(Organisation $organisation): Repository
    {
        $url = 'https://github.test/docup/'.bin2hex(random_bytes(4));

        /** @var Repository $repository */
        $repository = $this->save(new Repository, [
            'organisation_id' => $organisation->id,
            'provider' => 'github',
            'provider_host' => 'github.test',
            'clone_url' => $url.'.git',
            'normalised_url' => $url,
            'default_branch' => 'main',
        ]);

        return $repository;
    }

    private function makeComponent(Organisation $organisation): Component
    {
        /** @var Component $component */
        $component = $this->save(new Component, [
            'organisation_id' => $organisation->id,
            'key' => 'c-'.bin2hex(random_bytes(4)),
            'name' => 'Component',
        ]);

        return $component;
    }

    /**
     * Save a model with an explicit UUIDv7 key.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function save(Model $model, array $attributes): Model
    {
        $model->forceFill(['id' => Uuid::v7()] + $attributes)->save();

        return $model;
    }

    /**
     * Rows still present in the model's table, trashed or not.
     *
     * 🛑 Counted against the TABLE rather than through the model, and
     * deliberately: a model query applies the soft-delete scope and the
     * tenancy scope, so a row the purge merely hid would read as absent
     * through Eloquent and present in the database. §8.22.6 is about the row
     * being gone.
     *
     * @param  class-string<Model>  $class
     */
    private function countTrashed(string $class, string $key): int
    {
        return DB::table((new $class)->getTable())->where('id', $key)->count();
    }
}
