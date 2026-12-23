<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Auth\Deletions;
use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Credentials\EnvelopeCipher;
use App\Domains\Domains;
use App\Domains\SharedOrigin;
use App\Models\Certificate;
use App\Models\Domain;
use App\Models\DomainTombstone;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\User;
use App\Support\Uuid;
use App\Tls\CertificateSourceKind;
use App\Tls\CertificateStore;
use App\Tls\Csr;
use App\Tls\IssuedCertificate;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\PendingCommand;
use Tests\TestCase;

/**
 * 🛑 §8.2.8's deletion semantics at the moment of deletion (RM-77 A-13), for
 * a project and for an organisation.
 *
 * > "domains released into quarantine (§8.10.9), certificates revoked,
 * > artifacts garbage-collected, search documents purged, audit events
 * > retained, and the slug reserved against reuse."
 *
 * Only the slug reservation had been implemented, and nothing called it.
 * The test that matters most is the tombstone: before this, a deleted
 * project's hostname stayed mounted until the hard purge and was then freed
 * with no quarantine — the cross-tenant takeover §8.10.9 describes.
 *
 * What this asserts is what happens at deletion: mounts removed, hostnames
 * tombstoned, certificates revoked, search scopes removed, the slug reserved
 * and the audit events written. Artifact collection and the purge of search
 * documents happen later, in the sweeps that own them, and their own tests
 * cover those (RM-763, B53-7).
 */
final class ProjectDeletionTest extends TestCase
{
    use DatabaseTransactions;

    private Organisation $organisation;

    private Project $project;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $context = app(OrganisationContext::class);
        $context->spanAllOrganisations();

        $this->organisation = Organisation::query()->create([
            'name' => 'Deleting Co',
            'slug' => 'del-'.bin2hex(random_bytes(4)),
        ]);

        $context->for($this->organisation->id);

        $this->project = Project::query()->create([
            'slug' => 'gone-'.bin2hex(random_bytes(3)),
            'name' => 'Gone',
            'visibility' => 'public',
        ]);

