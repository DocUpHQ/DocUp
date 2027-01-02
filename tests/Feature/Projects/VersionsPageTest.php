<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Projects;

use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Auth\SessionStamps;
use App\Automation\BuildSchedules;
use App\Models\BuildSchedule;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\User;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * RM-319 (§17 P48, D2): a project's versions in the dashboard.
 *
 * Every operation here already existed in the API. These hold the page to
 * the API's behaviour: the same service behind each button, the same
 * capability on each route (§12.2), 404 and never 403 for somebody without
 * it (§8.2.2), and §8.13.5's two re-authentication windows.
 */
final class VersionsPageTest extends TestCase
{
    use DatabaseTransactions;

    private Organisation $organisation;

    private Project $project;

    private ProjectVersion $latest;

    private ProjectVersion $older;

    protected function setUp(): void
    {
        parent::setUp();

        // Deleting a version discards its artifacts (§8.8.9).
        Storage::fake('artifacts');

        $context = app(OrganisationContext::class);
        $context->spanAllOrganisations();

        $this->organisation = Organisation::query()->create([
            'name' => 'Versions Co',
            'slug' => 'versions-'.bin2hex(random_bytes(4)),
        ]);

        $context->for($this->organisation->id);
        $this->project = Project::query()->create(['slug' => 'guide', 'name' => 'Guide', 'visibility' => 'members']);
        $this->latest = $this->version($this->project, 'latest', 'channel');
        $this->older = $this->version($this->project, 'v1', 'release');
        $this->project->forceFill(['default_version_id' => $this->latest->id])->save();
        $context->forget();
    }

    /** The list names every version, which is the default, and what this person may do. */
    public function test_an_administrator_is_shown_every_version_and_offered_every_action(): void
    {
        $this->actingAs($this->personWith(Role::OrgAdmin, null));

        $this->get($this->url())->assertOk()->assertInertia(
            fn (AssertableInertia $inertia): AssertableInertia => $inertia
                ->component('Projects/Versions')
                ->where('organisation.slug', $this->organisation->slug)
                ->where('project.slug', 'guide')
                ->has('versions', 2)
                ->where('may', ['update' => true, 'publish' => true, 'visibility' => true, 'rollback' => true])
                ->where('levels', ['public', 'authenticated', 'members', 'restricted'])
                ->where('upload_limit_megabytes', static fn (mixed $megabytes): bool => is_int($megabytes) && $megabytes > 0)
                ->where('t.title', __('dashboard.versions.title'))
                ->where('t.level_names.public', __('dashboard.project.level_names.public'))
                ->where('t.level_help.public', __('dashboard.project_create.level_help.public')),
        );

        $rows = array_column($this->rows(), null, 'slug');

        $slugs = array_keys($rows);
        sort($slugs);

        $this->assertSame(['latest', 'v1'], $slugs);
        $this->assertTrue($rows['latest']['is_default']);
        $this->assertFalse($rows['v1']['is_default']);
        $this->assertSame('channel', $rows['latest']['kind']);
        $this->assertSame('release', $rows['v1']['kind']);
        $this->assertSame('members', $rows['v1']['visibility']);
        $this->assertSame($this->older->uuid, $rows['v1']['uuid']);
        $this->assertNull($rows['v1']['url'], 'nothing is published, so there is nothing to read');
    }

    /**
     * 🛑 The held changes and the buildable versions are read for the whole
     * list: the same queries for 2 versions as for 30. Row by row, 300
     * versions cost about 900 queries (RM-806, B21-14).
     */
    public function test_the_list_costs_the_same_queries_for_2_versions_and_30(): void
    {
        config(['builds.enabled' => true]);
        $this->actingAs($this->personWith(Role::OrgAdmin, null));

        $count = function (): int {
            $queries = 0;
            DB::listen(static function ($query) use (&$queries): void {
                foreach (['`drift_events`', '`component_mounts`', '`component_sources`'] as $table) {
                    if (str_contains((string) $query->sql, $table)) {
                        $queries++;
                    }
                }
            });
            $this->get($this->url())->assertOk();

            return $queries;
        };

        $few = $count();
        $this->assertGreaterThan(0, $few, 'the page asked nothing, so this proves nothing');

        app(OrganisationContext::class)->for($this->organisation->id);

        for ($i = 0; $i < 28; $i++) {
            $this->version($this->project, 'v2.'.$i, 'release');
        }

        app(OrganisationContext::class)->forget();

        $this->assertSame($few, $count());
    }

