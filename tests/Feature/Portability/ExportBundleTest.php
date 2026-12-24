<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Portability;

use App\Access\ReaderPolicies;
use App\Artifacts\ArtifactStore;
use App\Artifacts\FileManifest;
use App\Auth\AccessLevel;
use App\Auth\OrganisationContext;
use App\Collections\Collections;
use App\Domains\DefaultSubdomain;
use App\Domains\Domains;
use App\Models\Build;
use App\Models\Component;
use App\Models\Domain;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Portability\BundleExporter;
use App\Portability\BundleFormat;
use App\Portability\BundleImporter;
use App\Portability\BundleOptions;
use App\Portability\BundleReader;
use App\Portability\ImportReport;
use App\Portability\PortabilityRefused;
use App\Portability\PortabilityRejection;
use App\Portability\StaticExporter;
use App\Projects\ProjectRefused;
use App\Projects\ProjectRejection;
use App\Projects\Projects;
use App\Redirects\RedirectKind;
use App\Redirects\Redirects;
use App\Support\Uuid;
use App\Tls\PermittedHosts;
use App\Versions\DefaultVersionPointer;
use App\Versions\VersioningScheme;
use App\Versions\VersionOperations;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\Support\AbuseCorpus;
use Tests\TestCase;

/**
 * §8.21.3's portable bundle, §8.21.4's exit path, and §17's 🛑 exit criterion.
 *
 * > "🛑 `docup:export --static` produces a browsable HTML tree that works with
 * > no DocUp present."
 *
 * "Works with no DocUp present" is checked the only way it can be: the test
 * reads the written files off the filesystem and follows the links in them,
 * without the application resolving anything.
 */
final class ExportBundleTest extends TestCase
{
    use DatabaseTransactions;

    private Organisation $organisation;

    private Project $project;

    private Component $component;

    private VersionOperations $versions;

    private string $scratch;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('artifacts');
        Cache::flush();

        app(OrganisationContext::class)->spanAllOrganisations();

        $this->organisation = Organisation::query()->create([
            'name' => 'Leaving Co',
            'slug' => 'leave-'.bin2hex(random_bytes(4)),
        ]);

        app(OrganisationContext::class)->for($this->organisation->id);

        $this->component = Component::query()->create([
            'key' => 'leave-'.bin2hex(random_bytes(3)),
            'name' => 'Leaving',
            'min_access' => 'public',
        ]);

        $this->versions = app(VersionOperations::class);

        $this->project = (new Projects)->create(
            organisationId: $this->organisation->id,
            slug: 'handbook',
            name: 'Handbook',
            // 🛑 Public explicitly. `Projects::create()` defaults to
            // `members`, and §8.21.4's tree refuses a non-public version — so a
            // fixture taking the default would exercise only the skip path and
            // read as if the exporter were broken.
            visibility: AccessLevel::Public,
            versioningScheme: VersioningScheme::LangAndVersion,
        );

        $this->scratch = sys_get_temp_dir().'/docup-p34-'.bin2hex(random_bytes(6));