        $this->admin = $this->member(Role::OrgAdmin);
    }

    protected function tearDown(): void
    {
        app(OrganisationContext::class)->forget();

        parent::tearDown();
    }

    public function test_a_hostname_only_this_project_mounts_is_tombstoned_and_its_certificate_revoked(): void
    {
        $host = 'docs.'.bin2hex(random_bytes(4)).'.example';
        $domain = $this->activeDomain($host);
        app(Domains::class)->mount($domain, $this->project);
        $certificate = $this->certificate($host, $domain);

        $this->search();

        app(Deletions::class)->deleteProject($this->project, $this->admin);

        $this->assertNull(Domain::query()->whereKey($domain->id)->first(), 'the domain row is released');

        $tombstone = DomainTombstone::query()->where('host', $host)->first();
        $this->assertInstanceOf(DomainTombstone::class, $tombstone, '🛑 SPEC 8.10.9: released into quarantine, not freed');
        $this->assertSame($this->organisation->id, $tombstone->organisation_id);

        $this->assertSame('revoked', $certificate->fresh()?->state);
        $this->assertSame(0, DB::table('search_mount_scopes')->where('project_id', $this->project->id)->count());

        $this->assertDatabaseHas('audit_events', ['action' => 'deletion.withdrawn']);
        $this->assertDatabaseHas('audit_events', ['action' => 'project.deleted']);
        $this->assertDatabaseHas('project_slug_reservations', ['slug' => $this->project->slug]);
    }

    /**
     * 🛑 The same withdrawal for an organisation, every project at once
     * (RM-763, B53-7): no test called deleteOrganisation(), so it could have
     * left every hostname mounted and been freed by the purge unquarantined.
     */
    public function test_deleting_an_organisation_withdraws_every_project(): void
    {
        $second = Project::query()->create(['slug' => 'also-'.bin2hex(random_bytes(3)), 'name' => 'Also', 'visibility' => 'public']);

        $hosts = [];
        $certificates = [];

        foreach ([$this->project, $second] as $project) {
            $host = 'org.'.bin2hex(random_bytes(4)).'.example';
            $domain = $this->activeDomain($host);
            app(Domains::class)->mount($domain, $project);
            $certificates[] = $this->certificate($host, $domain);
            $hosts[] = $host;
        }

        $this->search();

        app(Deletions::class)->deleteOrganisation($this->organisation, $this->admin);

        foreach ($hosts as $host) {
            $tombstone = DomainTombstone::query()->where('host', $host)->first();
            $this->assertInstanceOf(DomainTombstone::class, $tombstone, '🛑 SPEC 8.10.9: '.$host.' released into quarantine, not left mounted');
            $this->assertSame($this->organisation->id, $tombstone->organisation_id);
        }

        foreach ($certificates as $certificate) {
            $this->assertSame('revoked', $certificate->fresh()?->state);
        }

        $this->assertSame(0, DB::table('domain_mounts')->whereIn('project_id', [$this->project->id, $second->id])->count());
        $this->assertSame(0, DB::table('search_mount_scopes')->where('project_id', $this->project->id)->count());
        $this->assertSoftDeleted('organisations', ['id' => $this->organisation->id]);
        $this->assertDatabaseHas('audit_events', ['action' => 'organisation.deleted']);
    }

    /** A host still serving another project stays; only this project's mount goes. */
    public function test_a_hostname_another_project_still_mounts_is_kept(): void
    {
        $host = 'shared.'.bin2hex(random_bytes(4)).'.example';
        $domain = $this->activeDomain($host);
        $neighbour = Project::query()->create(['slug' => 'stays-'.bin2hex(random_bytes(3)), 'name' => 'Stays', 'visibility' => 'public']);

        app(Domains::class)->mount($domain, $this->project, 'guide');
        app(Domains::class)->mount($domain, $neighbour, 'api');

        app(Deletions::class)->deleteProject($this->project, $this->admin);

        $this->assertNotNull(Domain::query()->whereKey($domain->id)->first());
        $this->assertNull(DomainTombstone::query()->where('host', $host)->first());
        $this->assertSame(0, DB::table('domain_mounts')->where('project_id', $this->project->id)->count());
        $this->assertSame(1, DB::table('domain_mounts')->where('project_id', $neighbour->id)->count());

        // RM-787 (B04-17): one project left, so the hostname is no longer a shared origin.
        $kept = Domain::query()->whereKey($domain->id)->firstOrFail();
        $this->assertTrue(SharedOrigin::isConsistent($kept));
        $this->assertFalse((bool) DB::table('domains')->where('id', $domain->id)->value('shared_origin'));
    }

    public function test_the_command_deletes_for_a_person_who_may_and_refuses_one_who_may_not(): void
    {
        $viewer = $this->member(Role::OrgMember);
        $reference = $this->organisation->slug.'/'.$this->project->slug;

        $this->command(['project' => $reference, '--as' => $viewer->email, '--force' => true])
            ->expectsOutputToContain('project.delete')
            ->assertFailed()
            ->run();

        $this->assertNotNull(Project::query()->whereKey($this->project->id)->first());

        $this->command(['project' => $reference, '--as' => $this->admin->email, '--force' => true])
            ->assertSuccessful()
            ->run();

        $this->assertNull(Project::query()->whereKey($this->project->id)->first());
        $this->assertNotNull(Project::query()->withTrashed()->whereKey($this->project->id)->first(), 'restorable for the recovery window');
    }

    /**
     * 🛑 An organisation can be deleted, by a holder of `organisation.delete`,
     * with §8.2.8's consequences: its hostnames quarantined, the deletion
     * audited, and the organisation restorable. Nothing called the method,
     * so an operator removing a tenant was left with SQL (RM-787, B04-13).
     */
    public function test_an_organisation_is_deleted_by_a_holder_of_the_capability(): void
    {
        $host = 'tenant.'.bin2hex(random_bytes(4)).'.example';
        app(Domains::class)->mount($this->activeDomain($host), $this->project, 'guide');
        $viewer = $this->member(Role::OrgMember);

        $refused = $this->artisan('docup:organisations:delete', ['organisation' => $this->organisation->slug, '--as' => $viewer->email, '--force' => true]);
        $this->assertInstanceOf(PendingCommand::class, $refused);
        $refused->expectsOutputToContain('organisation.delete')->assertFailed()->run();
        $this->assertNotNull(Organisation::query()->whereKey($this->organisation->id)->first());

        $deleted = $this->artisan('docup:organisations:delete', ['organisation' => $this->organisation->slug, '--as' => $this->admin->email, '--force' => true]);
        $this->assertInstanceOf(PendingCommand::class, $deleted);
        $deleted->assertSuccessful()->run();

        $this->assertNull(Organisation::query()->whereKey($this->organisation->id)->first());
        $this->assertNotNull(Organisation::query()->withTrashed()->whereKey($this->organisation->id)->first(), 'restorable for the recovery window');
        $this->assertNotNull(DomainTombstone::query()->where('host', $host)->first(), 'the hostname is quarantined, not freed');
        $this->assertTrue(DB::table('audit_events')->where('action', 'organisation.deleted')->where('subject_id', $this->organisation->id)->exists());
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    private function command(array $parameters): PendingCommand
    {
        $pending = $this->artisan('docup:projects:delete', $parameters);
        $this->assertInstanceOf(PendingCommand::class, $pending);

        return $pending;
    }

    private function activeDomain(string $host): Domain
    {
        $domain = new Domain;
        $domain->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'host' => $host,
            'kind' => 'custom',
            'state' => 'active',
            'verified_at' => Carbon::now(),
        ])->save();

        return $domain;
    }

    private function certificate(string $host, Domain $domain): Certificate
    {
        [$chain, $key] = Csr::selfSigned($host, Csr::key(), 30);

        return (new CertificateStore(app(EnvelopeCipher::class)))
            ->store($host, IssuedCertificate::fromPem($chain, $key), CertificateSourceKind::Uploaded, $domain);
    }

    /** A search scope row for the project, as an indexing pass writes one. */
    private function search(): void
    {
        $version = new ProjectVersion;
        $version->forceFill([
            'organisation_id' => $this->organisation->id,
            'project_id' => $this->project->id,
            'slug' => 'latest',
            'kind' => 'channel',
            'language' => 'en',
            'visibility' => 'public',
        ])->save();

        DB::table('search_mount_scopes')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'project_id' => $this->project->id,
            'project_version_id' => $version->id,
            'build_id' => Uuid::v7(),
            'build_generation' => 1,
            'generation' => 1,
            'scope' => 'public',
            'min_access' => 'public',
            'language' => 'en',
            'channel' => 'latest',
            'created_at' => now(),
        ]);

        $this->assertSame(1, DB::table('search_mount_scopes')->where('project_id', $this->project->id)->count());
    }

    private function member(Role $role): User
    {
        $user = User::factory()->create();

        DB::table('role_assignments')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'subject_type' => 'user',
            'subject_id' => $user->id,
            'role' => $role->value,
            'scope_type' => 'organisation',
            'scope_id' => $this->organisation->id,
            'source' => 'manual',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $user;
    }
}