    /**
     * 🛑 §8.2.2, §12.2: somebody who may only read the project is shown the
     * list, offered nothing, and answered 404 by every route that changes it.
     */
    public function test_a_reader_is_offered_nothing_and_every_change_is_refused(): void
    {
        $this->actingAs($this->personWith(Role::ProjectReader, $this->project));

        $this->get($this->url())->assertOk()->assertInertia(
            fn (AssertableInertia $inertia): AssertableInertia => $inertia
                ->where('may', ['update' => false, 'publish' => false, 'visibility' => false, 'rollback' => false]),
        );

        $version = '/'.$this->older->uuid;

        $this->post($this->url(), ['slug' => 'v2', 'kind' => 'release', 'language' => 'en'])->assertNotFound();
        $this->patch($this->url($version), ['slug' => 'renamed'])->assertNotFound();
        $this->put($this->url($version.'/default'))->assertNotFound();
        $this->put($this->url($version.'/visibility'), ['visibility' => 'public'])->assertNotFound();
        $this->delete($this->url($version))->assertNotFound();
        $this->post($this->url($version.'/uploads'))->assertNotFound();

        $this->assertSame(['latest', 'v1'], $this->slugs());
        $this->assertSame('members', $this->older->refresh()->visibility->value);
        $this->assertSame($this->latest->id, $this->project->refresh()->default_version_id);
    }

    /** 🛑 §8.2.2: the page does not exist for somebody who may not view the project. */
    public function test_somebody_who_may_not_view_the_project_gets_404(): void
    {
        $other = $this->inContext(fn (): Project => Project::query()->create([
            'slug' => 'sealed', 'name' => 'Sealed', 'visibility' => 'restricted',
        ]));

        $this->actingAs($this->personWith(Role::ProjectReader, $other));

        $this->get($this->url())->assertNotFound();
    }

    /** Adding a version creates it switched on, and says so. */
    public function test_adding_a_version_creates_it(): void
    {
        $this->actingAs($this->personWith(Role::ProjectMaintainer, $this->project));

        $this->from($this->url())
            ->post($this->url(), ['slug' => 'v2', 'kind' => 'release', 'language' => 'en'])
            ->assertRedirect($this->url())
            ->assertSessionHas('status', __('dashboard.versions.created', ['version' => 'v2']));

        $row = DB::table('project_versions')->where('project_id', $this->project->id)->where('slug', 'v2')->first();

        $this->assertNotNull($row);
        $this->assertSame('release', $row->kind);
        $this->assertSame('en', $row->language);
        $this->assertSame(1, (int) $row->active);
    }

    /** A name DocUp will not take comes back on the field, in words, and nothing is created. */
    public function test_a_refused_name_comes_back_in_words_and_creates_nothing(): void
    {
        $this->actingAs($this->personWith(Role::ProjectMaintainer, $this->project));

        $this->post($this->url(), ['slug' => 'Release 2.0', 'kind' => 'release', 'language' => 'en'])
            ->assertSessionHasErrors(['slug']);

        // A name already taken, in the same language.
        $this->post($this->url(), ['slug' => 'v1', 'kind' => 'release', 'language' => 'en'])
            ->assertSessionHasErrors(['slug']);

        // And the form's own rules: a kind nobody may create by hand.
        $this->post($this->url(), ['slug' => 'pr-7', 'kind' => 'preview', 'language' => 'en'])
            ->assertSessionHasErrors(['kind']);

        $this->assertSame(['latest', 'v1'], $this->slugs());
    }

    /** Renaming changes the name and nothing else. */
    public function test_renaming_a_version(): void
    {
        $this->actingAs($this->personWith(Role::ProjectMaintainer, $this->project));

        $this->from($this->url())
            ->patch($this->url('/'.$this->older->uuid), ['slug' => 'v1.0'])
            ->assertRedirect($this->url())
            ->assertSessionHas('status', __('dashboard.versions.saved'));

        $this->assertSame(['latest', 'v1.0'], $this->slugs());
        $this->assertTrue($this->older->refresh()->active);
    }

    /** A rename DocUp refuses comes back on the field and changes nothing. */
    public function test_a_refused_rename_changes_nothing(): void
    {
        $this->actingAs($this->personWith(Role::ProjectMaintainer, $this->project));

        $this->patch($this->url('/'.$this->older->uuid), ['slug' => 'latest'])
            ->assertSessionHasErrors(['slug']);

        $this->assertSame(['latest', 'v1'], $this->slugs());
    }

