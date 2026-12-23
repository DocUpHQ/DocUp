<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Addons;

use App\Access\ReaderPolicies;
use App\Addons\AddonsContract;
use App\Artifacts\Publisher;
use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\User;
use App\Readers\Grants\Grant;
use App\Readers\ReaderCookies;
use App\Readers\ReaderSessions;
use App\Support\Uuid;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\AbuseCorpus;
use Tests\Support\ArchiveWriter;
use Tests\TestCase;

/**
 * 🛑 §8.12.9's flyout, through the real `/_/addons` endpoint (C-02).
 *
 * > "Path-scoped rules MUST be documented as **best-effort**: search, sitemap,
 * > `llms.txt`, flyout and manifests are filtered […]"
 *
 * The payload is authorised for the page being read, and it names other pages:
 * the version's whole navigation tree, and "this page, in that version" for
 * every version in the flyout. Each is decided page by page: decided once for
 * the payload, a reader allowed one page was handed the title and URL of each
 * page a path rule refused them.
 *
 * The fixture is one public project with two versions holding the same four
 * pages, and one policy: `/internal` needs an identity **in `v2` only**, and
 * everything else is public. The version scope is what lets one fixture prove
 * both halves — the navigation of `v2`, read from a page `v2` serves, and the
 * flyout's link to `v2` from a page `v1` serves.
 *
 * Every refusal has two controls beside it: the pages the rule does not cover
 * are still there, and a reader with a session — who satisfies the rule — gets
 * what the anonymous reader did not.
 */
final class PathRulePayloadTest extends TestCase
{
    use DatabaseTransactions;

    private OrganisationContext $context;

    private Organisation $organisation;

    private Project $project;

    private string $host;

    private string $domainId;

    private string $fixtures;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('artifacts');
        Cache::flush();

        $this->fixtures = sys_get_temp_dir().'/docup-path-rule-'.getmypid();

        if (! is_dir($this->fixtures)) {
            mkdir($this->fixtures, 0o755, true);
        }

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $slug = 'path-rule-'.bin2hex(random_bytes(3));
        $this->host = $slug.'.'.$this->docsApex();

        $this->organisation = Organisation::query()->create([
            'name' => 'Path Rule Co',
            'slug' => 'path-rule-'.bin2hex(random_bytes(4)),
        ]);

        $this->context->for($this->organisation->id);

        $this->project = Project::query()->create([
            'slug' => $slug,
            'name' => 'Partly guarded',
            'visibility' => 'public',
        ]);

        $v1 = $this->publishedVersion('v1');
        $this->publishedVersion('v2');

        $this->project->forceFill(['default_version_id' => $v1->id])->save();

        $this->giveTheProjectADefaultSubdomain();
        $this->guardInternalInV2();