        mkdir($this->scratch, 0o755, true);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->scratch);

        app(OrganisationContext::class)->forget();

        parent::tearDown();
    }

    // ------------------------------------------------ §8.21.3 the bundle

    public function test_a_bundle_carries_the_metadata_the_specification_names(): void
    {
        $stable = $this->publishedVersion('stable');
        (new DefaultVersionPointer)->set($this->project, $stable);

        (new Redirects)->create($this->project, RedirectKind::VersionAgnostic, '/old.html', '/new.html');
        (new Redirects)->create($this->project, RedirectKind::CleanUrl, '/', '/');

        $descriptor = $this->exporter()->export($this->project->fresh() ?? $this->project, $this->scratch);

        $this->assertSame(BundleFormat::VERSION, $descriptor['format']);
        $this->assertSame('handbook', $descriptor['project']);
        $this->assertTrue($descriptor['includes_artifacts']);

        $projects = $this->bundleRows('projects.json');
        $this->assertSame('handbook', $projects[0]['slug']);
        $this->assertSame('lang_and_version', $projects[0]['versioning_scheme']);
        $this->assertSame('stable', $projects[0]['default_version'], 'the pointer travels as a slug');

        $this->assertCount(1, $this->bundleRows('versions.json'));
        $this->assertCount(2, $this->bundleRows('redirects.json'));
    }

    public function test_the_artifacts_travel_at_the_paths_a_reader_sees(): void
    {
        $this->publishedVersion('stable', ['html/index.html', 'html/guide/index.html', 'pdf/handbook.pdf']);

        $this->exporter()->export($this->project, $this->scratch);

        $root = $this->scratch.'/'.BundleFormat::ARTIFACT_DIR.'/en/stable';

        $this->assertFileExists($root.'/index.html', 'the html/ format directory is stripped');
        $this->assertFileExists($root.'/guide/index.html');
        $this->assertFileExists($root.'/pdf/handbook.pdf', 'offline formats keep their own directory');
        $this->assertFileDoesNotExist($root.'/html/index.html');
    }

    /**
     * 🛑 §8.10.4: proof of control precedes any byte served for a custom host.
     * A bundle is a file somebody can mail, so it must carry no proof.
     */
    public function test_a_domain_travels_as_a_claim_with_no_proof_in_it(): void
    {
        $this->publishedVersion('stable');

        $domain = (new Domains)->add($this->organisation->id, 'docs.leaving.example');
        DB::table('domains')->where('id', $domain->id)->update(['state' => 'active', 'verified_at' => now()]);
        (new Domains)->mount($domain->fresh() ?? $domain, $this->project);

        $this->exporter()->export($this->project, $this->scratch);

        $rows = $this->bundleRows('domains.json');

        $this->assertCount(1, $rows);
        $this->assertSame('docs.leaving.example', $rows[0]['host']);
        $this->assertSame('unverified_claim', $rows[0]['state']);

        $encoded = (string) file_get_contents($this->scratch.'/domains.json');

        $this->assertStringNotContainsString('verified_at', $encoded);
        $this->assertStringNotContainsString('verification_token', $encoded);
    }

    public function test_a_default_subdomain_is_not_exported(): void
    {
        $this->publishedVersion('stable');

        (new DefaultSubdomain)->ensureFor($this->project);

        $this->exporter()->export($this->project, $this->scratch);

        $this->assertSame([], $this->bundleRows('domains.json'), 'it names this installation\'s apex, not theirs');
    }

    public function test_the_digest_file_covers_every_other_file(): void
    {
        $this->publishedVersion('stable', ['html/index.html']);

        $this->exporter()->export($this->project, $this->scratch);

        $this->assertSame([], (new BundleReader($this->scratch))->mismatchedDigests());

        file_put_contents($this->scratch.'/'.BundleFormat::ARTIFACT_DIR.'/en/stable/index.html', 'tampered');

        $this->assertSame(
            [BundleFormat::ARTIFACT_DIR.'/en/stable/index.html'],
            (new BundleReader($this->scratch))->mismatchedDigests(),
        );
    }

    /**
     * 🛑 A digest line may not climb out of the bundle (§8.21.3).
     *
     * The digest file is the one part of a bundle whose paths are followed
     * without ever having been a `bundle.json` row, so it is the natural way
     * in: `hash_file()` on a traversing path reads whatever it resolves to,
     * and the reply says whether it matched. §8.4 refuses a traversing entry
     * at ingest, but a bundle never passes through the ingestor — so this is
     * the only line of defence on this path, not a second one.
     */
    public function test_a_digest_line_that_climbs_out_of_the_bundle_is_refused(): void
    {
        $this->publishedVersion('stable', ['html/index.html']);

        $this->exporter()->export($this->project, $this->scratch);

        file_put_contents(
            $this->scratch.'/'.BundleFormat::DIGESTS,
            str_repeat('0', 64).'  ../../../etc/passwd'."\n",
        );

        try {
            (new BundleReader($this->scratch))->mismatchedDigests();
            $this->fail('a traversing digest line must be refused, not resolved and reported as a mismatch');
        } catch (PortabilityRefused $refused) {
            $this->assertSame(PortabilityRejection::BundleMalformed->identifier(), $refused->identifier());
            $this->assertStringContainsString('may not traverse', $refused->getMessage());
        }
    }

    /**
     * 🛑 A damaged bundle is not read at all until the check is waived.
     *
     * The check sits before the first row rather than after the last, because
     * an import that got halfway is worse than one that never started: the
     * JSON parses, the project appears, and the truncation surfaces when a
     * reader opens half a page. `--skip-digest-check` is the deliberate way
     * past it and says so in the output.
     */
    /**
     * 🛑 A bundle with no MANIFEST.sha256 is refused, not read as matching. A
     * copy that stopped part way lost it with some artifacts, and imported
     * what was left without a word (RM-804, B33-21).
     */
    public function test_a_bundle_without_its_digest_file_is_refused(): void
    {
        $this->publishedVersion('stable', ['html/index.html']);
        $this->exporter()->export($this->project, $this->scratch);
        unlink($this->scratch.'/'.BundleFormat::DIGESTS);

        $output = new BufferedOutput;

        $this->assertSame(1, Artisan::call('docup:import', [
            'from' => $this->scratch,
            '--organisation' => $this->receiver()->slug,
        ], $output));
        $this->assertStringContainsString('bundle_malformed', $output->fetch());
    }

    /**
     * 🛑 A file the build lists and the store does not have is named, and the
     * export fails. It was skipped, and the export reported success (RM-804,
     * B33-22).
     */
    public function test_a_file_missing_from_the_store_is_named_and_fails_the_export(): void
    {
        $version = $this->publishedVersion('stable', ['html/index.html', 'html/guide.html']);
        $build = Build::query()->where('project_version_id', $version->id)->sole();
        $store = app(ArtifactStore::class);
        Storage::disk('artifacts')->delete($store->keyFor($build->id, 'html/guide.html'));
        Cache::flush();

        $descriptor = $this->exporter()->export($this->project, $this->scratch);

        $this->assertSame(['en/stable/guide.html'], $descriptor['missing_files']);
        $this->assertSame(1, $descriptor['artifact_files'], 'the file the store had is still exported');
    }

    public function test_a_tampered_bundle_is_not_imported_until_the_check_is_waived(): void
    {
        $this->publishedVersion('stable', ['html/index.html']);

        $this->exporter()->export($this->project, $this->scratch);

        file_put_contents(
            $this->scratch.'/'.BundleFormat::ARTIFACT_DIR.'/en/stable/index.html',
            'half a file',
        );

        $receiver = Organisation::query()->create([
            'name' => 'Receiving Co',
            'slug' => 'recv-'.bin2hex(random_bytes(4)),
        ]);

        /*
         * 🛑 `Artisan::call()` with a buffered output rather than
         * `$this->artisan()`, the convention `PolicyLinterTest` documents:
         * the latter is typed `PendingCommand|int`, which Larastan refuses a
         * method call on, and its mocked output also swallows the report this
         * test is asserting about.
         */
        $damaged = new BufferedOutput;

        $this->assertSame(1, Artisan::call('docup:import', [
            'from' => $this->scratch,
            '--organisation' => $receiver->slug,
            '--commit' => true,
        ], $damaged));

        $this->assertStringContainsString('MANIFEST.sha256', $damaged->fetch());

        $this->assertNull(
            Project::query()->where('organisation_id', $receiver->id)->where('slug', 'handbook')->first(),
            'the damaged bundle must not have been read at all',
        );

        $waived = new BufferedOutput;

        // Exit 1 because the public project arrives members, which needs a person (RM-678).
        $this->assertSame(1, Artisan::call('docup:import', [
            'from' => $this->scratch,
            '--organisation' => $receiver->slug,
            '--skip-digest-check' => true,
            '--commit' => true,
        ], $waived));

        $printed = $waived->fetch();
        $this->assertStringContainsString('COMMITTED', $printed);
        $this->assertStringContainsString('was public and arrived members', $printed);

        $this->assertInstanceOf(
            Project::class,
            Project::query()->where('organisation_id', $receiver->id)->where('slug', 'handbook')->first(),
            'and waiving the check deliberately must still work',
        );
    }

    public function test_writing_a_bundle_over_somebody_elses_directory_is_refused(): void
    {
        file_put_contents($this->scratch.'/not-ours.txt', 'a real file somebody cares about');

        try {
            $this->exporter()->export($this->project, $this->scratch);
            $this->fail('a non-empty directory with no bundle in it must be refused');
        } catch (PortabilityRefused $refused) {
            $this->assertSame(PortabilityRejection::DestinationUnusable->identifier(), $refused->identifier());
        }

        $this->assertStringEqualsFile($this->scratch.'/not-ours.txt', 'a real file somebody cares about');
    }

    // --------------------------------------------- §8.21.3 reading it back

    public function test_a_bundle_reads_back_into_another_organisation(): void
    {
        $stable = $this->publishedVersion('stable');
        $this->publishedVersion('1.0');
        (new DefaultVersionPointer)->set($this->project, $stable);
        (new Redirects)->create($this->project, RedirectKind::Exact, '/en/0.9/x.html', '/en/stable/x.html');

        $this->exporter()->export($this->project->fresh() ?? $this->project, $this->scratch);

        $receiver = Organisation::query()->create([
            'name' => 'Receiving Co',
            'slug' => 'recv-'.bin2hex(random_bytes(4)),
        ]);

        app(OrganisationContext::class)->for($receiver->id);

        $report = app(BundleImporter::class)->import(
            $receiver,
            $this->scratch,
            new BundleOptions(dryRun: false),
        );

        $restored = Project::query()
            ->where('organisation_id', $receiver->id)
            ->where('slug', 'handbook')
            ->first();

        $this->assertInstanceOf(Project::class, $restored);
        $this->assertSame('lang_and_version', $restored->getAttribute('versioning_scheme'));

        $slugs = ProjectVersion::query()
            ->where('project_id', $restored->id)
            ->orderBy('slug')
            ->pluck('slug')
            ->all();

        $this->assertSame(['1.0', 'stable'], $slugs);

        $pointed = ProjectVersion::query()->whereKey($restored->default_version_id)->first();
        $this->assertInstanceOf(ProjectVersion::class, $pointed);
        $this->assertSame('stable', $pointed->slug);

        $this->assertSame(1, DB::table('redirect_rules')->where('project_id', $restored->id)->count());

        /*
         * 🛑 The restored project is re-keyed, which is §8.21.3's default.
         * The same id in two organisations is a primary-key collision, and
         * the common case for a bundle is a copy beside the original.
         */
        $this->assertNotSame($this->project->id, $restored->id);
    }

    /**
     * 🛑 §8.10.4: proof precedes any certificate or byte served for a custom
     * hostname (RM-258). A `default_subdomain` or `preview` host needs none,
     * because it is under this installation's own apex, so a bundle row
     * giving either kind to a host of its choosing made that host
     * certificate-eligible on import. No export writes one: the row is
     * claimed as `custom`, pending, and the report names it.
     */
    public function test_a_bundle_row_cannot_choose_a_kind_that_skips_proof(): void
    {
        $this->exporter()->export($this->project, $this->scratch);

        $stated = ['docs.someone-else.example' => 'default_subdomain', 'preview.someone-else.example' => 'preview'];

        $this->rewriteRows('domains.json', static fn (): array => array_map(
            static fn (string $host, string $kind): array => ['host' => $host, 'kind' => $kind, 'path_prefix' => '', 'state' => 'unverified_claim'],
            array_keys($stated),
            $stated,
        ));

        $receiver = $this->receiver();
        $report = app(BundleImporter::class)->import($receiver, $this->scratch, new BundleOptions(dryRun: false));

        foreach ($stated as $host => $kind) {
            $domain = Domain::query()->where('host', $host)->first();

            $this->assertInstanceOf(Domain::class, $domain, $host);
            $this->assertSame(['custom', 'pending'], [$domain->kind, $domain->state], $host);
            $this->assertNull(app(PermittedHosts::class)->idFor($host), $host.' was offered a certificate with no proof');
            $this->assertStringContainsString('called this host a '.$kind, implode(' ', $this->findings($report, $host)));
        }
    }

    /**
     * A bundle's hosts are claimed once, however many projects it carries
     * (RM-258). `domains.json` is the bundle's, and a pass per project
     * claimed every host again: two pending rows and two tokens for one
     * hostname.
     */
    public function test_a_bundle_claims_each_host_once_however_many_projects_it_carries(): void
    {
        $this->exporter()->export($this->project, $this->scratch);

        $this->rewriteRows('domains.json', static fn (): array => [
            ['host' => 'docs.twice.example', 'kind' => 'custom', 'path_prefix' => '', 'state' => 'unverified_claim'],
        ]);
        $this->rewriteRows('projects.json', static fn (array $rows): array => [$rows[0], ['slug' => 'handbook-two'] + $rows[0]]);

        $receiver = $this->receiver();
        app(BundleImporter::class)->import($receiver, $this->scratch, new BundleOptions(dryRun: false));

        $this->assertSame(2, Project::query()->whereIn('slug', ['handbook', 'handbook-two'])->count(), 'both projects arrived');
        $this->assertSame(1, Domain::query()->where('host', 'docs.twice.example')->count());
    }

    /**
     * A host the project may not have is reported, and that project is not
     * imported (RM-253): §8.10.9 keeps a released host from every other
     * organisation for 90 days, and a project imported with no host would
     * have no URL.
     */
    public function test_a_project_whose_host_is_refused_is_reported_and_not_imported(): void
    {
        $this->exporter()->export($this->project, $this->scratch);

        $host = (string) (new DefaultSubdomain)->hostFor($this->project);
        (new Domains)->release(Domain::query()->where('host', $host)->firstOrFail());

        $receiver = $this->receiver();
        $report = app(BundleImporter::class)->import($receiver, $this->scratch, new BundleOptions(dryRun: false));

        $this->assertContains('not imported: domain.tombstoned', $this->findings($report, 'handbook'));
        $this->assertNull(Project::query()->where('slug', 'handbook')->first());
    }

    public function test_the_restored_versions_are_empty_and_the_report_says_so(): void
    {
        $this->publishedVersion('stable', ['html/index.html']);

        $this->exporter()->export($this->project, $this->scratch);

        $receiver = Organisation::query()->create([
            'name' => 'Receiving Co',
            'slug' => 'recv-'.bin2hex(random_bytes(4)),
        ]);

        app(OrganisationContext::class)->for($receiver->id);

        $report = app(BundleImporter::class)->import($receiver, $this->scratch, new BundleOptions(dryRun: false));

        $facts = $report->projects();

        $this->assertStringContainsString(
            'ArtifactIngestor',
            is_string($facts[0]['artifacts'] ?? null) ? $facts[0]['artifacts'] : '',
            '§4.3 makes the ingestor the sole writer of a published manifest, so a bundle cannot restore bytes',
        );
    }

    /** 🛑 `--preserve-ids` means these identifiers or none. */
    public function test_preserving_ids_refuses_rather_than_overwriting(): void
    {
        $this->publishedVersion('stable');

        $this->exporter()->export($this->project, $this->scratch);

        $receiver = Organisation::query()->create([
            'name' => 'Receiving Co',
            'slug' => 'recv-'.bin2hex(random_bytes(4)),
        ]);

        app(OrganisationContext::class)->for($receiver->id);

        try {
            app(BundleImporter::class)->import(
                $receiver,
                $this->scratch,
                new BundleOptions(dryRun: false, preserveIds: true),
            );
            $this->fail('the exported project id is still present, so preserving it must refuse');
        } catch (PortabilityRefused $refused) {
            $this->assertSame(PortabilityRejection::IdentifierCollision->identifier(), $refused->identifier());
        }

        $this->assertNull(
            Project::query()->where('organisation_id', $receiver->id)->where('slug', 'handbook')->first(),
            'and it rolls the whole import back rather than leaving half of one',
        );
    }

    /**
     * 🛑 RM-675 (§8.21.3): `--preserve-ids` works on the installation it exists
     * for, one where the project is gone. The row is born with its id: changing
     * the key afterwards failed, because the default subdomain already pointed
     * at the fresh one and MySQL refuses to change a parent key with children.
     */
    public function test_preserving_ids_restores_a_project_that_is_gone(): void
    {
        config()->set('docup.origins.docs', 'https://docs.example.test');
        $stable = $this->publishedVersion('stable');
        $this->exporter()->export($this->project, $this->scratch);
        $projectId = (string) $this->project->id;
        $versionId = (string) $stable->id;

        DB::table('domains')->where('organisation_id', $this->organisation->id)->delete();
        DB::table('projects')->where('id', $projectId)->delete();

        app(BundleImporter::class)->import(
            $this->organisation,
            $this->scratch,
            new BundleOptions(dryRun: false, preserveIds: true),
        );

        $restored = Project::query()->where('organisation_id', $this->organisation->id)->where('slug', 'handbook')->first();
        $this->assertInstanceOf(Project::class, $restored, 'the project was not imported');
        $this->assertSame(Uuid::toText($projectId), Uuid::toText((string) $restored->id), '🛑 the project was re-keyed');
        $this->assertSame(1, DB::table('project_versions')->where('id', $versionId)->where('project_id', $projectId)->count(), '🛑 the version was re-keyed');
        $this->assertSame(1, DB::table('domain_mounts')->where('project_id', $projectId)->count(), 'its default subdomain does not point at the preserved id');
    }

    public function test_a_bundle_of_an_unknown_format_is_refused_before_a_row_is_read(): void
    {
        $this->publishedVersion('stable');
        $this->exporter()->export($this->project, $this->scratch);

        file_put_contents(
            $this->scratch.'/'.BundleFormat::DESCRIPTOR,
            (string) json_encode(['format' => '99', 'project' => 'handbook']),
        );

        try {
            (new BundleReader($this->scratch))->descriptor();
            $this->fail('a format this DocUp does not read must be refused');
        } catch (PortabilityRefused $refused) {
            $this->assertSame(PortabilityRejection::BundleUnsupported->identifier(), $refused->identifier());
            $this->assertStringContainsString('format 99', $refused->getMessage());
        }
    }

    public function test_a_directory_with_no_descriptor_is_not_a_bundle(): void
    {
        try {
            new BundleReader($this->scratch);
            $this->fail('an empty directory is not a bundle');
        } catch (PortabilityRefused $refused) {
            $this->assertSame(PortabilityRejection::BundleMalformed->identifier(), $refused->identifier());
        }
    }

    // ----------------------------------- 🛑 §8.21.4 the static exit path

    public function test_the_static_tree_is_browsable_with_no_docup_present(): void
    {
        $this->publishedVersion('stable', ['html/index.html', 'html/guide/index.html']);

        $manifest = app(StaticExporter::class)->export([$this->project], $this->scratch);

        // The root index, reachable by opening a file.
        $this->assertFileExists($this->scratch.'/index.html');

        $index = (string) file_get_contents($this->scratch.'/index.html');

        $this->assertStringContainsString('handbook/en/stable/index.html', $index);

        /*
         * 🛑 Every link in the root index resolves on the filesystem. This is
         * the exit criterion, and it is the assertion that would have failed
         * if the tree were laid out at anything other than §7.3's paths.
         */
        preg_match_all('/href="([^"]+)"/', $index, $matches);

        $this->assertNotSame([], $matches[1], 'the index must link to something');

        foreach ($matches[1] as $href) {
            $this->assertFileExists($this->scratch.'/'.$href, $href.' is linked and absent');
        }

        $this->assertSame('static', $manifest['kind']);
        $this->assertSame([], $manifest['skipped_non_public']);
    }

    public function test_the_static_tree_follows_the_projects_versioning_scheme(): void
    {
        $single = (new Projects)->create(
            organisationId: $this->organisation->id,
            slug: 'onepager',
            name: 'One Pager',
            visibility: AccessLevel::Public,
            versioningScheme: VersioningScheme::SingleVersion,
        );

        $version = $this->versions->create(project: $single, slug: 'latest');
        $this->versions->setVisibility($version, AccessLevel::Public);
        $this->publish($version, ['html/index.html']);

        app(StaticExporter::class)->export([$single], $this->scratch);

        $this->assertFileExists(
            $this->scratch.'/onepager/index.html',
            'a single_version project has no version segment (§8.6.9)',
        );
        $this->assertFileDoesNotExist($this->scratch.'/onepager/en/latest/index.html');
    }

    /**
     * 🛑 The worst thing this phase could ship: a static tree that flattened
     * a restricted version into a folder anybody with the archive can read.
     */
    /**
     * 🛑 RM-637 (§8.21.4): exporting again into the same directory removes
     * what has since been withdrawn. A version made private stayed in a
     * published mirror, and the new digests listed it. A file somebody else
     * put there stays.
     */
    public function test_a_re_export_removes_a_version_withdrawn_since(): void
    {
        $this->publishedVersion('stable', ['html/index.html']);
        $later = $this->publishedVersion('internal', ['html/index.html']);

        app(StaticExporter::class)->export([$this->project], $this->scratch);
        $this->assertFileExists($this->scratch.'/handbook/en/internal/index.html');
        file_put_contents($this->scratch.'/handbook/NOTES.txt', 'an operator\'s own file');

        DB::table('project_versions')->where('id', $later->id)->update(['visibility' => 'restricted']);
        app(StaticExporter::class)->export([$this->project], $this->scratch);

        $this->assertFileDoesNotExist($this->scratch.'/handbook/en/internal/index.html', '🛑 a withdrawn version stayed in the mirror');
        $this->assertStringNotContainsString('en/internal/', (string) file_get_contents($this->scratch.'/MANIFEST.sha256'));
        $this->assertFileExists($this->scratch.'/handbook/en/stable/index.html');
        $this->assertFileExists($this->scratch.'/handbook/NOTES.txt');
    }

    /**
     * 🛑 RM-672 (§8.20.1): neither export holds a pull-request preview. A
     * preview of a public project is public and active, and the static tree
     * published an outside contributor's build beside the real documentation.
     */
    public function test_neither_export_holds_a_pull_request_preview(): void
    {
        $this->publishedVersion('stable');
        // Created under another slug, then made the preview `pr-41` it stands for: the operations refuse that reserved slug.
        $preview = $this->publishedVersion('contributor');
        DB::table('project_versions')->where('id', $preview->id)->update(['kind' => 'preview', 'slug' => 'pr-41']);

        app(StaticExporter::class)->export([$this->project], $this->scratch);
        $this->assertFileExists($this->scratch.'/handbook/en/stable/index.html');
        $this->assertDirectoryDoesNotExist($this->scratch.'/handbook/en/pr-41', '🛑 a preview was published in the static tree');

        $bundle = $this->scratch.'/bundle';
        mkdir($bundle);
        $this->exporter()->export($this->project->fresh() ?? $this->project, $bundle);
        $this->assertStringNotContainsString('pr-41', (string) file_get_contents($bundle.'/versions.json'), '🛑 a preview went into the bundle');
    }

    public function test_a_non_public_version_is_skipped_and_named(): void
    {
        $public = $this->publishedVersion('stable', ['html/index.html']);
        $private = $this->publishedVersion('internal', ['html/index.html']);

        DB::table('project_versions')->where('id', $private->id)->update(['visibility' => 'restricted']);

        $manifest = app(StaticExporter::class)->export([$this->project], $this->scratch);

        $this->assertFileExists($this->scratch.'/handbook/en/'.$public->slug.'/index.html');
        $this->assertFileDoesNotExist($this->scratch.'/handbook/en/internal/index.html');

        $this->assertSame(['handbook/en/internal'], $manifest['skipped_non_public']);
        $this->assertFalse($manifest['includes_private']);
    }

    /**
     * 🛑 §8.21.4, §8.12.9 (RM-434), abuse corpus `portability-010`: a page an access
     * rule protects is not written into a folder that protects nothing.
     *
     * The version's root is open, and one directory needs a sign-in. The
     * export asked about the root only.
     */
    public function test_a_page_a_path_rule_protects_is_left_out_and_named(): void
    {
        $this->publishedVersion('stable', ['html/index.html', 'html/guide/index.html', 'html/internal/index.html', 'html/internal/plan b.html']);

        $policies = app(ReaderPolicies::class);
        $policies->createFor($this->project);
        $policies->addRule($this->project, label: 'staff only', allow: true, requirement: ['leaf' => 'binding'], pathPatterns: ['/internal']);
        $policies->addRule($this->project, label: 'everybody', allow: true, requirement: ['leaf' => 'public']);
        $this->project->refresh();

        $manifest = app(StaticExporter::class)->export([$this->project], $this->scratch);

        $this->assertFileExists($this->scratch.'/handbook/en/stable/guide/index.html');
        $this->assertSame(AbuseCorpus::expect('portability-010'), is_dir($this->scratch.'/handbook/en/stable/internal') ? 'written' : 'not written');
        $this->assertSame(
            ['handbook/en/stable/internal/index.html', 'handbook/en/stable/internal/plan b.html'],
            $manifest['skipped_protected_paths'],
        );
        $this->assertSame([], $manifest['skipped_non_public']);
        $this->assertFalse($manifest['trees'][0]['public']);

        $this->removeTree($this->scratch);
        mkdir($this->scratch, 0o755, true);

        $everything = app(StaticExporter::class)->export([$this->project], $this->scratch, includePrivate: true);
        $this->assertFileExists($this->scratch.'/handbook/en/stable/internal/plan b.html');
        $this->assertSame([], $everything['skipped_protected_paths']);
    }

    /**
     * 🛑 §8.21.4 (RM-473): every component's pages leave, not only the
     * primary's, each under its own address.
     *
     * The primary has a page under `api/` as well. It is not served while a
     * component is mounted there, so it is not exported over the one that is.
     */
    public function test_every_mounted_component_is_exported_at_its_own_address(): void
    {
        $handbook = $this->publishedVersion('stable', ['html/index.html', 'html/api/old.html', 'pdf/handbook.pdf']);
        $reference = $this->publishedVersion('reference', ['html/index.html', 'html/users/index.html', 'pdf/reference.pdf']);
        $closed = $this->publishedVersion('closed', ['html/index.html']);

        $build = static fn (ProjectVersion $version): string => (string) json_decode(
            (string) DB::table('project_version_manifests')->where('id', $version->published_manifest_id)->value('mounts_json'),
            true,
        )['mounts'][0]['build_id'];

        DB::table('project_version_manifests')->where('id', $handbook->published_manifest_id)->update(['mounts_json' => json_encode(['mounts' => [
            ['mount_path' => '', 'build_id' => $build($handbook), 'is_primary' => true, 'min_access' => 'public'],
            ['mount_path' => 'api', 'build_id' => $build($reference), 'is_primary' => false, 'min_access' => 'public'],
            ['mount_path' => 'staff', 'build_id' => $build($closed), 'is_primary' => false, 'min_access' => 'members'],
        ]])]);
        Cache::flush();

        $manifest = app(StaticExporter::class)->export([$this->project], $this->scratch);
        $root = $this->scratch.'/handbook/en/stable/';

        $this->assertStringContainsString('html/users/index.html', (string) file_get_contents($root.'api/users/index.html'));
        $this->assertFileExists($root.'api/index.html');
        $this->assertFileExists($root.'pdf/handbook.pdf');
        $this->assertFileDoesNotExist($root.'pdf/reference.pdf', '§8.7.19: the offline formats are the primary component\'s');
        $this->assertFileDoesNotExist($root.'api/old.html', 'a page the mount hides is not one DocUp serves');
        $this->assertFileDoesNotExist($root.'staff/index.html', '🛑 §8.7.7: each component has its own level');
        $this->assertSame(['handbook/en/stable/staff/index.html'], $manifest['skipped_protected_paths']);

        /* The portable bundle carries the same files. */
        $this->assertContains('api/users/index.html', app(BundleExporter::class)->pathsOf($handbook));
        $this->assertContains('staff/index.html', app(BundleExporter::class)->pathsOf($handbook));
    }

    public function test_a_non_public_version_is_exported_only_when_asked_for_in_so_many_words(): void
    {
        $private = $this->publishedVersion('internal', ['html/index.html']);

        DB::table('project_versions')->where('id', $private->id)->update(['visibility' => 'restricted']);

        $manifest = app(StaticExporter::class)->export([$this->project], $this->scratch, includePrivate: true);

        $this->assertFileExists($this->scratch.'/handbook/en/internal/index.html');
        $this->assertTrue($manifest['includes_private']);
        $this->assertStringContainsString(
            'PRIVATE CONTENT IS INCLUDED',
            implode(' ', array_map(strval(...), $manifest['notes'])),
        );
    }

    /**
     * §8.11's rules need a server. The expressible ones go in `_redirects`,
     * which is what a leaving team's static host reads; the computed ones are
     * listed with the reason rather than approximated.
     */
    public function test_the_static_tree_carries_the_redirects_a_static_host_can_serve(): void
    {
        $this->publishedVersion('stable', ['html/index.html']);

        (new Redirects)->create($this->project, RedirectKind::VersionAgnostic, '/guides/:splat', '/how-to/:splat');
        (new Redirects)->create($this->project, RedirectKind::Exact, '/en/stable/old.html', '/en/stable/index.html');
        (new Redirects)->create($this->project, RedirectKind::CleanUrl, '/', '/');

        app(StaticExporter::class)->export([$this->project], $this->scratch);

        /*
         * 🛑 RM-676: one file at the root, which is the only one Netlify and
         * Cloudflare Pages read, and each line names a path in this tree.
         */
        $this->assertFileDoesNotExist($this->scratch.'/handbook/_redirects');
        $redirects = (string) file_get_contents($this->scratch.'/_redirects');

        $this->assertStringContainsString('/handbook/en/stable/guides/* /handbook/en/stable/how-to/:splat 301', $redirects);
        $this->assertStringContainsString('/handbook/en/stable/old.html /handbook/en/stable/index.html 301', $redirects);
        $this->assertStringNotContainsString('clean_url', $redirects);

        foreach (array_filter(explode("\n", $redirects), static fn (string $line): bool => $line !== '' && ! str_starts_with($line, '#')) as $line) {
            [$from, $to] = explode(' ', $line);
            $this->assertStringStartsWith('/handbook/en/stable/', $from, '🛑 a rule names no page of the exported tree');
            $this->assertStringStartsWith('/handbook/en/stable/', $to);

            if (! str_contains($to, ':splat')) {
                $this->assertFileExists($this->scratch.$to, '🛑 a rule sends readers to a file the tree does not have');
            }
        }

        $decoded = json_decode((string) file_get_contents($this->scratch.'/handbook/redirects.json'), true);

        $this->assertIsArray($decoded);
        $this->assertCount(1, $decoded['needs_a_server']);
        $this->assertStringContainsString(
            'computed per request',
            is_string($decoded['needs_a_server'][0]['reason'] ?? null)
                ? $decoded['needs_a_server'][0]['reason']
                : '',
        );
    }

    public function test_a_collection_member_keeps_its_projects_alias_in_the_bundle(): void
    {
        $this->publishedVersion('stable');
        (new DefaultSubdomain)->ensureFor($this->project);

        $child = (new Projects)->create(
            organisationId: $this->organisation->id,
            slug: 'handbook-cli',
            name: 'Handbook CLI',
            // Public like the parent: a member shares the parent's hostname,
            // and §8.10.20 refuses a second privacy level on it (L-09).
            visibility: AccessLevel::Public,
        );

        $collections = new Collections;
        $collection = $collections->create(
            organisationId: $this->organisation->id,
            slug: 'handbook',
            name: 'Handbook',
            parent: $this->project,
        );
        $collections->attach($collection, $child, 'cli');

        $this->exporter()->export($this->project, $this->scratch);

        $rows = $this->bundleRows('collections.json');

        $this->assertCount(1, $rows);
        $this->assertSame('projects', $rows[0]['prefix_convention']);
        $this->assertSame('cli', $rows[0]['members'][0]['alias']);
        $this->assertSame('handbook-cli', $rows[0]['members'][0]['project']);
    }

    /**
     * 🛑 RM-678 (§8.21.3): what the bundle carries arrives, or is named. A
     * project moved with a URL prefix, a version on manual publishing and a
     * collection it parents arrived at other URLs, publishing on its own, and
     * with no parent; its public visibility vanished without a word.
     */
    public function test_a_round_trip_restores_or_names_each_setting(): void
    {
        $stable = $this->publishedVersion('stable');
        $this->project->forceFill(['url_prefix' => 'platform'])->save();
        $stable->forceFill(['publish_mode' => 'manual'])->save();
        (new Collections)->create(
            organisationId: $this->organisation->id,
            slug: 'guides',
            name: 'Guides',
            parent: $this->project,
        );

        $this->exporter()->export($this->project, $this->scratch);
        $receiver = $this->receiver();
        $report = app(BundleImporter::class)->import($receiver, $this->scratch, new BundleOptions(dryRun: false));

        $project = Project::query()->where('organisation_id', $receiver->id)->where('slug', 'handbook')->firstOrFail();
        $this->assertSame('platform', $project->url_prefix, '🛑 the project arrived at other URLs');
        $this->assertSame('manual', ProjectVersion::query()->where('project_id', $project->id)->where('slug', 'stable')->value('publish_mode'), '🛑 the version arrived publishing on its own');
        $this->assertSame(
            Uuid::toText((string) $project->id),
            Uuid::toText((string) DB::table('collections')->where('organisation_id', $receiver->id)->where('slug', 'guides')->value('parent_project_id')),
            '🛑 the collection arrived with no parent',
        );

        $named = implode("\n", array_map(static fn (array $finding): string => $finding['subject'].': '.$finding['detail'], $report->findings()));
        $this->assertStringContainsString('handbook: was public and arrived members', $named, '🛑 a visibility the import did not apply went unmentioned');
    }

    /** RM-678: a prefix outside the segment grammar is refused, not stored as a routing input. */
    public function test_a_url_prefix_outside_the_grammar_is_refused(): void
    {
        foreach (['../x', 'a//b', '/lead', 'Upper', 'a?b', str_repeat('a', 101)] as $prefix) {
            try {
                (new Projects)->create(organisationId: $this->organisation->id, slug: 'p-'.bin2hex(random_bytes(3)), name: 'P', urlPrefix: $prefix, defaultSubdomain: false);
                $this->fail('the prefix '.$prefix.' was stored');
            } catch (ProjectRefused $refused) {
                $this->assertSame(ProjectRejection::SettingRefused, $refused->rejection);
            }
        }
    }

    // ------------------------------------------------------------ helpers

    /** A second organisation, made current as `docup:import --organisation` makes it. */
    private function receiver(): Organisation
    {
        $receiver = Organisation::query()->create([
            'name' => 'Receiving Co',
            'slug' => 'recv-'.bin2hex(random_bytes(4)),
        ]);

        app(OrganisationContext::class)->for($receiver->id);

        return $receiver;
    }

    /**
     * One of the bundle's row files, rewritten as somebody editing it would.
     * The importer does not read the digest file, and an editor who means it
     * rewrites that too.
     *
     * @param  \Closure(list<array<string, mixed>>): list<array<string, mixed>>  $change
     */
    private function rewriteRows(string $name, \Closure $change): void
    {
        file_put_contents(
            $this->scratch.'/'.$name,
            json_encode($change($this->bundleRows($name)), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        );
    }

    /** @return list<string> the details of the report's findings about one subject */
    private function findings(ImportReport $report, string $subject): array
    {
        $details = [];

        foreach ($report->findings() as $finding) {
            if ($finding['subject'] === $subject) {
                $details[] = $finding['detail'];
            }
        }

        return $details;
    }

    private function exporter(): BundleExporter
    {
        return app(BundleExporter::class);
    }

    /** @return list<array<string, mixed>> */
    private function bundleRows(string $name): array
    {
        return (new BundleReader($this->scratch))->rows($name);
    }

    /**
     * A version that an anonymous reader may read, with files published.
     *
     * 🛑 The widening is explicit, because `VersionOperations::create()`
     * deliberately does not take a level: §10.4 defaults a version to the
     * **strictest** one so that §8.2.10's kill switch stays the single switch,
     * and widening is its own call. A fixture that skipped this step would
     * make every §8.21.4 assertion a test of the skip path.
     *
     * @param  list<string>  $paths
     */
    private function publishedVersion(string $slug, array $paths = ['html/index.html']): ProjectVersion
    {
        $version = $this->versions->create(project: $this->project, slug: $slug);

        $this->versions->setVisibility($version, AccessLevel::Public);

        $this->publish($version, $paths);

        return $version->fresh() ?? $version;
    }

    /** @param  list<string>  $paths */
    private function publish(ProjectVersion $version, array $paths): void
    {
        $build = new Build;
        $build->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'project_version_id' => $version->id,
            'component_id' => $this->component->id,
            'content_key' => hash('sha256', 'leave:'.bin2hex(random_bytes(8))),
            'state' => 'published',
        ])->save();

        $manifestId = Uuid::v7();

        DB::table('project_version_manifests')->insert([
            'id' => $manifestId,
            'organisation_id' => $this->organisation->id,
            'project_version_id' => $version->id,
            'revision' => 1,
            'mounts_json' => (string) json_encode([
                // 🛑 `is_primary` explicitly: §8.7.19 treats an absent flag as
                // NOT primary, so a fixture omitting it exports nothing. And
                // `min_access`, as `Publisher` writes it: an absent ceiling
                // reads as `restricted`, and the export asks it (B-02).
                'mounts' => [['mount_path' => '', 'build_id' => $build->uuid, 'is_primary' => true, 'min_access' => 'public']],
            ]),
            'created_at' => now(),
        ]);

        $store = app(ArtifactStore::class);
        $manifest = new FileManifest;

        foreach ($paths as $path) {
            $body = '<!doctype html><title>'.$path.'</title>';

            $manifest->add($path, hash('sha256', $body), strlen($body));
            $store->put($store->keyFor($build->id, $path), $body);
        }

        $store->put($store->keyFor($build->id, 'manifest').'/manifest.json', $manifest->encode());

        $version->forceFill(['published' => true, 'published_manifest_id' => $manifestId])->save();

        Cache::flush();
    }

    private function removeTree(string $path): void
    {
        if (! is_dir($path)) {
            return;
        }

        $entries = scandir($path);

        foreach ($entries === false ? [] : array_diff($entries, ['.', '..']) as $entry) {
            $absolute = $path.'/'.$entry;

            is_dir($absolute) ? $this->removeTree($absolute) : @unlink($absolute);
        }

        @rmdir($path);
    }
}