    /** Switching off and hiding are each their own request, and each is stored. */
    public function test_switching_a_version_off_and_hiding_it(): void
    {
        $this->actingAs($this->personWith(Role::ProjectMaintainer, $this->project));

        $this->patch($this->url('/'.$this->older->uuid), ['active' => false])->assertSessionHasNoErrors();
        $this->assertFalse($this->older->refresh()->active);
        $this->assertTrue($this->older->listed, 'switching off must not hide');

        $this->patch($this->url('/'.$this->older->uuid), ['active' => true])->assertSessionHasNoErrors();
        $this->patch($this->url('/'.$this->older->uuid), ['listed' => false])->assertSessionHasNoErrors();

        $this->assertTrue($this->older->refresh()->active);
        $this->assertFalse($this->older->listed);
    }

    /** Making a version the default moves the project's stored pointer (§8.6.14). */
    public function test_making_a_version_the_default(): void
    {
        $this->actingAs($this->personWith(Role::ProjectMaintainer, $this->project));

        $this->from($this->url())
            ->put($this->url('/'.$this->older->uuid.'/default'))
            ->assertRedirect($this->url())
            ->assertSessionHas('status', __('dashboard.versions.default_set', ['version' => 'v1']));

        $this->assertSame($this->older->id, $this->project->refresh()->default_version_id);
    }

    /** A version that is switched off cannot be the default, and the page is told why. */
    public function test_a_version_switched_off_cannot_be_made_the_default(): void
    {
        $this->actingAs($this->personWith(Role::ProjectMaintainer, $this->project));

        $this->patch($this->url('/'.$this->older->uuid), ['active' => false])->assertSessionHasNoErrors();

        $this->put($this->url('/'.$this->older->uuid.'/default'))->assertSessionHasErrors(['default']);

        $this->assertSame($this->latest->id, $this->project->refresh()->default_version_id);
    }

    /**
     * 🛑 §12.2: who can read a version is `project.visibility.update`, which a
     * maintainer does not hold. The page does not offer it and the route
     * answers 404; an administrator of the project may.
     */
    public function test_who_can_read_a_version_is_its_own_capability(): void
    {
        $this->actingAs($this->personWith(Role::ProjectMaintainer, $this->project));

        $this->get($this->url())->assertInertia(
            fn (AssertableInertia $inertia): AssertableInertia => $inertia
                ->where('may', ['update' => true, 'publish' => true, 'visibility' => false, 'rollback' => true]),
        );

        $this->put($this->url('/'.$this->older->uuid.'/visibility'), ['visibility' => 'public'])->assertNotFound();
        $this->assertSame('members', $this->older->refresh()->visibility->value);

        $this->actingAs($this->personWith(Role::ProjectAdmin, $this->project));

        $this->from($this->url())
            ->put($this->url('/'.$this->older->uuid.'/visibility'), ['visibility' => 'public'])
            ->assertRedirect($this->url())
            ->assertSessionHas('status', __('dashboard.versions.visibility_set', ['version' => 'v1']));

        $this->assertSame('public', $this->older->refresh()->visibility->value);

        $this->put($this->url('/'.$this->older->uuid.'/visibility'), ['visibility' => 'everyone'])
            ->assertSessionHasErrors(['visibility']);
    }

    /**
     * 🛑 §8.13.5: a change needs a password typed in the last fifteen minutes,
     * and who can read needs one typed in the last five. Ten minutes ago is
     * recent enough for a rename and not for making a version public.
     */
    public function test_the_two_step_up_windows(): void
    {
        $admin = $this->personWith(Role::ProjectAdmin, $this->project);
        $tenMinutesAgo = [...SessionStamps::fresh(), SessionStamps::CONFIRMED_AT => now()->subMinutes(10)->getTimestamp()];
        $anHourAgo = [...SessionStamps::fresh(), SessionStamps::CONFIRMED_AT => now()->subHour()->getTimestamp()];

        $this->actingAs($admin)->withSession($anHourAgo)
            ->patch($this->url('/'.$this->older->uuid), ['slug' => 'v1-too-late'])
            ->assertRedirect();
        $this->assertSame(['latest', 'v1'], $this->slugs(), 'a rename an hour after the password');

        $this->actingAs($admin)->withSession($tenMinutesAgo)
            ->put($this->url('/'.$this->older->uuid.'/visibility'), ['visibility' => 'public'])
            ->assertRedirect();
        $this->assertSame('members', $this->older->refresh()->visibility->value, 'made public ten minutes after the password');

        $this->actingAs($admin)->withSession($tenMinutesAgo)
            ->patch($this->url('/'.$this->older->uuid), ['slug' => 'v1-in-time'])
            ->assertSessionHasNoErrors();
        $this->assertSame(['latest', 'v1-in-time'], $this->slugs());
    }