        /*
         * The navigation is written into the published manifests, and
         * `ManifestReader` caches a manifest's navigation for ever because a
         * manifest is immutable — so the cache goes after the write.
         */
        Cache::flush();
    }

    protected function tearDown(): void
    {
        $this->context->forget();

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
     * 🛑 The navigation tree loses every page the reader may not open.
     *
     * Three spellings of a protected page are in the tree: a page, a section
     * holding nothing else, and a link whose dot segment a browser resolves
     * into `/internal/`. All three go, and the section goes with its only page
     * because its label would be all that was left of it.
     */
    public function test_the_navigation_omits_a_page_a_path_rule_refuses_the_reader(): void
    {
        $anonymous = $this->navigationOf($this->payload('/en/v2/guide/'));

        foreach ($this->linksIn($anonymous) as $link) {
            $this->assertStringNotContainsString(
                AbuseCorpus::expect('reader-016'),
                '/'.$link,
                '🛑 reader-016: the payload names a page the path rule refuses this reader',
            );
        }

        // The control: the pages the rule does not cover stay, in order.
        $this->assertSame(['Guide', 'Internal notes'], $this->labelsIn($anonymous));

        // And the rule is the reason: a reader with a session gets the whole tree.
        $member = $this->navigationOf($this->payload('/en/v2/guide/', $this->asMember()));

        $this->assertSame(
            ['Guide', 'Runbook', 'Internal notes', 'Internal', 'On call', 'Signing keys'],
            $this->labelsIn($member),
        );
    }

    /**
     * 🛑 The offline formats are listed only to a reader the download would
     * admit. A rule opened `/guide/` to everybody and kept the rest for
     * members, and the anonymous reader of `/guide/` was offered the whole
     * version's PDF at an address that refused them (RM-795, B29-11).
     */
    public function test_the_offline_formats_are_listed_only_to_a_reader_who_may_download_them(): void
    {
        $version = new ProjectVersion;
        $version->forceFill([
            'organisation_id' => $this->organisation->id, 'project_id' => $this->project->id, 'slug' => 'v3', 'kind' => 'release',
            'language' => 'en', 'visibility' => 'public', 'listed' => true, 'active' => true, 'ref_name' => 'v3', 'ref_kind' => 'tag',
        ])->save();

        $writer = (new ArchiveWriter)
            ->add('html/index.html', "<!doctype html><html><head></head><body>v3</body></html>\n")
            ->add('html/guide/index.html', "<!doctype html><html><head></head><body>v3 guide</body></html>\n")
            ->add('pdf/v3.pdf', "%PDF-1.4\n%%EOF\n");
        app(Publisher::class)->publishUpload($version, $writer->toTarGz($this->fixtures.'/v3-'.bin2hex(random_bytes(3)).'.tar.gz'));

        $policy = DB::table('reader_policies')->where('project_id', $this->project->id)->value('id');
        DB::table('reader_policy_rules')->where('policy_id', $policy)->increment('position', 10);

        /** @var ReaderPolicies $policies */
        $policies = app(ReaderPolicies::class);
        $policies->addRule($this->project, label: 'the guide of v3 is public', allow: true, requirement: ['leaf' => 'public'], versionSlugs: ['v3'], pathPatterns: ['/guide'], position: 1);
        $policies->addRule($this->project, label: 'the rest of v3 is for members', allow: true, requirement: ['leaf' => 'binding', 'driver' => 'oidc'], versionSlugs: ['v3'], position: 2);
        Cache::flush();

        $this->assertSame([], $this->payload('/en/v3/guide/')['downloads'] ?? null, '🛑 a reader the download refuses was offered it');
        $this->assertNotSame([], $this->payload('/en/v3/guide/', $this->asMember())['downloads'] ?? [], 'a member was not offered the download');
    }

    /**
     * 🛑 The flyout links this page in another version only where the reader
     * may open it there.
     *
     * The page exists in both versions and the rule covers it in `v2` alone,
     * so the anonymous reader reading it in `v1` was allowed to — and was then
     * told by the flyout that `v2` has it too, at an address that refuses
     * them. `v2`'s entry now falls back to its root, which is what the flyout
     * already does for a page a version does not have.
     */
    public function test_the_flyout_links_another_versions_page_only_where_the_reader_may_read_it(): void
    {
        $anonymous = $this->payload('/en/v1/internal/runbook/');
        $v2 = $this->flyoutEntry($anonymous, 'v2');

        $this->assertSame(
            AbuseCorpus::expect('reader-017'),
            $v2['href'],
            '🛑 reader-017: the flyout links a page of v2 the path rule refuses this reader',
        );
        $this->assertFalse($v2['page_exists'], 'a refused copy is reported absent, so nothing says it is there');

        // The control: the page being read is still this page, in this version.
        $v1 = $this->flyoutEntry($anonymous, 'v1');

        $this->assertSame('/en/v1/internal/runbook/', $v1['href']);
        $this->assertTrue($v1['page_exists']);

        // And a page the rule does not cover is still linked across versions.
        $this->assertSame('/en/v2/guide/', $this->flyoutEntry($this->payload('/en/v1/guide/'), 'v2')['href']);

        // And the rule is the reason: a reader with a session is linked to v2's copy.
        $member = $this->flyoutEntry($this->payload('/en/v1/internal/runbook/', $this->asMember()), 'v2');

        $this->assertSame('/en/v2/internal/runbook/', $member['href']);
        $this->assertTrue($member['page_exists']);
    }

    /**
     * The page is one decision and the list of versions is many. The list is
     * recorded with one write, however many versions it holds (RM-302), and
     * each version is still recorded (§8.22.2).
     */
    public function test_the_versions_the_menu_lists_are_recorded_in_one_write(): void
    {
        $this->publishedVersion('v3');
        Cache::flush();
        $writes = 0;

        DB::listen(static function (QueryExecuted $query) use (&$writes): void {
            $writes += (int) str_contains(strtolower($query->sql), 'insert into `access_decisions`');
        });

        $this->payload('/en/v1/guide/');

        $this->assertSame(2, $writes, 'one for the page, and one for the list');
        $this->assertSame(3, DB::table('access_decisions')
            ->where('project_id', Uuid::toBytes($this->project->id))
            ->distinct()
            ->count('version_id'));
    }

    // --------------------------------------------------------------- helpers

    /**
     * One `/_/addons` request for a page, through the whole kernel.
     *
     * @param  array<string, string>  $cookies
     * @return array<string, mixed>
     */
    private function payload(string $page, array $cookies = []): array
    {
        $request = Request::create(
            'https://'.$this->host.AddonsContract::PATH.'?path='.urlencode($page),
            'GET',
            [],
            $cookies,
            [],
            ['REMOTE_ADDR' => '127.0.0.1'],
        );

        /** @var TestResponse<Response> $response */
        $response = TestResponse::fromBaseResponse($this->app->handle($request));
        $response->assertOk();

        $payload = json_decode((string) $response->getContent(), true);
        $this->assertIsArray($payload);

        /** @var array<string, mixed> $payload */
        return $payload;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return list<mixed>
     */
    private function navigationOf(array $payload): array
    {
        $navigation = $payload['navigation'] ?? null;
        $this->assertIsArray($navigation, 'the payload carries no navigation');

        return array_values($navigation);
    }

    /**
     * One version's flyout entry.
     *
     * @param  array<string, mixed>  $payload
     * @return array{href: string, page_exists: bool}
     */
    private function flyoutEntry(array $payload, string $slug): array
    {
        $flyout = $payload['flyout'] ?? null;
        $this->assertIsArray($flyout);

        $versions = $flyout['versions'] ?? null;
        $this->assertIsArray($versions);

        foreach ($versions as $entry) {
            if (! is_array($entry) || ($entry['slug'] ?? null) !== $slug) {
                continue;
            }

            $href = $entry['href'] ?? null;
            $exists = $entry['page_exists'] ?? null;

            $this->assertIsString($href);
            $this->assertIsBool($exists);

            return ['href' => $href, 'page_exists' => $exists];
        }

        $this->fail('the flyout does not list '.$slug);
    }

    /**
     * Every label in a navigation tree, depth first.
     *
     * @param  array<array-key, mixed>  $nodes
     * @return list<string>
     */
    private function labelsIn(array $nodes): array
    {
        $labels = [];

        foreach ($nodes as $node) {
            if (! is_array($node)) {
                continue;
            }

            $label = $node['label'] ?? null;
            $children = $node['children'] ?? null;

            if (is_string($label)) {
                $labels[] = $label;
            }

            if (is_array($children)) {
                array_push($labels, ...$this->labelsIn($children));
            }
        }

        return $labels;
    }

    /**
     * Every link in a navigation tree, at any depth.
     *
     * @param  array<array-key, mixed>  $nodes
     * @return list<string>
     */
    private function linksIn(array $nodes): array
    {
        $links = [];

        foreach ($nodes as $node) {
            if (! is_array($node)) {
                continue;
            }

            $href = $node['href'] ?? null;
            $children = $node['children'] ?? null;

            if (is_string($href)) {
                $links[] = $href;
            }

            if (is_array($children)) {
                array_push($links, ...$this->linksIn($children));
            }
        }

        return $links;
    }

    /**
     * A listed, public version holding the same four pages as every other,
     * published through the real publisher, with a navigation naming them.
     */
    private function publishedVersion(string $slug): ProjectVersion
    {
        $version = new ProjectVersion;
        $version->forceFill([
            'organisation_id' => $this->organisation->id,
            'project_id' => $this->project->id,
            'slug' => $slug,
            'kind' => 'release',
            'language' => 'en',
            'visibility' => 'public',
            'listed' => true,
            'active' => true,
            'ref_name' => $slug,
            'ref_kind' => 'tag',
        ])->save();

        $writer = new ArchiveWriter;

        foreach (['', 'guide/', 'internal/runbook/', 'internal-notes/'] as $page) {
            $writer->add('html/'.$page.'index.html', "<!doctype html><html><head></head><body>{$slug} {$page}</body></html>\n");
        }

        /** @var Publisher $publisher */
        $publisher = app(Publisher::class);
        $publisher->publishUpload($version, $writer->toTarGz($this->fixtures.'/'.$slug.'-'.bin2hex(random_bytes(3)).'.tar.gz'));

        $version->refresh();

        /*
         * The shape `Publisher` stores §8.7.6's spliced tree in, with
         * `NavNode`'s keys. Written by hand because an uploaded tree carries no
         * `.docup.yaml` fragment for the planner to splice.
         */
        DB::table('project_version_manifests')
            ->where('id', $version->published_manifest_id)
            ->update(['nav_json' => json_encode([
                'schema' => 'docup.version-nav/1',
                'nodes' => [
                    ['label' => 'Guide', 'href' => 'guide/'],
                    ['label' => 'Runbook', 'href' => 'internal/runbook/'],
                    ['label' => 'Internal notes', 'href' => 'internal-notes/'],
                    ['label' => 'Internal', 'children' => [
                        ['label' => 'On call', 'href' => 'internal/on-call/'],
                    ]],
                    // 🛑 A browser resolves the dot segment and asks for internal/keys/.
                    ['label' => 'Signing keys', 'href' => 'guide/%2e%2e/internal/keys/'],
                ],
            ], JSON_THROW_ON_ERROR)]);

        return $version;
    }

    /** `/internal` needs an identity in `v2`; everything else is public. */
    private function guardInternalInV2(): void
    {
        /** @var ReaderPolicies $policies */
        $policies = app(ReaderPolicies::class);
        $policies->createFor($this->project);

        $policies->addRule(
            $this->project,
            label: 'the internal runbooks of v2',
            allow: true,
            requirement: ['leaf' => 'binding', 'driver' => 'oidc'],
            versionSlugs: ['v2'],
            pathPatterns: ['/internal'],
        );

        $policies->addRule(
            $this->project,
            label: 'everything else is public',
            allow: true,
            requirement: ['leaf' => 'public'],
            publicCacheMode: true,
        );
    }

    /**
     * A reader session for an organisation member, as a cookie jar.
     *
     * Established after the policy is written, because the session carries the
     * project's epoch and a policy write moves it.
     *
     * @return array<string, string>
     */
    private function asMember(): array
    {
        $project = Project::query()->findOrFail($this->project->id);
        $user = User::query()->create([
            'name' => 'Member',
            'email' => 'm-'.bin2hex(random_bytes(5)).'@example.com',
            'password' => 'x',
        ]);

        DB::table('role_assignments')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'subject_type' => 'user',
            'subject_id' => $user->id,
            'scope_type' => 'organisation',
            'scope_id' => $this->organisation->id,
            'role' => Role::OrgMember->value,
            'source' => 'manual',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $established = app(ReaderSessions::class)->establish(
            project: $project,
            domainId: $this->domainId,
            subject: $user,
            combinedEpoch: Grant::combinedEpoch(
                (int) $project->authz_epoch,
                (int) $project->identity_epoch,
                (int) $project->permission_epoch,
            ),
        );

        return [ReaderCookies::SESSION => (string) $established['handle']];
    }

    private function docsApex(): string
    {
        $apex = config('docup.origins.docs');

        return is_string($apex) && $apex !== '' ? $apex : 'docup-docs.test';
    }

    private function giveTheProjectADefaultSubdomain(): void
    {
        $this->domainId = Uuid::v7();

        DB::table('domains')->insert([
            'id' => $this->domainId,
            'organisation_id' => $this->organisation->id,
            'host' => $this->host,
            'kind' => 'default_subdomain',
            'state' => 'active',
            'verified_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('domain_mounts')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'domain_id' => $this->domainId,
            'project_id' => $this->project->id,
            'path_prefix' => '',
            'mode' => 'canonical',
            'mount_exposure' => 'inherit',
            'position' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
