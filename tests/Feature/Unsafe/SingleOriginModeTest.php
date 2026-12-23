<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Unsafe;

use App\Access\AccessReason;
use App\Access\AccessRequest;
use App\Access\ComponentCeiling;
use App\Access\EffectiveAccess;
use App\Access\ReaderContext;
use App\Access\ReaderPolicy;
use App\Auth\AccessLevel;
use App\Auth\OrganisationContext;
use App\Auth\Providers\BindingRefused;
use App\Auth\Providers\BindingRejection;
use App\Auth\Providers\ReaderCredentials;
use App\Branding\CascadeLevel;
use App\Branding\ResolvedTheme;
use App\Branding\ThemeDelivery;
use App\Branding\ThemeRevisions;
use App\Branding\ThemeTarget;
use App\Collections\CollectionRefused;
use App\Collections\Collections;
use App\Domains\DomainRefused;
use App\Domains\DomainRejection;
use App\Domains\Domains;
use App\Models\Domain;
use App\Models\Organisation;
use App\Models\Project;
use App\Projects\ProjectRefused;
use App\Projects\ProjectRejection;
use App\Projects\Projects;
use App\Support\Uuid;
use App\Unsafe\UnsafeMode;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AbuseCorpus;
use Tests\TestCase;

/**
 * 🛑 §8.1.5's single-origin mode does what it says (A-01).
 *
 * > "…in that mode MUST mechanically force every project public, disable
 * > private-document sharing, disable tenant custom CSS, disable shared-origin
 * > domain mounts, display a persistent dashboard banner, and write an audited
 * > acknowledgement."
 *
 * A flag read only by the banner, the acknowledgement and the doctor is a
 * banner telling the operator every project is public while nothing makes it
 * so. One test per mechanical effect. The request, project and theme tests
 * run the flag off as their control; the share-link, mount and collection
 * refusals have none, and this note once said they did (RM-768, B66-5).
 * The banner and the acknowledgement are {@see UnsafeModesTest}'s. Tenant
 * JavaScript needs no test here: §8.14.8 refuses it below installation scope
 * in every mode.
 */
final class SingleOriginModeTest extends TestCase
{
    use DatabaseTransactions;

    private OrganisationContext $context;

    private Organisation $organisation;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('theme-assets');

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $this->organisation = Organisation::query()->create([
            'name' => 'One Origin Co',
            'slug' => 'one-origin-'.bin2hex(random_bytes(4)),
        ]);

