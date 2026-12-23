<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Seo;

use App\Access\ReaderPolicies;
use App\Artifacts\Publisher;
use App\Auth\AccessLevel;
use App\Auth\OrganisationContext;
use App\Composition\Navigation\LayoutTree;
use App\Composition\Navigation\NavFragment;
use App\Composition\Navigation\NavNode;
use App\Http\Middleware\RejectNonCanonicalPath;
use App\Models\Domain;
use App\Models\DomainMount;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Projects\Projects;
use App\Seo\GeneratedArtifacts;
use App\Seo\GeneratedStore;
use App\Seo\LlmsTxt;
use App\Seo\RobotsTxt;
use App\Seo\Sitemap;
use App\Seo\SitemapEntry;
use App\Support\Invalidation;
use App\Support\Uuid;
use App\Versions\DefaultVersionPointer;
use App\Versions\VersionOperations;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\PendingCommand;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\AbuseCorpus;
use Tests\TestCase;

/**
 * 🛑 §8.11.6's four files and §17's exit criteria for them.
 *
 * > "`sitemap.xml` omits hidden versions and serving aliases carry
 * > `Disallow: /`. `llms.txt` lists the navigation tree."
 */
final class GeneratedArtifactsTest extends TestCase
{
    use DatabaseTransactions;

    private OrganisationContext $context;

    private Organisation $organisation;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('artifacts');
        Cache::flush();

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $this->organisation = Organisation::query()->create([
            'name' => 'Hosted Co',
            'slug' => 'hosted-'.bin2hex(random_bytes(4)),
        ]);

        $this->context->for($this->organisation->id);

