<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Installation;

use App\Auth\OrganisationContext;
use App\Branding\CredentialPageBranding;
use App\Branding\DocUpMark;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\User;
use App\Seo\PublicProjectEntry;
use App\Seo\PublicProjectIndex;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 🛑 §8.2.7's visibility-filtered project index.
 *
 * > "The system MUST serve a visibility-filtered project index at the
 * > documentation apex and at the dashboard root for anonymous visitors, with
 * > installation branding, its own `robots.txt` and `sitemap.xml`. 🛑 Private
 * > projects MUST be absent from it, and their absence MUST be
 * > indistinguishable from non-existence."
 *
 * The requirement has two halves and only the first is easy. "Absent" is one
 * `where`; "indistinguishable from non-existence" is a statement about
 * everything the page does NOT say, so most of the cases below assert the
 * absence of something rather than the presence of it.
 */
final class ProjectIndexTest extends TestCase
{
    use DatabaseTransactions;

    private OrganisationContext $context;

    private Organisation $organisation;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $this->organisation = Organisation::query()->create([
            'name' => 'Index Co',
            'slug' => 'index-'.bin2hex(random_bytes(4)),
        ]);

        $this->context->for($this->organisation->id);
    }

    protected function tearDown(): void
    {
        $this->context->forget();

        parent::tearDown();
    }

    public function test_a_public_project_appears_with_its_canonical_url(): void
    {
        $project = $this->aProject('public', 'public');

        $entries = $this->entries();

        $this->assertCount(1, $entries);
        $this->assertSame('Project '.$project->slug, $entries[0]->name);
        $this->assertSame('https://'.$project->slug.'.'.$this->apex().'/', $entries[0]->url);
    }

    /**
     * 🛑 The core requirement: three of §12.3's four levels are private, and
     * none of them appears.
     *
     * All three in one case on purpose. The lattice has four values and a
     * filter written as `!= 'members'` would pass a test that only checked
     * `members` — the bug would be a project at `authenticated` listed to the
     * world, which is the worst of the three to get wrong because the name
     * suggests a reader has to sign in for *something*.
     */
    public function test_no_private_project_appears_at_any_level(): void
    {
        $this->aProject('authenticated', 'public');
        $this->aProject('members', 'public');
        $this->aProject('restricted', 'public');

        $this->assertSame([], $this->entries());
    }

    /**
     * 🛑 "Indistinguishable from non-existence", asserted on the page itself.
     *
     * An installation with three private projects and one public one must
     * render the same page as an installation with one public project and
     * nothing else. The failure this prevents is not a leaked name — it is a
     * count, a "1 of 4", a pagination control, or an empty-state sentence that
     * says "no *public* projects", any of which tells a stranger that there is
     * something here they cannot see.
     */
    public function test_the_page_reveals_nothing_about_the_projects_it_omitted(): void
    {
        $public = $this->aProject('public', 'public');
        $hidden = [
            $this->aProject('members', 'public'),
            $this->aProject('restricted', 'public'),
            $this->aProject('authenticated', 'public'),
        ];

        $body = $this->get('https://'.$this->apex().'/')->assertOk()->getContent();
        $this->assertIsString($body);

        $this->assertStringContainsString($public->slug, $body);

        foreach ($hidden as $project) {
            $this->assertStringNotContainsString($project->slug, $body, 'a private project\'s slug reached the page');
            $this->assertStringNotContainsString(Uuid::toText($project->id), $body);
        }

        // Nothing that could be read as a total.
        foreach (['of 4', '1 of', '4 projects', 'hidden', 'private'] as $tell) {
            $this->assertStringNotContainsStringIgnoringCase($tell, $body, "the page says '{$tell}'");
        }
    }

    /**
     * 🛑 The index does not vary by principal, and §8.12.23 is why.
     *
     * > "A 401 challenge is permitted in exactly two cases: … (b) the
     * > resource's **existence is already public**, because the project
     * > appears in the visibility-filtered index of §8.2.7."
     *
     * An index that grew when a member signed in would make that decision —
     * 401 or 404 — vary by principal, and §8.11 spent a phase establishing
     * that the denial outcome is decided by authorisation state and never by
     * what the client supplies. A member's own list is the dashboard.
     */
    public function test_the_index_is_the_same_for_a_member_as_for_a_stranger(): void
    {
        $this->aProject('public', 'public');
        $private = $this->aProject('members', 'public');

        $anonymous = $this->get('https://'.$this->apex().'/')->assertOk()->getContent();

        $signedIn = $this->actingAs(User::factory()->create())->get('https://'.$this->apex().'/')->assertOk()->getContent();

        $this->assertIsString($anonymous);
        $this->assertIsString($signedIn);
        $this->assertStringNotContainsString($private->slug, $signedIn);
        $this->assertSame($anonymous, $signedIn, 'the apex index varied with the principal');
    }

    /**
     * A project with nothing published is absent, because the page is a set of
     * links and a link to it is a 404 published to a crawler.
     */
    public function test_a_project_with_no_published_version_is_absent(): void
    {
        $this->aProject('public', 'public', published: false);

        $this->assertSame([], $this->entries());
    }

    /**
     * 🛑 A public project whose only version was deactivated is absent. Its
     * host serves nothing, and the index still named it, linking to a 404
     * (RM-796, B28-15).
     */
    public function test_a_public_project_whose_only_version_is_inactive_is_absent(): void
    {
        $project = $this->aProject('public', 'public');
        $this->assertCount(1, $this->entries(), 'the control: published and active, it is listed');

        ProjectVersion::query()->where('project_id', $project->id)->update(['active' => false]);

        $this->assertSame([], $this->entries(), 'a project with nothing servable was still named');
    }

    /**
     * 🛑 A public project whose only published version is private is absent.
     *
     * §8.2.10 makes project visibility dominate version visibility in one
     * direction — a project at `members` serves nothing publicly however
     * permissive the version. This is the other direction, which the lattice
     * does not decide for us: the project says "public" and there is nothing
     * public to link to.
     */
    public function test_a_public_project_whose_versions_are_all_private_is_absent(): void
    {
        $this->aProject('public', 'members');

        $this->assertSame([], $this->entries());
    }

    /**
     * 🛑 A fixed default scheme is honoured whichever it is, and DocUp's mark
     * follows it. Only `dark` was written, so a `light` default turned dark
     * for a visitor whose system is dark, and a `dark` page carried the ink
     * mark to a visitor on a light system (RM-786, B42-6).
     */
    public function test_a_fixed_scheme_is_honoured_and_the_mark_follows_it(): void
    {
        $page = function (?string $scheme): string {
            $branding = (new \ReflectionClass(CredentialPageBranding::class))->newInstanceWithoutConstructor();
            (new \ReflectionMethod(CredentialPageBranding::class, '__construct'))->invoke(
                $branding,
                $scheme === null ? [] : ['scheme.default' => ['light' => $scheme, 'dark' => $scheme]],
                'DocUp',
                null,
                null,
                '/_/theme.css',
            );

            return view('installation.index', ['branding' => $branding, 'entries' => [], 'canonical' => '', 'indexable' => false])->render();
        };

        $light = $page('light');
        $this->assertStringContainsString('<html lang="en" data-docup-scheme="light">', $light);
        $this->assertStringNotContainsString('<picture>', $light);
        $this->assertStringContainsString('src="'.e(DocUpMark::logo()).'"', $light);

        $dark = $page('dark');
        $this->assertStringContainsString('<html lang="en" data-docup-scheme="dark">', $dark);
        $this->assertStringNotContainsString('<picture>', $dark);
        $this->assertStringContainsString('src="'.e(DocUpMark::logoDark()).'"', $dark);

        $system = $page('system');
        $this->assertStringContainsString('<html lang="en">', $system);
        $this->assertStringContainsString('<picture>', $system);
    }

    /**
     * §8.2.8 reserves a deleted project's slug against reuse, so the row
     * survives deletion — and would keep being listed without this.
     */
    public function test_a_soft_deleted_project_is_absent(): void
    {
        $project = $this->aProject('public', 'public');

        $this->assertCount(1, $this->entries());

        $project->forceFill(['deleted_at' => now()])->save();
        Cache::flush();

        $this->assertSame([], $this->entries());
    }

    /**
     * A project whose canonical mount cannot serve has no public URL, and
     * §8.10.6 forbids serving a suspended host at all. Listing it would
     * publish a link to a host that answers nothing.
     */
    public function test_a_project_whose_canonical_host_cannot_serve_is_absent(): void
    {
        $project = $this->aProject('public', 'public');

        $this->assertCount(1, $this->entries());

        DB::table('domains')
            ->where('host', $project->slug.'.'.$this->apex())
            ->update(['state' => 'suspended']);
        Cache::flush();

        $this->assertSame([], $this->entries());
    }

    /** A project with no canonical mount at all is absent for the same reason. */
    public function test_a_project_with_no_canonical_mount_is_absent(): void
    {
        $project = $this->aProject('public', 'public', mounted: false);

        $this->assertSame([], $this->entries());

        // The control: the same project WITH a canonical mount is listed, so
        // the absence above is the mount's doing and not the fixture's.
        $this->mount($project, $project->slug);
        Cache::flush();

        $this->assertCount(1, $this->entries());
    }

    public function test_the_sitemap_lists_every_public_project_and_nothing_else(): void
    {
        $public = $this->aProject('public', 'public');
        $private = $this->aProject('members', 'public');

        $body = $this->get('https://'.$this->apex().'/sitemap.xml')
            ->assertOk()
            ->assertHeader('Content-Type', 'application/xml')
            ->getContent();

        $this->assertIsString($body);
        $this->assertStringContainsString('https://'.$public->slug.'.'.$this->apex().'/</loc>', $body);
        $this->assertStringNotContainsString($private->slug, $body);
    }

    public function test_the_apex_robots_offers_the_sitemap_and_reserves_the_underscore_prefix(): void
    {
        $body = $this->get('https://'.$this->apex().'/robots.txt')
            ->assertOk()
            ->getContent();

        $this->assertIsString($body);
        $this->assertStringContainsString('Allow: /', $body);
        $this->assertStringContainsString('Disallow: /_/', $body);
        $this->assertStringContainsString('Sitemap: https://'.$this->apex().'/sitemap.xml', $body);
    }

    /**
     * 🛑 The apex page is publicly cacheable; the dashboard copy must not be.
     *
     * The dashboard route is inside the `web` group, so a session has started
     * and the response may carry `Set-Cookie`. A `Set-Cookie` on a response a
     * shared cache may store is how one visitor's session reaches another.
     */
    public function test_the_apex_copy_is_publicly_cacheable_and_the_dashboard_copy_is_private(): void
    {
        $this->aProject('public', 'public');

        $apex = $this->get('https://'.$this->apex().'/')->assertOk();
        $this->assertStringContainsString('public', (string) $apex->headers->get('Cache-Control'));

        // 🛑 And no cookie on it, which is the hazard this test names (RM-769, B58-8).
        $this->assertSame([], $apex->headers->getCookies(), 'a publicly cacheable page set a cookie');

        $dashboard = $this->get('https://'.$this->appHost().'/')->assertOk();
        $cacheControl = (string) $dashboard->headers->get('Cache-Control');

        $this->assertStringContainsString('private', $cacheControl);
        $this->assertStringNotContainsString('public', $cacheControl);
        $this->assertSame('noindex', $dashboard->headers->get('X-Robots-Tag'));
    }

    /**
     * 🛑 RM-625 (§8.14.16): every inline `<style>` and `<script>` on the
     * dashboard's signed-out front page carries the nonce its policy names,
     * so the browser applies the layout. Without it the page lost its whole
     * layout; the apex copy carries no nonce and no such policy.
     */
    public function test_the_dashboard_front_page_styles_carry_the_policy_nonce(): void
    {
        // The apex first: Vite keeps a nonce for the rest of the process once one is minted.
        $apex = (string) $this->get('https://'.$this->apex().'/')->assertOk()->getContent();
        $this->assertStringNotContainsString('nonce=', $apex, 'the cached apex copy must be the same bytes for everybody');

        $dashboard = $this->get('https://'.$this->appHost().'/')->assertOk();

        $this->assertSame(1, preg_match("/'nonce-([^']+)'/", (string) $dashboard->headers->get('Content-Security-Policy'), $policy));
        $this->assertGreaterThan(0, preg_match_all('/<(style|script)\b[^>]*>/i', (string) $dashboard->getContent(), $tags));

        foreach ($tags[0] as $tag) {
            if (str_contains($tag, ' src=')) {
                continue;
            }

            $this->assertStringContainsString('nonce="'.($policy[1] ?? '').'"', $tag, '🛑 an inline tag the policy refuses: '.$tag);
        }

    }

    /** §8.2.7's second location, and the same filter. */
    public function test_the_dashboard_root_serves_the_index_to_an_anonymous_visitor(): void
    {
        $public = $this->aProject('public', 'public');
        $private = $this->aProject('members', 'public');

        $body = $this->get('https://'.$this->appHost().'/')->assertOk()->getContent();

        $this->assertIsString($body);
        $this->assertStringContainsString($public->slug, $body);
        $this->assertStringNotContainsString($private->slug, $body);

        // 🛑 And it names the apex as canonical, so the two copies are not
        // published to a crawler as two originals.
        $this->assertStringContainsString('rel="canonical" href="https://'.$this->apex().'/"', $body);
    }

    /**
     * A signed-in user keeps the behaviour they had. `config/fortify.php`
     * records that there is no dashboard surface yet; answering them with the
     * public index instead would be a regression dressed up as a feature.
     */
    public function test_a_signed_in_user_is_not_served_the_public_index(): void
    {
        $this->actingAs(User::factory()->create())
            ->get('https://'.$this->appHost().'/')
            // RM-24: the landing page, not `login`, whose guest guard sent
            // them straight back here. RM-329: by way of the start page.
            ->assertRedirect(route('dashboard.start'));
    }

    /**
     * 🛑 Nothing on the dashboard should be indexed: every path there is a
     * credential page or something behind one.
     */
    public function test_the_dashboard_disallows_crawling_entirely(): void
    {
        $body = $this->get('https://'.$this->appHost().'/robots.txt')->assertOk()->getContent();

        $this->assertIsString($body);
        $this->assertStringContainsString('Disallow: /', $body);
        $this->assertStringNotContainsString('Allow: /', $body);
        $this->assertStringNotContainsString('Sitemap:', $body);
    }

    /** The bare preview apex: a file that says no, rather than no file. */
    public function test_the_preview_apex_disallows_crawling(): void
    {
        $preview = config('docup.origins.preview');

        if (! is_string($preview) || $preview === '') {
            $this->markTestSkipped('this installation has no preview apex configured');
        }

        $body = $this->get('https://'.$preview.'/robots.txt')->assertOk()->getContent();

        $this->assertIsString($body);
        $this->assertStringContainsString('Disallow: /', $body);
    }

    /**
     * 🛑 **No static `robots.txt` in the document root, ever.**
     *
     * Laravel ships `public/robots.txt` containing `User-agent: *` and a bare
     * `Disallow:`, which means "crawl everything". FrankenPHP's `php_server`
     * serves an existing file from the document root BEFORE PHP is reached, so
     * that one file answered every `robots.txt` request on every host of the
     * installation and shadowed §8.11.6's per-mount file completely: the
     * preview hosts and serving aliases that are required to say `Disallow: /`
     * were saying the opposite, and had been from the start.
     *
     * This test is the tripwire, not the fix. The fix is that the file is
     * gone; the failure mode it guards against is somebody adding it back —
     * `php artisan` scaffolding, a Laravel upgrade's skeleton diff, or a
     * well-meaning commit "adding a robots.txt" — which would silently
     * disable the whole mechanism again with nothing else going red.
     */
    public function test_no_static_file_shadows_the_applications_generated_files(): void
    {
        /*
         * §8.11.6's four names, not just the one that was wrong. The class of
         * defect is "a file in the document root with the same name as a
         * route", and these four are the whole of it on a documentation host:
         * each is computed per domain mount from that mount's indexability,
         * and each would be replaced by one global static answer for the
         * entire installation.
         */
        foreach (['robots.txt', 'sitemap.xml', 'llms.txt', 'llms-full.txt'] as $name) {
            $this->assertFileDoesNotExist(
                public_path($name),
                "public/{$name} shadows every host's {$name}, because the web server serves an existing file from the document root before PHP runs. §8.11.6 computes this file per domain mount and §8.2.7 needs the apex to answer with the installation index's own. Delete it; do not edit it.",
            );
        }
    }

    /** §8.2.7's "with installation branding", and no tenant's. */
    public function test_the_page_carries_installation_branding_only(): void
    {
        $this->aProject('public', 'public');

        $body = $this->get('https://'.$this->apex().'/')->assertOk()->getContent();

        $this->assertIsString($body);
        $this->assertStringContainsString('<link rel="stylesheet"', $body);
        $this->assertStringNotContainsString($this->organisation->name, $body, 'the organisation name reached the installation index');
    }

    /** @return list<PublicProjectEntry> */
    private function entries(): array
    {
        return app(PublicProjectIndex::class)->entries();
    }

    /**
     * A project, a version and a canonical default subdomain.
     *
     * @param  string  $projectVisibility  one of §12.3's four levels
     * @param  string  $versionVisibility  the same lattice, on the version
     * @param  bool  $published  false leaves the version unpublished
     * @param  bool  $mounted  false leaves the project with no canonical mount
     */
    private function aProject(
        string $projectVisibility,
        string $versionVisibility,
        bool $published = true,
        bool $mounted = true,
    ): Project {
        $slug = 'idx'.bin2hex(random_bytes(4));

        $project = Project::query()->create([
            'slug' => $slug,
            'name' => 'Project '.$slug,
            'visibility' => $projectVisibility,
        ]);

        $version = new ProjectVersion;
        $version->forceFill([
            'organisation_id' => $this->organisation->id,
            'project_id' => $project->id,
            'slug' => 'latest',
            'kind' => 'channel',
            'language' => 'en',
            'visibility' => $versionVisibility,
            'published' => $published,
        ])->save();

        /*
         * 🛑 A real manifest row, not a made-up identifier.
         * `published_manifest_id` has a foreign key to
         * `project_version_manifests`, and a bare `published = 1` with no
         * manifest is a REAL state rather than an invalid one: it is what a
         * version looks like between the publish being requested and §8.8.4's
         * compare-and-swap landing. Linking to one serves a 404, so the index
         * requires both and the fixture supplies both.
         */
        if ($published) {
            $manifestId = Uuid::v7();

            DB::table('project_version_manifests')->insert([
                'id' => $manifestId,
                'organisation_id' => $this->organisation->id,
                'project_version_id' => $version->id,
                'revision' => 1,
                'mounts_json' => '[]',
                'created_at' => now(),
            ]);

            $version->forceFill(['published_manifest_id' => $manifestId])->save();
        }

        $project->forceFill(['default_version_id' => $version->id])->save();

        if ($mounted) {
            $this->mount($project, $slug);
        }

        Cache::flush();

        return $project;
    }

    private function mount(Project $project, string $slug): void
    {
        $domainId = Uuid::v7();

        DB::table('domains')->insert([
            'id' => $domainId,
            'organisation_id' => $this->organisation->id,
            'host' => $slug.'.'.$this->apex(),
            'kind' => 'default_subdomain',
            'state' => 'active',
            'verified_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('domain_mounts')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'domain_id' => $domainId,
            'project_id' => $project->id,
            'path_prefix' => '',
            'mode' => 'canonical',
            'mount_exposure' => 'inherit',
            'position' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function apex(): string
    {
        $apex = config('docup.origins.docs');

        return is_string($apex) && $apex !== '' ? $apex : 'docup-docs.test';
    }

    private function appHost(): string
    {
        $host = config('docup.origins.app');

        return is_string($host) && $host !== '' ? $host : 'docup.test';
    }
}