        $this->context->for($this->organisation->id);
    }

    protected function tearDown(): void
    {
        $this->context->forget();

        parent::tearDown();
    }

    /**
     * 🛑 `authz-008`: "force every project public" on the read side. A member
     * of a `members` project is decided as the public is, so their session
     * reads nothing the public cannot.
     */
    public function test_every_request_is_decided_as_the_publics(): void
    {
        $member = ReaderContext::member('a member of the project');

        $this->singleOrigin(false);
        $this->assertTrue(
            EffectiveAccess::decide($this->request(AccessLevel::Members, $member))->allowed,
            'the control: without the flag a member reads their project',
        );

        $this->singleOrigin(true);
        $refused = EffectiveAccess::decide($this->request(AccessLevel::Members, $member));

        $this->assertFalse($refused->allowed, '🛑 §8.1.5: a member read a private project on a single origin');
        $this->assertSame(AbuseCorpus::expect('authz-008'), $refused->reason->value);
        $this->assertSame(AccessReason::SingleOrigin, $refused->reason);
        $this->assertSame(404, $refused->status, 'never a challenge: signing in cannot help');

        // What the public may read is still served, to the member as to anyone.
        $this->assertTrue(EffectiveAccess::decide($this->request(AccessLevel::Public, $member))->allowed);
        $this->assertTrue(EffectiveAccess::decide($this->request(AccessLevel::Public, ReaderContext::anonymous()))->allowed);
    }

    /** "Force every project public" on the write side: created public, never made private. */
    public function test_a_project_is_created_public_and_cannot_be_made_private(): void
    {
        $projects = app(Projects::class);

        $this->singleOrigin(false);
        $control = $projects->create((string) $this->organisation->id, 'kept-'.bin2hex(random_bytes(3)), 'Kept');
        $this->assertSame(AccessLevel::Members, $control->visibility, 'the control: `members` is the default');

        $this->singleOrigin(true);
        $project = $projects->create(
            (string) $this->organisation->id,
            'forced-'.bin2hex(random_bytes(3)),
            'Forced',
            visibility: AccessLevel::Members,
        );

        $this->assertSame(AccessLevel::Public, $project->visibility, '🛑 §8.1.5: a project was created private');

        foreach ([AccessLevel::Authenticated, AccessLevel::Members, AccessLevel::Restricted] as $level) {
            try {
                $projects->setVisibility($project, $level);
                $this->fail('🛑 §8.1.5: a project was made '.$level->value.' on a single origin');
            } catch (ProjectRefused $refused) {
                $this->assertSame(ProjectRejection::PublicOnly, $refused->rejection);
            }
        }

        $this->assertSame(AccessLevel::Public, $project->refresh()->visibility);
    }

    /** "Disable private-document sharing": no share link or reader token is issued. */
    public function test_no_share_link_or_reader_token_is_issued(): void
    {
        $this->singleOrigin(true);

        $project = Project::query()->create([
            'slug' => 'shared-'.bin2hex(random_bytes(3)),
            'name' => 'Shared',
            'visibility' => AccessLevel::Public->value,
        ]);

        foreach (['shared_link', 'reader_token'] as $kind) {
            try {
                app(ReaderCredentials::class)->issue(
                    $project,
                    Uuid::toBytes(Uuid::v7()),
                    $kind,
                    'a link for a colleague',
                    expiresAt: time() + 3600,
                );
                $this->fail('🛑 §8.1.5: a '.$kind.' was issued on a single origin');
            } catch (BindingRefused $refused) {
                $this->assertSame(BindingRejection::SharingDisabled, $refused->rejection);
            }
        }
    }

    /** "Disable tenant custom CSS": an organisation's theme reaches no page. */
    public function test_no_tenant_theme_is_delivered(): void
    {
        $revisions = ThemeRevisions::make((string) $this->organisation->id);
        $revisions->publish($revisions->draft(
            level: CascadeLevel::Organisation,
            scopeId: (string) $this->organisation->id,
            organisationId: (string) $this->organisation->id,
            tokens: ['color.brand.primary' => ['light' => '#0f6b35', 'dark' => '#5bd98d']],
        ));

        $this->singleOrigin(false);
        $this->assertSame(
            CascadeLevel::Organisation,
            $this->deliveredTheme()->origin('color.brand.primary'),
            'the control: without the flag the organisation theme is delivered',
        );

        $this->singleOrigin(true);
        $theme = $this->deliveredTheme();

        $this->assertSame(
            CascadeLevel::Installation,
            $theme->origin('color.brand.primary'),
            '🛑 §8.1.5: a tenant theme was delivered on a single origin',
        );
        $this->assertNotSame('#0f6b35', $theme->serialised('color.brand.primary'));
    }

    /** "Disable shared-origin domain mounts": a second mount on one hostname is refused. */
    public function test_a_second_mount_on_one_hostname_is_refused(): void
    {
        $first = $this->publicProject('first');
        $second = $this->publicProject('second');
        $domain = $this->domainMounting($first);

        $this->singleOrigin(true);

        try {
            app(Domains::class)->mount($domain, $second, 'second/');
            $this->fail('🛑 §8.1.5: a hostname became a shared origin');
        } catch (DomainRefused $refused) {
            $this->assertSame(DomainRejection::SharedOriginDisabled, $refused->rejection);
        }

        $this->assertSame(1, DB::table('domain_mounts')->where('domain_id', $domain->id)->count());
        $this->assertFalse((bool) $domain->refresh()->shared_origin);
    }

    /**
     * 🛑 And a collection member, which is a second mount on its parent's
     * hostname (§8.10.1).
     *
     * A refusal in `Domains::mount()` alone misses this: attaching a member
     * never calls it, so a collection was a way round it. L-09 moved the
     * refusal to `SharedOrigin::admit()`, the check every path that adds a
     * mount meets.
     */
    public function test_a_collection_member_is_refused_a_shared_hostname(): void
    {
        $parent = $this->publicProject('portal');
        $member = $this->publicProject('member');
        $domain = $this->domainMounting($parent);

        $collections = new Collections;
        $collection = $collections->create(
            organisationId: $this->organisation->id,
            slug: 'suite-'.bin2hex(random_bytes(3)),
            name: 'Suite',
            parent: $parent,
        );

        $this->singleOrigin(true);

        try {
            $collections->attach($collection, $member, 'member');
            $this->fail('🛑 §8.1.5: a collection member made a hostname a shared origin');
        } catch (CollectionRefused $refused) {
            $this->assertSame(AbuseCorpus::expect('domain-005'), $refused->identifier());
        }

        $this->assertSame(1, DB::table('domain_mounts')->where('domain_id', $domain->id)->count());
        $this->assertSame(0, DB::table('collection_projects')->where('collection_id', $collection->id)->count());
        $this->assertFalse((bool) $domain->refresh()->shared_origin);
    }

    // ------------------------------------------------------------- fixtures

    private function singleOrigin(bool $on): void
    {
        config()->set(UnsafeMode::SingleOrigin->configKey(), $on);
    }

    /** A request for a page of a project at one visibility, its flag unstated. */
    private function request(AccessLevel $projectVisibility, ReaderContext $reader): AccessRequest
    {
        return new AccessRequest(
            projectId: str_repeat("\x33", 16),
            projectVisibility: $projectVisibility,
            versionVisibility: AccessLevel::Public,
            mountExposure: 'inherit',
            policy: ReaderPolicy::absent(),
            reader: $reader,
            versionSlug: 'latest',
            componentCeiling: ComponentCeiling::none(),
            path: '/guide/index.html',
        );
    }

    private function deliveredTheme(): ResolvedTheme
    {
        return ThemeDelivery::make((string) $this->organisation->id)
            ->deliver(new ThemeTarget(organisationId: (string) $this->organisation->id))
            ->theme;
    }

    private function publicProject(string $name): Project
    {
        return Project::query()->create([
            'slug' => $name.'-'.bin2hex(random_bytes(3)),
            'name' => ucfirst($name),
            'visibility' => AccessLevel::Public->value,
        ]);
    }

    /** A verified hostname already carrying one mount, written directly. */
    private function domainMounting(Project $project): Domain
    {
        $id = Uuid::v7();

        DB::table('domains')->insert([
            'id' => $id,
            'organisation_id' => $this->organisation->id,
            'host' => 'one-'.bin2hex(random_bytes(3)).'.docs.example.test',
            'kind' => 'custom',
            'state' => 'active',
            'verified_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('domain_mounts')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'domain_id' => $id,
            'project_id' => $project->id,
            'path_prefix' => '',
            'mode' => 'canonical',
            'mount_exposure' => 'inherit',
            'position' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return Domain::query()->whereKey($id)->firstOrFail();
    }
}