    /** Deleting removes the version and says which. */
    public function test_deleting_a_version(): void
    {
        $this->actingAs($this->personWith(Role::ProjectMaintainer, $this->project));

        $this->from($this->url())
            ->delete($this->url('/'.$this->older->uuid))
            ->assertRedirect($this->url())
            ->assertSessionHas('status', __('dashboard.versions.deleted', ['version' => 'v1']));

        $this->assertSame(['latest'], $this->slugs());
    }

    /**
     * 🛑 §8.2.2: a version is found only inside the project in the address.
     * Another project's version, named under this one, does not exist; nor
     * does anything that is not a version's identifier.
     */
    public function test_a_version_is_found_only_inside_its_own_project(): void
    {
        $elsewhere = $this->inContext(function (): ProjectVersion {
            $project = Project::query()->create(['slug' => 'other', 'name' => 'Other', 'visibility' => 'members']);

            return $this->version($project, 'theirs', 'release');
        });

        $this->actingAs($this->personWith(Role::OrgAdmin, null));

        foreach ([$elsewhere->uuid, 'not-a-version', 'latest'] as $reference) {
            $this->patch($this->url('/'.$reference), ['slug' => 'taken'])->assertNotFound();
            $this->put($this->url('/'.$reference.'/default'))->assertNotFound();
            $this->put($this->url('/'.$reference.'/visibility'), ['visibility' => 'public'])->assertNotFound();
            $this->delete($this->url('/'.$reference))->assertNotFound();
            $this->post($this->url('/'.$reference.'/uploads'))->assertNotFound();
        }

        $this->assertSame('theirs', $elsewhere->refresh()->slug);
        $this->assertSame('members', $elsewhere->visibility->value);
    }

    /**
     * RM-418: §8.5.3's schedule, added, listed with its next build in its
     * own zone, and removed from the page, each audited by the API's service.
     */
    public function test_a_schedule_is_added_listed_and_removed(): void
    {
        $this->actingAs($this->personWith(Role::ProjectMaintainer, $this->project));

        $this->from($this->url())
            ->post($this->schedulesUrl(), ['version' => $this->older->uuid, 'cron_expression' => ' 0 2 * * * ', 'timezone' => 'Europe/London'])
            ->assertRedirect($this->url())
            ->assertSessionHas('status', __('dashboard.versions.schedule_added'));

        $schedule = BuildSchedule::query()->withoutGlobalScopes()->where('project_id', $this->project->id)->sole();
        $this->assertSame($this->older->id, $schedule->project_version_id);
        $this->assertSame(['0 2 * * *', 'Europe/London'], [$schedule->cron_expression, $schedule->timezone], 'trimmed, as typed');
        $this->assertNotNull($schedule->next_run_at);

        $this->get($this->url())->assertOk()->assertInertia(
            fn (AssertableInertia $inertia): AssertableInertia => $inertia
                ->where('schedules.0.uuid', $schedule->uuid)
                ->where('schedules.0.version', 'v1')
                ->where('schedules.0.cron_expression', '0 2 * * *')
                ->where('schedules.0.next_run', static fn (string $next): bool => preg_match('/^\d{4}-\d{2}-\d{2} 02:00 (GMT|BST)$/', $next) === 1),
        );

        $this->from($this->url())->delete($this->schedulesUrl('/'.$schedule->uuid))
            ->assertRedirect($this->url())
            ->assertSessionHas('status', __('dashboard.versions.schedule_removed'));

        $this->assertSame(0, BuildSchedule::query()->withoutGlobalScopes()->where('project_id', $this->project->id)->count());
        $this->assertSame(
            ['schedule.created', 'schedule.deleted'],
            DB::table('audit_events')->where('subject_id', $schedule->id)->orderBy('id')->pluck('action')->all(),
        );
    }

    /** No version chosen is the default version, whichever that is when it fires. */
    public function test_a_schedule_without_a_version_follows_the_default(): void
    {
        $this->actingAs($this->personWith(Role::ProjectMaintainer, $this->project));

        $this->post($this->schedulesUrl(), ['version' => '', 'cron_expression' => '0 2 * * *', 'timezone' => 'UTC'])->assertRedirect();

        $this->assertNull(BuildSchedule::query()->withoutGlobalScopes()->where('project_id', $this->project->id)->sole()->project_version_id);
        $this->get($this->url())->assertInertia(fn (AssertableInertia $inertia): AssertableInertia => $inertia->where('schedules.0.version', null));
    }