        $this->project = Project::query()->create([
            'slug' => 'manual-'.bin2hex(random_bytes(3)),
            'name' => 'The Manual',
            'visibility' => 'public',
        ]);
    }

    protected function tearDown(): void
    {
        $this->context->forget();

        parent::tearDown();
    }

    /**
     * 🛑 The exit criterion: a hidden version is absent from the sitemap
     * while still being reachable.
     *
     * P10 made `listed` an axis of its own precisely so a version can be
     * "200 by direct URL and absent from the version list". A sitemap that
     * listed it would undo the second half; a `Disallow` would undo the
     * first.
     */
    public function test_the_sitemap_omits_hidden_and_non_public_versions(): void
    {
        $this->version('v1', listed: true);
        $this->version('v2-unlisted', listed: false);
        $this->version('v3-private', listed: true, visibility: 'members');
        $this->version('v4-unpublished', listed: true, published: false);
        $this->version('v5-retired', listed: true, active: false);

        $mount = $this->mount('docs.example.test', indexable: true);

        app(GeneratedArtifacts::class)->regenerate($this->project);

        $sitemap = $this->read($mount, 'sitemap.xml');

        $this->assertStringContainsString('/en/v1/', $sitemap, 'the listed, published, public version is present');

        foreach (['v2-unlisted', 'v3-private', 'v4-unpublished', 'v5-retired'] as $absent) {
            $this->assertStringNotContainsString(
                $absent,
                $sitemap,
                $absent.' must not be advertised to a crawler',
            );
        }
    }

    /**
     * 🛑 RM-650 (§8.11.6, §10.5): a domain scoped to some versions lists
     * only those. A mount scoped to v2 answered 404 for v1 and v3 and listed
     * their pages in its sitemap.xml and llms.txt.
     */
    public function test_a_scoped_domain_lists_only_its_versions(): void
    {
        foreach (['v1', 'v2', 'v3'] as $slug) {
            $this->navigationFor($this->version($slug, listed: true), [['title' => 'Start '.$slug, 'href' => 'start/']]);
        }

        $mount = $this->mount('customer.example.test', indexable: true);
        $mount->forceFill(['version_scope' => json_encode(['v2'])])->save();

        app(GeneratedArtifacts::class)->regenerate($this->project);

        $this->assertStringContainsString('/en/v2/', $this->read($this->refreshed($mount), 'sitemap.xml'), 'the sitemap lists the version the domain shows');
        $this->assertStringContainsString('/en/v2/start/', $this->read($this->refreshed($mount), 'llms.txt'), 'llms.txt lists the shown version\'s pages');

        foreach (['sitemap.xml', 'llms.txt'] as $file) {
            $body = $this->read($this->refreshed($mount), $file);

            $this->assertStringNotContainsString('/en/v1/', $body, '🛑 '.$file.' lists a version the domain does not serve');
            $this->assertStringNotContainsString('/en/v3/', $body, '🛑 '.$file.' lists a version the domain does not serve');
        }
    }

    /**
     * 🛑 The other half of the exit criterion: "serving aliases carry
     * `Disallow: /`".
     *
     * §8.10.2 has every verified domain answering 200, so the same
     * documentation really is reachable at several hostnames. That is right
     * for readers and duplicate content for a crawler.
     */
    public function test_a_serving_alias_disallows_everything_and_is_noindex(): void
    {
        $this->version('v1');

        $canonical = $this->mount('canonical.example.test', indexable: true);
        $alias = $this->mount('alias.example.test', indexable: false);

        app(GeneratedArtifacts::class)->regenerate($this->project);

        $this->assertStringContainsString('Allow: /', $this->read($canonical, 'robots.txt'));
        $this->assertStringContainsString('Sitemap:', $this->read($canonical, 'robots.txt'));

        $aliasRobots = $this->read($alias, 'robots.txt');

        $this->assertStringContainsString('Disallow: /', $aliasRobots);
        $this->assertStringNotContainsString('Allow: /', $aliasRobots);

        /*
         * 🛑 And no `Sitemap:` line, because offering one would invite a
         * crawler to the very URLs the line above asked it to leave alone
         * — and some crawlers read `Sitemap:` even when they honour
         * `Disallow`.
         */
        $this->assertStringNotContainsString('Sitemap:', $aliasRobots);

        /*
         * The alias still gets a sitemap **file**, and it is empty: writing
         * three of the four would make the fourth a 404, which an operator
         * cannot distinguish from a misconfiguration.
         */
        $aliasSitemap = $this->read($alias, 'sitemap.xml');

        $this->assertStringContainsString('<urlset', $aliasSitemap);
        $this->assertStringNotContainsString('<loc>', $aliasSitemap);
    }

    /** 🛑 The exit criterion: "`llms.txt` lists the navigation tree." */
    public function test_llms_txt_lists_the_navigation_tree(): void
    {
        $version = $this->version('v1');
        $this->navigationFor($version, [
            ['title' => 'Getting started', 'href' => 'start/'],
            ['title' => 'Guides', 'children' => [
                ['title' => 'Installing', 'href' => 'guides/install/'],
                ['title' => 'Upgrading', 'href' => 'guides/upgrade/'],
            ]],
        ]);

        $mount = $this->mount('docs.example.test', indexable: true);

        app(GeneratedArtifacts::class)->regenerate($this->project);

        $llms = $this->read($mount, 'llms.txt');

        $this->assertStringContainsString('# The Manual', $llms);

        foreach (['Getting started', 'Installing', 'Upgrading'] as $title) {
            $this->assertStringContainsString($title, $llms, $title.' is in the tree and must be listed');
        }

        /*
         * Nested entries are flattened with their own URLs rather than
         * dropped: an agent reading the index needs every page, not every
         * top-level heading.
         */
        $this->assertStringContainsString('guides/install/', $llms);
        $this->assertStringContainsString('guides/upgrade/', $llms);
    }

    /**
     * 🛑 RM-297: the tree as a publish stores it, not as a test writes it.
     *
     * Both files looked for a `title`, and the stored tree has a `label`, so on
     * a real site they listed the version and none of its pages. This one is
     * built by the code a publish runs.
     */
    public function test_the_generated_files_list_the_pages_of_a_published_tree(): void
    {
        $version = $this->version('v1');
        $tree = LayoutTree::splice(
            [['label' => 'Guides', 'children' => [['include' => 'manual']]], ['include' => 'cover']],
            [
                'manual' => NavFragment::normalise([
                    ['label' => 'Installing', 'href' => 'install/'],
                    ['label' => 'On Windows', 'href' => 'install/#windows'],
                ])->withPrefix('guides'),
                'cover' => NavFragment::empty(),
            ],
            ['manual' => true, 'cover' => true],
            ['manual' => 'guides', 'cover' => ''],
        );
        $this->navigationFor($version, array_map(static fn (NavNode $node): array => $node->toArray(), $tree));

        $mount = $this->mount('docs.example.test', indexable: true);
        app(GeneratedArtifacts::class)->regenerate($this->project);

        $page = 'https://docs.example.test/en/v1/guides/install/';

        $sitemap = $this->read($mount, 'sitemap.xml');
        $this->assertStringContainsString($page.'</loc>', $sitemap);
        $this->assertSame(2, substr_count($sitemap, '<loc>'), 'the version and the page, each once');

        foreach (['llms.txt', 'llms-full.txt'] as $file) {
            $this->assertStringContainsString('[Installing]('.$page.')', $this->read($mount, $file), $file);
        }
    }

    /**
     * 🛑 §8.12.9: "sitemap […] filtered" — page by page, not version by
     * version (C-02).
     *
     * The version was decided at its root and then every navigation link of it
     * was listed, and a rule written with `path_patterns` never matches the
     * root: a crawler was handed the URL of every page a path rule refused it.
     */
    public function test_the_sitemap_omits_a_page_a_path_rule_refuses_an_anonymous_reader(): void
    {
        $mount = $this->pathRuledSite();

        $sitemap = $this->read($mount, 'sitemap.xml');

        $this->assertStringNotContainsString(
            AbuseCorpus::expect('reader-014'),
            $sitemap,
            '🛑 reader-014: no listed URL may reach a page the path rule refuses an anonymous reader',
        );

        // The control: the version and its other pages are still advertised.
        $this->assertStringContainsString('https://docs.example.test/en/v1/</loc>', $sitemap);
        $this->assertStringContainsString('https://docs.example.test/en/v1/guide/</loc>', $sitemap);
        $this->assertStringContainsString(
            'https://docs.example.test/en/v1/internal-notes/</loc>',
            $sitemap,
            '`/internal` does not cover `/internal-notes`',
        );

        // And the rule is the reason: admit the public to `/internal` and the pages are listed.
        $this->admitThePublicToInternal();

        $sitemap = $this->read($mount, 'sitemap.xml');

        $this->assertStringContainsString('https://docs.example.test/en/v1/internal/runbook/</loc>', $sitemap);
        $this->assertStringContainsString('https://docs.example.test/en/v1/internal/on-call/</loc>', $sitemap);
    }

    /**
     * 🛑 §8.12.9: "`llms.txt` […] filtered" — both files, titles as well as
     * URLs (C-02).
     *
     * The llms files hand a language model the navigation tree to follow, so a
     * protected page leaked twice over: its title said what it was, and its URL
     * said where.
     */
    public function test_llms_txt_omits_a_page_a_path_rule_refuses_an_anonymous_reader(): void
    {
        $mount = $this->pathRuledSite();

        foreach (['llms.txt', 'llms-full.txt'] as $file) {
            $llms = $this->read($mount, $file);

            $this->assertStringNotContainsString(
                AbuseCorpus::expect('reader-015'),
                $llms,
                '🛑 reader-015: '.$file.' lists no URL a path rule refuses an anonymous reader',
            );

            foreach (['Runbook', 'On call', 'Signing keys'] as $title) {
                $this->assertStringNotContainsString($title, $llms, $file.' names the protected page '.$title);
            }

            // The control: the pages beside them are still listed, by title and URL.
            $this->assertStringContainsString('Getting started', $llms, $file);
            $this->assertStringContainsString('Internal notes', $llms, $file);
            $this->assertStringContainsString('https://docs.example.test/en/v1/internal-notes/', $llms, $file);
        }

        // And the rule is the reason: admit the public to `/internal` and the pages are listed.
        $this->admitThePublicToInternal();

        $llms = $this->read($mount, 'llms.txt');

        $this->assertStringContainsString('Runbook', $llms);
        $this->assertStringContainsString('https://docs.example.test/en/v1/internal/runbook/', $llms);
    }

    /**
     * 🛑 RM-651, RM-654 (§8.12.21, §8.11.6): a publish rebuilds the files
     * after it commits. Inside its transaction the rebuild read versions
     * through the transaction's snapshot, so an access change committed in
     * between was missed under the new epoch; and a rebuild that failed
     * rolled the publish back. Rolled back, nothing is written; committed,
     * the files are.
     */
    public function test_a_publish_rebuilds_the_files_only_after_it_commits(): void
    {
        $version = $this->version('v1');
        $mount = $this->mount('docs.example.test', indexable: true);
        $rebuild = new \ReflectionMethod(Publisher::class, 'regenerateSeoArtefacts');
        $store = app(GeneratedStore::class);

        DB::beginTransaction();
        $rebuild->invoke(app(Publisher::class), $version);
        $this->assertNull($store->get((string) $mount->id, 1, 'sitemap.xml'), '🛑 the files were rebuilt inside the publish transaction');
        DB::rollBack();

        $this->assertNull($store->get((string) $mount->id, 1, 'sitemap.xml'), 'a rolled-back publish rebuilt the files');
        $this->assertSame(0, (int) $this->refreshed($mount)->generated_revision);

        DB::transaction(static fn () => $rebuild->invoke(app(Publisher::class), $version));

        $this->assertSame(1, (int) $this->refreshed($mount)->generated_revision, 'the committed publish did not rebuild');
        $this->assertNotNull($store->get((string) $mount->id, 1, 'sitemap.xml'));
    }

    /**
     * 🛑 §8.11.6: the revision is in the path, and the old one is swept
     * **after** the mount moves on.
     *
     * Reversed, a reader arriving between the delete and the update gets a
     * 404 for `robots.txt` — which a crawler reads as "crawl everything".
     */
    public function test_regenerating_advances_the_revision_and_sweeps_the_previous(): void
    {
        $this->version('v1');
        $mount = $this->mount('docs.example.test', indexable: true);

        app(GeneratedArtifacts::class)->regenerate($this->project);
        $first = (int) $this->refreshed($mount)->generated_revision;

        app(GeneratedArtifacts::class)->regenerate($this->project);
        $second = (int) $this->refreshed($mount)->generated_revision;

        $this->assertSame($first + 1, $second);

        $store = app(GeneratedStore::class);

        $this->assertNotNull($store->get((string) $mount->id, $second, 'robots.txt'));
        $this->assertNull(
            $store->get((string) $mount->id, $first, 'robots.txt'),
            'the superseded revision is swept once nothing points at it',
        );
    }

    /**
     * 🛑 §8.11.6's store is separate from the build tree, so §8.8.1's
     * write-once rule is untouched — asserted by the prefix, because that
     * is the whole mechanism.
     */
    public function test_the_generated_files_live_outside_the_build_tree(): void
    {
        $this->version('v1');
        $mount = $this->mount('docs.example.test', indexable: true);

        app(GeneratedArtifacts::class)->regenerate($this->project);

        $prefix = app(GeneratedStore::class)->prefixFor(
            (string) $mount->id,
            (int) $this->refreshed($mount)->generated_revision,
        );

        $this->assertStringStartsWith('generated/', $prefix);
        $this->assertStringNotContainsString('builds/', $prefix);
    }

    /** §8.11.6's `hreflang`, "across versions, mounts **and** domains". */
    public function test_the_sitemap_carries_reciprocal_hreflang_alternates(): void
    {
        $group = Uuid::v7();

        $this->version('v1', language: 'en', translationGroup: $group);
        $this->version('v1', language: 'ja', translationGroup: $group);

        $mount = $this->mount('docs.example.test', indexable: true);

        app(GeneratedArtifacts::class)->regenerate($this->project);

        $sitemap = $this->read($mount, 'sitemap.xml');

        $this->assertStringContainsString('xmlns:xhtml', $sitemap);
        $this->assertStringContainsString('hreflang="en"', $sitemap);
        $this->assertStringContainsString('hreflang="ja"', $sitemap);

        /*
         * 🛑 Reciprocal: every alternate lists every other, including
         * itself. A non-reciprocal set is silently ignored by the crawler
         * that reads these most.
         */
        $this->assertSame(
            2,
            substr_count($sitemap, 'hreflang="en"'),
            'the English page must be listed as an alternate of both',
        );
    }

    /**
     * 🛑 RM-407: every link is an address the resolver serves. These files wrote
     * `/{lang}/{version}/` for every project, so one served at `/{version}/` or
     * at `/` sent search engines and AI agents to pages that answer 404.
     */
    #[DataProvider('schemes')]
    public function test_the_links_follow_the_projects_address_scheme(string $scheme, ?string $override, string $root): void
    {
        $version = $this->version('v2');
        $this->navigationFor($version, [['title' => 'Start', 'href' => 'start/']]);
        $this->project->forceFill(['versioning_scheme' => $scheme, 'default_version_id' => $version->id])->save();

        $mount = $this->mount('docs.example.test', indexable: true);
        $mount->forceFill(['versioning_scheme_override' => $override])->save();

        app(GeneratedArtifacts::class)->regenerate($this->project->refresh());

        $this->assertSame(
            ['https://docs.example.test'.$root, 'https://docs.example.test'.$root.'start/'],
            $this->locations($this->read($mount, 'sitemap.xml')),
        );
        $this->assertStringContainsString('(https://docs.example.test'.$root.'start/)', $this->read($mount, 'llms.txt'));
        $this->assertStringContainsString('https://docs.example.test'.$root.'start/', $this->read($mount, 'llms-full.txt'));
    }

    /** @return iterable<string, array{string, string|null, string}> */
    public static function schemes(): iterable
    {
        yield 'language, then version' => ['lang_and_version', null, '/en/v2/'];
        yield 'version alone' => ['multi_version', null, '/v2/'];
        yield 'neither' => ['single_version', null, '/'];
        yield 'the mount has its own scheme' => ['lang_and_version', 'multi_version', '/v2/'];
    }

    /**
     * RM-407: with no version in its address a project serves its default one
     * only, so the others are not listed, and choosing another default rebuilds
     * the files.
     */
    public function test_a_single_version_project_lists_its_default_version_only(): void
    {
        $one = $this->version('v1');
        $two = $this->version('v2');
        $this->navigationFor($one, [['title' => 'One', 'href' => 'one/']]);
        $this->navigationFor($two, [['title' => 'Two', 'href' => 'two/']]);
        $this->project->forceFill(['versioning_scheme' => 'single_version', 'default_version_id' => $one->id])->save();

        $mount = $this->mount('docs.example.test', indexable: true);
        app(GeneratedArtifacts::class)->regenerate($this->project->refresh());

        $this->assertSame(
            ['https://docs.example.test/', 'https://docs.example.test/one/'],
            $this->locations($this->read($mount, 'sitemap.xml')),
        );

        app(DefaultVersionPointer::class)->set($this->project, $two);

        $this->assertSame(
            ['https://docs.example.test/', 'https://docs.example.test/two/'],
            $this->locations($this->read($mount, 'sitemap.xml')),
        );
    }

    /** A URL with an ampersand does not make the sitemap unparseable. */
    public function test_the_sitemap_escapes_its_urls(): void
    {
        $xml = Sitemap::render([
            new SitemapEntry('https://docs.example.test/a?x=1&y=2'),
        ]);

        $this->assertStringContainsString('&amp;', $xml);
        $this->assertStringNotContainsString('&y', $xml);
        $this->assertInstanceOf(\DOMDocument::class, $this->parse($xml));
    }

    /** A title containing Markdown syntax cannot restructure `llms.txt`. */
    public function test_llms_txt_escapes_a_hostile_title(): void
    {
        $out = LlmsTxt::index('Manual', null, [[
            'heading' => 'Pages',
            'links' => [['title' => 'Evil](https://evil.test) [x', 'url' => '/a/']],
        ]]);

        $this->assertStringNotContainsString('](https://evil.test)', $out);
        $this->assertStringContainsString('\]', $out);
    }

    /** `robots.txt` keeps `/_/` out of a crawler's way (§7.3). */
    public function test_robots_disallows_the_reserved_namespace(): void
    {
        $this->assertStringContainsString('Disallow: /_/', RobotsTxt::render(true, null));
    }

    /** @return list<string> every address a sitemap lists */
    private function locations(string $sitemap): array
    {
        $found = [];

        foreach ($this->parse($sitemap)->getElementsByTagName('loc') as $location) {
            $found[] = $location->textContent;
        }

        return $found;
    }

    private function parse(string $xml): \DOMDocument
    {
        $document = new \DOMDocument;

        $this->assertTrue($document->loadXML($xml), 'the sitemap must be well-formed XML');

        return $document;
    }

    private function read(DomainMount $mount, string $file): string
    {
        $contents = app(GeneratedStore::class)->get(
            (string) $mount->id,
            (int) $this->refreshed($mount)->generated_revision,
            $file,
        );

        $this->assertNotNull($contents, $file.' was not written');

        return $contents;
    }

    private function refreshed(DomainMount $mount): DomainMount
    {
        $fresh = $mount->fresh();

        $this->assertInstanceOf(DomainMount::class, $fresh);

        return $fresh;
    }

    private function version(
        string $slug,
        bool $listed = true,
        string $visibility = 'public',
        bool $published = true,
        bool $active = true,
        string $language = 'en',
        ?string $translationGroup = null,
    ): ProjectVersion {
        $version = new ProjectVersion;

        $version->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'project_id' => $this->project->id,
            'slug' => $slug,
            'kind' => 'channel',
            'language' => $language,
            'visibility' => $visibility,
            'active' => $active,
            'listed' => $listed,
            'published' => $published,
            'translation_group_id' => $translationGroup,
        ])->save();

        /*
         * The manifest is created second and the pointer set third, because
         * §8.8.3's foreign key runs both ways: a manifest belongs to a
         * version, and a version points at a manifest. A manifest written
         * first has nothing to belong to.
         */
        if ($published) {
            $version->forceFill(['published_manifest_id' => $this->manifestFor($version)])->save();
        }

        return $version;
    }

    /** A manifest row with no mounts: enough for the sitemap's purposes. */
    private function manifestFor(ProjectVersion $version): string
    {
        $id = Uuid::v7();

        /*
         * No `updated_at`: §10.4 makes a manifest **immutable**, so the
         * table has no such column. Nothing updates a manifest row — a new
         * revision is a new row.
         */
        DB::table('project_version_manifests')->insert([
            'id' => $id,
            'organisation_id' => $this->organisation->id,
            'project_version_id' => $version->id,
            'revision' => 1,
            'mounts_json' => json_encode([], JSON_THROW_ON_ERROR),
            'nav_json' => null,
            'xref_json' => null,
            'created_at' => Carbon::now()->format('Y-m-d H:i:s.v'),
        ]);

        return $id;
    }

    /** @param  list<array<string, mixed>>  $nodes */
    private function navigationFor(ProjectVersion $version, array $nodes): void
    {
        /*
         * `{"nodes": …}`, which is the shape §8.7.6's spliced navigation is
         * stored in and the one `ManifestReader::navigation()` reads. Not
         * a bare array: the column carries a document with room for the
         * splice's own metadata.
         */
        DB::table('project_version_manifests')
            ->where('id', $version->published_manifest_id)
            ->update(['nav_json' => json_encode(['nodes' => $nodes], JSON_THROW_ON_ERROR)]);
    }

    /**
     * C-02's fixture: a public version whose `/internal` pages need an
     * identity, with a navigation that names them three ways, regenerated on
     * one indexable mount.
     */
    private function pathRuledSite(): DomainMount
    {
        $version = $this->version('v1');
        $this->navigationFor($version, [
            ['title' => 'Getting started', 'href' => 'guide/'],
            ['title' => 'Runbook', 'href' => 'internal/runbook/'],
            ['title' => 'Internal notes', 'href' => 'internal-notes/'],
            ['title' => 'Internal', 'children' => [
                ['title' => 'On call', 'href' => 'internal/on-call/'],
            ]],
            // 🛑 A crawler resolves the dot segment and asks for internal/keys/.
            ['title' => 'Signing keys', 'href' => 'guide/%2e%2e/internal/keys/'],
        ]);

        /** @var ReaderPolicies $policies */
        $policies = app(ReaderPolicies::class);
        $policies->createFor($this->project);

        $policies->addRule(
            $this->project,
            label: 'the internal runbooks',
            allow: true,
            requirement: ['leaf' => 'binding', 'driver' => 'oidc'],
            pathPatterns: ['/internal'],
            position: 10,
        );

        $policies->addRule(
            $this->project,
            label: 'everything else is public',
            allow: true,
            requirement: ['leaf' => 'public'],
            publicCacheMode: true,
            position: 20,
        );

        $mount = $this->mount('docs.example.test', indexable: true);

        $this->regenerateFromTheStoredProject();

        return $mount;
    }

    /** A rule ahead of the other two that admits everybody to `/internal`. */
    private function admitThePublicToInternal(): void
    {
        /** @var ReaderPolicies $policies */
        $policies = app(ReaderPolicies::class);

        $policies->addRule(
            $this->project,
            label: 'the runbooks are public after all',
            allow: true,
            requirement: ['leaf' => 'public'],
            pathPatterns: ['/internal'],
            position: 5,
        );

        $this->regenerateFromTheStoredProject();
    }

    /**
     * 🛑 Refreshed first. A policy write moves `authz_epoch`, which is part of
     * the policy's cache key, and a model holding the epoch it was created with
     * would be answered from the policy as it stood before the write.
     */
    private function regenerateFromTheStoredProject(): void
    {
        $this->project->refresh();

        app(GeneratedArtifacts::class)->regenerate($this->project);
    }

    private function mount(string $host, bool $indexable): DomainMount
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

        $mount = new DomainMount;
        $mount->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'domain_id' => $domain->id,
            'project_id' => $this->project->id,
            'path_prefix' => '',
            /*
             * 🛑 `is_indexable` is **not** set: §8.10.2 derives it from the
             * mode and §10.5 makes it a generated column, so MySQL refuses
             * a value for it. Choosing the mode is choosing indexability,
             * which is the requirement's own design — "Only the canonical
             * mount is indexable".
             */
            'mode' => $indexable ? 'canonical' : 'serve',
        ])->save();

        return $mount;
    }

    /**
     * 🛑 All four generated files, over **HTTP**, on both host shapes.
     *
     * What its absence cost: `GeneratedFileController` declared the filename
     * as a positional parameter, Laravel passes a route's **domain**
     * parameters before its path parameters, and both groups registering
     * these routes are domain-scoped — so every request for `robots.txt`,
     * `sitemap.xml`, `llms.txt` or `llms-full.txt` received the hostname in
     * `$docupGeneratedFile` and answered `generated.unknown_file`, on every
     * host.
     *
     * 🛑 **Tests that drive `GeneratedArtifacts` and the store directly cannot
     * catch that**: the written bytes were right. §8.11.6 is a requirement
     * about four *URLs*, and the only test that can check a URL is one that
     * asks for it. The ACME challenge path, swallowed by a domain route, was
     * the same gap in the same shape.
     */
    public function test_every_generated_file_is_served_over_http(): void
    {
        $custom = 'manual-'.bin2hex(random_bytes(3)).'.example.test';
        $mount = $this->mount($custom, indexable: true);

        $this->version('v2', listed: true, visibility: 'public');

        app(GeneratedArtifacts::class)->regenerate($this->project);

        foreach (GeneratedStore::FILES as $file) {
            $response = $this->getExactly('http://'.$custom.'/'.$file);

            $response->assertOk();
            $response->assertHeader(RejectNonCanonicalPath::RESOLVER_HEADER, 'generated.store');
        }

        /*
         * And on the default subdomain, which is the **other** domain-scoped
         * group and the one whose extra `{docupHostLabel}` parameter made the
         * positional read wrong. Two groups, two chances to get it wrong, so
         * both are asserted.
         */
        $label = 'sub-'.bin2hex(random_bytes(3));
        $apex = config('docup.origins.docs');
        $subdomain = $label.'.'.(is_string($apex) && $apex !== '' ? $apex : 'docup-docs.test');

        $default = new Domain;
        $default->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'host' => $subdomain,
            'kind' => 'default_subdomain',
            'state' => 'active',
            'verified_at' => Carbon::now(),
        ])->save();

        $second = new DomainMount;
        $second->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'domain_id' => $default->id,
            'project_id' => $this->project->id,
            'path_prefix' => '',
            'mode' => 'serve',
        ])->save();

        app(GeneratedArtifacts::class)->regenerate($this->project);

        Cache::flush();

        foreach (GeneratedStore::FILES as $file) {
            $this->getExactly('http://'.$subdomain.'/'.$file)->assertOk();
        }

        $this->assertNotSame((string) $mount->id, (string) $second->id);
    }

    /**
     * 🛑 And a documentation path that merely ends in one of the four names is
     * still served from the build.
     *
     * §8.11.6's route pattern cannot be constrained to mount prefixes, because
     * those are rows — so `/en/v2/sitemap.xml` matches the prefixed generated
     * route and the controller has to delegate it. A 404 here would make those
     * four filenames unservable from any build, for every project, for ever.
     */
    public function test_a_build_path_ending_in_a_generated_name_is_not_swallowed(): void
    {
        $custom = 'manual-'.bin2hex(random_bytes(3)).'.example.test';
        $this->mount($custom, indexable: true);

        $response = $this->getExactly('http://'.$custom.'/en/v2/sitemap.xml');

        /*
         * 404 because this fixture publishes no such file — but a 404 from the
         * **document** path, not `generated.unknown_file`. The resolver header
         * is what distinguishes "the build does not have it" from "the route
         * never reached the right controller", which is exactly the confusion
         * that hid the parameter defect. The status and the header's presence
         * are asserted too, because a 500 carries no resolver header at all,
         * and the comparison below would pass on one.
         */
        $response->assertNotFound();
        $this->assertNotNull($response->headers->get(RejectNonCanonicalPath::RESOLVER_HEADER));
        $this->assertNotSame(
            'generated.unknown_file',
            $response->headers->get(RejectNonCanonicalPath::RESOLVER_HEADER),
            'a documentation path must be delegated, not treated as a generated file',
        );
    }

    /**
     * 🛑 §8.12.21, RM-243: a project made members-only stops advertising its
     * pages on the next request, with no publish in between.
     *
     * If only a publish rebuilt these files, a project withdrawn on purpose
     * would keep listing every page URL and title to anyone for as long as
     * nobody published it again. The change goes through the real service, so
     * the rebuild is the one {@see Invalidation::bumpAuthz()}
     * schedules, not one this test performs.
     */
    public function test_a_project_made_private_stops_advertising_without_a_publish(): void
    {
        $custom = 'manual-'.bin2hex(random_bytes(3)).'.example.test';
        $this->mount($custom, indexable: true);
        $this->version('v2', listed: true, visibility: 'public');

        app(GeneratedArtifacts::class)->regenerate($this->project);

        // The control: before the change, the version is advertised.
        $this->assertStringContainsString('/en/v2/', $this->body($this->getExactly('http://'.$custom.'/sitemap.xml')));

        app(Projects::class)->setVisibility($this->project->refresh(), AccessLevel::Members);

        /*
         * The rebuild itself: the stored copies carry the epoch they were
         * built under, and it is the project's new one. An anonymous reader
         * is refused a members project's files before the copy is read, so
         * the absence below held with no rebuild scheduled at all
         * (RM-767, B64-1).
         */
        $this->assertSame(
            (int) DB::table('projects')->where('id', $this->project->id)->value('authz_epoch'),
            (int) DB::table('domain_mounts')->where('project_id', $this->project->id)->max('generated_authz_epoch'),
            'making the project private did not rebuild the files',
        );

        foreach (['sitemap.xml', 'llms.txt', 'llms-full.txt'] as $file) {
            $response = $this->getExactly('http://'.$custom.'/'.$file);

            $this->assertStringNotContainsString(
                AbuseCorpus::expect('reader-018'),
                $this->body($response),
                '🛑 reader-018: '.$file.' still advertises a version the project withdrew',
            );
        }
    }

    /**
     * 🛑 RM-243: each change to who may read rebuilds the files — a version
     * made private, and a reader policy written — through the services an
     * operator uses.
     */
    public function test_a_version_made_private_and_a_policy_write_each_rebuild_the_files(): void
    {
        $custom = 'manual-'.bin2hex(random_bytes(3)).'.example.test';
        $this->mount($custom, indexable: true);
        $kept = $this->version('v1', listed: true, visibility: 'public');
        $hidden = $this->version('v2', listed: true, visibility: 'public');

        app(GeneratedArtifacts::class)->regenerate($this->project);

        $this->assertStringContainsString('/en/v2/', $this->body($this->getExactly('http://'.$custom.'/sitemap.xml')));

        app(VersionOperations::class)->setVisibility($hidden, AccessLevel::Members);

        $afterPrivate = $this->getExactly('http://'.$custom.'/sitemap.xml');
        $afterPrivate->assertOk();
        $this->assertSame('generated.store', $afterPrivate->headers->get(RejectNonCanonicalPath::RESOLVER_HEADER), 'making a version private did not rebuild the files');
        $sitemap = $this->body($afterPrivate);

        $this->assertStringNotContainsString('/en/v2/', $sitemap, 'a version made private is still advertised');
        $this->assertStringContainsString('/en/'.$kept->slug.'/', $sitemap, 'the rebuild dropped more than it should');

        /** @var ReaderPolicies $policies */
        $policies = app(ReaderPolicies::class);
        $policies->createFor($this->project->refresh());
        $policies->addRule(
            $this->project,
            label: 'nothing is public any more',
            allow: true,
            requirement: ['leaf' => 'binding', 'driver' => 'oidc'],
        );

        // Rebuilt and served, not refused as stale (RM-767, B64-1).
        $rebuilt = $this->getExactly('http://'.$custom.'/sitemap.xml');
        $rebuilt->assertOk();
        $this->assertSame('generated.store', $rebuilt->headers->get(RejectNonCanonicalPath::RESOLVER_HEADER), 'a policy write did not rebuild the files');

        $this->assertStringNotContainsString(
            '/en/v1/',
            $this->body($rebuilt),
            'the rebuilt files still advertise a version the policy withdrew',
        );
    }

    /**
     * 🛑 RM-562 (§8.11.6): hiding a version rebuilds the files with no
     * publish. Hiding moved only the routing epoch, so sitemap.xml and
     * llms.txt went on listing the hidden version's pages to anyone until
     * somebody published.
     */
    public function test_hiding_a_version_rebuilds_the_files_without_a_publish(): void
    {
        $custom = 'hide-'.bin2hex(random_bytes(3)).'.example.test';
        $this->mount($custom, indexable: true);
        $kept = $this->version('v1', listed: true, visibility: 'public');
        $hidden = $this->version('v3-beta', listed: true, visibility: 'public');

        app(GeneratedArtifacts::class)->regenerate($this->project);
        $this->assertStringContainsString('/en/v3-beta/', $this->body($this->getExactly('http://'.$custom.'/sitemap.xml')));

        app(VersionOperations::class)->setListed($hidden, false);

        $sitemap = $this->body($this->getExactly('http://'.$custom.'/sitemap.xml'));
        $this->assertStringNotContainsString('/en/v3-beta/', $sitemap, '🛑 a hidden version is still advertised');
        $this->assertStringContainsString('/en/'.$kept->slug.'/', $sitemap);
    }

    /**
     * 🛑 RM-243's other half: a copy built under an older epoch is never
     * served, whether or not anything rebuilt it.
     *
     * The rebuild runs after the commit and can fail, and an upgraded
     * installation starts with copies stamped 0. This test moves the epoch the
     * way nothing in DocUp does — a bare `UPDATE`, so no rebuild is scheduled
     * — and asks for every file.
     */
    public function test_a_copy_built_under_an_older_view_is_refused(): void
    {
        $custom = 'manual-'.bin2hex(random_bytes(3)).'.example.test';
        $this->mount($custom, indexable: true);
        $this->version('v2', listed: true, visibility: 'public');

        app(GeneratedArtifacts::class)->regenerate($this->project);

        DB::table('projects')->where('id', $this->project->id)->update(['authz_epoch' => DB::raw('`authz_epoch` + 1')]);

        foreach (['sitemap.xml', 'llms.txt', 'llms-full.txt'] as $file) {
            $response = $this->getExactly('http://'.$custom.'/'.$file);

            $response->assertNotFound();
            $response->assertHeader(RejectNonCanonicalPath::RESOLVER_HEADER, 'generated.stale');
        }

        // robots.txt is never a 404, which a crawler reads as "crawl everything".
        $robots = $this->getExactly('http://'.$custom.'/robots.txt');

        $robots->assertOk();
        $robots->assertHeader(RejectNonCanonicalPath::RESOLVER_HEADER, 'generated.stale');
        $this->assertStringNotContainsString('Sitemap:', $this->body($robots));

        /*
         * And the upgrade path: `docup:generated-files` is what an installation
         * runs to rebuild copies the migration left unstamped, and it makes
         * this one current again. A project it cannot find is a failure, not
         * a silent success.
         */
        /** @var PendingCommand $rebuild */
        $rebuild = $this->artisan('docup:generated-files', ['--project' => (string) $this->project->slug]);
        $rebuild->assertSuccessful()->run();

        $this->getExactly('http://'.$custom.'/sitemap.xml')
            ->assertOk()
            ->assertHeader(RejectNonCanonicalPath::RESOLVER_HEADER, 'generated.store');

        /** @var PendingCommand $unknown */
        $unknown = $this->artisan('docup:generated-files', ['--project' => 'no-such-project-'.bin2hex(random_bytes(3))]);
        $unknown->assertFailed()->run();
    }

    /** @param  TestResponse<Response>  $response */
    private function body(TestResponse $response): string
    {
        $content = $response->getContent();

        return $content === false ? '' : $content;
    }

    /**
     * A GET that preserves the path exactly, as the serving tests use.
     *
     * @return TestResponse<Response>
     */
    private function getExactly(string $url): TestResponse
    {
        return TestResponse::fromBaseResponse(
            $this->app->handle(Request::create($url, 'GET')),
        );
    }
}
