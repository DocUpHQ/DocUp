<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Projects;

use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Auth\SessionStamps;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\User;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\ViewErrorBag;
use Inertia\Testing\AssertableInertia;
use Tests\Support\ArchiveWriter;
use Tests\TestCase;

/**
 * RM-319 (§17 P48, D2): uploading a built site from the dashboard (§8.19.6).
 *
 * `DashboardWalkTest` uploads a site and reads it. These hold the edges: the
 * capability is `project.version.publish` and not `project.update` (§12.2),
 * an archive the ingestor refuses is refused on the field with the
 * identifier the API answers with (§8.7), and nothing is stored when it is.
 */
final class VersionUploadPageTest extends TestCase
{
    use DatabaseTransactions;

    private Organisation $organisation;

    private Project $project;

    private ProjectVersion $version;

    private string $fixtures;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('artifacts');
        Cache::flush();

        $this->fixtures = sys_get_temp_dir().'/docup-upload-page-'.getmypid();

        if (! is_dir($this->fixtures)) {
            mkdir($this->fixtures, 0o755, true);
        }

        $context = app(OrganisationContext::class);
        $context->spanAllOrganisations();

        $this->organisation = Organisation::query()->create([
            'name' => 'Upload Co',
            'slug' => 'upload-'.bin2hex(random_bytes(4)),
        ]);

        $context->for($this->organisation->id);
        $this->project = Project::query()->create(['slug' => 'guide', 'name' => 'Guide', 'visibility' => 'members']);

        $this->version = new ProjectVersion;
        $this->version->forceFill([
            'organisation_id' => $this->organisation->id,
            'project_id' => $this->project->id,
            'slug' => 'latest',
            'kind' => 'channel',
            'language' => 'en',
            'visibility' => 'members',
        ])->save();

        $context->forget();
    }

    protected function tearDown(): void
    {
        if (is_dir($this->fixtures)) {
            foreach ((array) glob($this->fixtures.'/*') as $file) {
                if (is_string($file)) {
                    @unlink($file);
                }
            }

            @rmdir($this->fixtures);
        }

        parent::tearDown();
    }

    /**
     * 🛑 §12.2: a writer may publish to a version and may not reconfigure the
     * project. The page offers them the upload and nothing else, and the
     * upload works.
     */
    public function test_a_writer_may_upload_and_nothing_else(): void
    {
        $this->actingAs($this->personWith(Role::ProjectWriter));

        $this->get($this->url())->assertOk()->assertInertia(
            fn (AssertableInertia $inertia): AssertableInertia => $inertia
                ->where('may', ['update' => false, 'publish' => true, 'visibility' => false, 'rollback' => false]),
        );

        $this->from($this->url())
            ->post($this->url('/'.$this->version->uuid.'/uploads'), ['archive' => $this->archive(['html/index.html' => '<!doctype html><p>hello</p>'])])
            ->assertRedirect($this->url())
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', __('dashboard.versions.upload_published', ['version' => 'latest']));

        $this->assertTrue($this->version->refresh()->published);
        $this->assertSame(1, $this->builds());

        $this->patch($this->url('/'.$this->version->uuid), ['slug' => 'renamed'])->assertNotFound();
        $this->assertSame('latest', $this->version->refresh()->slug);
    }

    /**
     * An archive the ingestor refuses is refused on the field, naming the
     * rule it broke, and nothing is published (§8.7).
     */
    public function test_a_refused_archive_is_said_on_the_field_and_publishes_nothing(): void
    {
        $this->actingAs($this->personWith(Role::ProjectWriter));

        // No `html/index.html`: the one file an artifact must have.
        $response = $this->post(
            $this->url('/'.$this->version->uuid.'/uploads'),
            ['archive' => $this->archive(['html/guide.html' => '<!doctype html><p>guide</p>'])],
        );

        $response->assertSessionHasErrors(['archive']);

        $errors = session('errors');
        $message = $errors instanceof ViewErrorBag ? (string) $errors->first('archive') : '';

        $this->assertStringContainsString('contract.', $message, 'the refusal must carry the identifier the API answers with');
        $this->assertFalse($this->version->refresh()->published);
    }

    /** The form's own rule: there must be a file. */
    public function test_an_upload_needs_a_file(): void
    {
        $this->actingAs($this->personWith(Role::ProjectWriter));

        $this->post($this->url('/'.$this->version->uuid.'/uploads'), [])->assertSessionHasErrors(['archive']);
        $this->post($this->url('/'.$this->version->uuid.'/uploads'), ['archive' => 'not a file'])->assertSessionHasErrors(['archive']);

        $this->assertSame(0, $this->builds());
    }

    /** 🛑 §8.13.5: an upload outside the step-up window is sent to confirm, and publishes nothing. */
    public function test_an_upload_needs_a_recent_password(): void
    {
        $this->actingAs($this->personWith(Role::ProjectWriter))
            ->withSession([...SessionStamps::fresh(), SessionStamps::CONFIRMED_AT => now()->subHour()->getTimestamp()])
            ->post($this->url('/'.$this->version->uuid.'/uploads'), ['archive' => $this->archive(['html/index.html' => '<!doctype html>'])])
            ->assertRedirect();

        $this->assertFalse($this->version->refresh()->published);
        $this->assertSame(0, $this->builds());
    }

    private function url(string $path = ''): string
    {
        return '/o/'.$this->organisation->slug.'/projects/guide/versions'.$path;
    }

    private function builds(): int
    {
        return DB::table('builds')->where('project_version_id', $this->version->id)->count();
    }

    /** @param  array<string, string>  $files */
    private function archive(array $files): UploadedFile
    {
        $writer = new ArchiveWriter;

        foreach ($files as $name => $contents) {
            $writer->add($name, $contents);
        }

        $path = $writer->toTarGz($this->fixtures.'/'.bin2hex(random_bytes(4)).'.tar.gz');

        return new UploadedFile($path, basename($path), 'application/gzip', test: true);
    }

    /** A person with one role on the project. */
    private function personWith(Role $role): User
    {
        $user = User::factory()->create();

        DB::table('role_assignments')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'subject_type' => 'user',
            'subject_id' => $user->id,
            'role' => $role->value,
            'scope_type' => 'project',
            'scope_id' => $this->project->id,
            'source' => 'manual',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $user;
    }
}