    /** An expression or a zone DocUp cannot use comes back on its own field, in words, and nothing is added. */
    public function test_a_refused_schedule_comes_back_on_its_field(): void
    {
        $this->actingAs($this->personWith(Role::ProjectMaintainer, $this->project));

        $this->post($this->schedulesUrl(), ['cron_expression' => 'every night', 'timezone' => 'UTC'])
            ->assertSessionHasErrors(['cron_expression' => __('dashboard.versions.schedule_cron_refused')]);
        $this->post($this->schedulesUrl(), ['cron_expression' => '0 2 * * *', 'timezone' => 'Mars/Olympus'])
            ->assertSessionHasErrors(['timezone' => __('dashboard.versions.schedule_timezone_refused')]);

        $this->assertSame(0, BuildSchedule::query()->withoutGlobalScopes()->where('project_id', $this->project->id)->count());
    }

    /** 🛑 §8.2.2: a reader may not add or remove one, and another project's schedule or version is not found. */
    public function test_schedules_are_the_project_administrators_and_this_projects(): void
    {
        $mine = $this->inContext(fn (): BuildSchedule => app(BuildSchedules::class)->create($this->project, null, '0 2 * * *'));
        [$theirs, $theirVersion] = $this->inContext(function (): array {
            $project = Project::query()->create(['slug' => 'other', 'name' => 'Other', 'visibility' => 'members']);

            return [app(BuildSchedules::class)->create($project, null, '0 3 * * *'), $this->version($project, 'theirs', 'release')];
        });

        $this->actingAs($this->personWith(Role::ProjectReader, $this->project));
        $this->post($this->schedulesUrl(), ['cron_expression' => '0 2 * * *', 'timezone' => 'UTC'])->assertNotFound();
        $this->delete($this->schedulesUrl('/'.$mine->uuid))->assertNotFound();

        $this->actingAs($this->personWith(Role::OrgAdmin, null));
        $this->delete($this->schedulesUrl('/'.$theirs->uuid))->assertNotFound();
        $this->delete($this->schedulesUrl('/not-a-schedule'))->assertNotFound();
        $this->post($this->schedulesUrl(), ['version' => $theirVersion->uuid, 'cron_expression' => '0 2 * * *', 'timezone' => 'UTC'])->assertNotFound();

        $this->assertSame(2, BuildSchedule::query()->withoutGlobalScopes()->whereKey([$mine->id, $theirs->id])->count());
    }

    private function schedulesUrl(string $path = ''): string
    {
        return '/o/'.$this->organisation->slug.'/projects/guide/schedules'.$path;
    }

    private function url(string $path = ''): string
    {
        return '/o/'.$this->organisation->slug.'/projects/guide/versions'.$path;
    }

    /** @return list<array<string, mixed>> the page's `versions` */
    private function rows(): array
    {
        $rows = [];

        $this->get($this->url())->assertOk()->assertInertia(
            static function (AssertableInertia $inertia) use (&$rows): void {
                /** @var list<array<string, mixed>> $rows */
                $rows = $inertia->toArray()['props']['versions'];
            },
        );

        return $rows;
    }

    /** @return list<string> the names of the project's versions that still exist, in order */
    private function slugs(): array
    {
        return array_values(DB::table('project_versions')
            ->where('project_id', $this->project->id)
            // A deleted version's row is kept and marked (§8.6.15's audit trail).
            ->whereNull('deleted_at')
            ->orderBy('slug')
            ->pluck('slug')
            ->map(static fn (mixed $slug): string => (string) $slug)
            ->all());
    }

    /**
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    private function inContext(callable $work): mixed
    {
        $context = app(OrganisationContext::class);
        $context->for($this->organisation->id);

        try {
            return $work();
        } finally {
            $context->forget();
        }
    }

    private function version(Project $project, string $slug, string $kind): ProjectVersion
    {
        $version = new ProjectVersion;
        $version->forceFill([
            'organisation_id' => $this->organisation->id,
            'project_id' => $project->id,
            'slug' => $slug,
            'kind' => $kind,
            'language' => 'en',
            'visibility' => 'members',
        ])->save();

        return $version;
    }

    /** A role on the organisation when no project is given, on that project otherwise. */
    private function personWith(Role $role, ?Project $project): User
    {
        $user = User::factory()->create();

        DB::table('role_assignments')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'subject_type' => 'user',
            'subject_id' => $user->id,
            'role' => $role->value,
            'scope_type' => $project === null ? 'organisation' : 'project',
            'scope_id' => $project === null ? $this->organisation->id : $project->id,
            'source' => 'manual',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $user;
    }
}
