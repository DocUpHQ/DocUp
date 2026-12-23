<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Serving;

use App\Access\AccessReason;
use App\Access\PolicySimulator;
use App\Access\ReaderContext;
use App\Access\ReaderGate;
use App\Access\SimulatedIdentity;
use App\Addons\AddonsContract;
use App\Analytics\AnalyticsContract;
use App\Artifacts\Publisher;
use App\Auth\AccessLevel;
use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Builds\RunnerArtifact;
use App\Composition\Components;
use App\Composition\Mounts;
use App\Http\Controllers\Serving\DocumentController;
use App\Http\Middleware\RejectNonCanonicalPath;
use App\Models\Build;
use App\Models\Component;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\User;
use App\Portability\StaticExporter;
use App\Readers\Grants\Grant;
use App\Readers\ReaderCookies;
use App\Readers\ReaderSessions;
use App\Search\Indexer;
use App\Search\ScopeFact;
use App\Search\ScopeLevel;
use App\Search\SearchScopes;
use App\Seo\GeneratedArtifacts;
use App\Serving\ManifestReader;
use App\Serving\NotFoundChain;
use App\Serving\ReaderPages;
use App\Serving\RejectionReason;
use App\Serving\Resolver;
use App\Serving\RoutingSnapshotLoader;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Composition\MountPolicyTest;
use Tests\Support\AbuseCorpus;
use Tests\Support\ArchiveWriter;
use Tests\TestCase;

/**
 * 🛑 §8.7.7's ceiling, **re-evaluated on every request after mount matching**
 * — on the read side, over the real serving path.
 *
 * > "`components.min_access` MUST be a confidentiality **ceiling owned by the
 * > source**: validated when a mount is created, denormalised into the
 * > published manifest, and **re-evaluated on every request after mount
 * > matching**. … Without this, any project admin in the organisation can
 * > mount any component onto a public project — a declassification primitive
 * > in a product whose headline feature is per-project authentication."
 *
 * ## 🛑 What this file exists for, said plainly
 *
 * The clause had three parts and only two of them were built. The mount was
 * validated and the ceiling denormalised into `mounts_json`; `App\Serving\ManifestReader::loadMounts()` then rebuilt each
 * mount from three keys and **dropped `min_access`**, so
 * `DocumentController`'s `AccessLevel::tryFrom($row['min_access'] ?? '')` was
 * always `null` and the `if ($ceiling !== null)` block guarding the second
 * gate call never ran. The fifth conjunct of §12.3 was not weak; it was
 * unreachable. {@see MountPolicyTest} passes today
 * and always did, because it tests the write-time refusal and the snapshot —
 * never the read.
 *
 * ## 🛑 Why the fixture declassifies after publishing
 *
 * Mounting refuses a stricter component than its target can hold,
 * and `App\Composition\Mounts::assertPublishable()` re-checks that at publish.
 * So the only way a published manifest can carry a ceiling above its version's
 * visibility is for the visibility to move **after** publication — which
 * `ProjectVisibilityController` permits, bumping two epochs and re-validating
 * no mount, because the published manifest is immutable (§10.4) and there is
 * nothing there to re-validate. That is exactly the declassification §8.7.7
 * describes, and the read-time re-evaluation is the only defence left standing
 * at that point. Every test below starts from a `restricted` project and
 * version, mounts under that ceiling, publishes, and only then flips both to
 * `public`.
 */
final class ComponentCeilingServingTest extends TestCase
{
    use DatabaseTransactions;

    private OrganisationContext $context;

    private Organisation $organisation;

    private Project $project;

    private ProjectVersion $version;

    private Components $components;

    private Mounts $mounts;

    /** @var array<string, Component> */
    private array $parts = [];

    private string $host;

    /** @var string raw 16 bytes */
    private string $domainId;

    private string $fixtures;

    /** The user {@see self::asMember()} made last, for the simulator. */
    private ?User $member = null;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('artifacts');
        Cache::flush();

        $this->fixtures = sys_get_temp_dir().'/docup-ceiling-'.getmypid();

        if (! is_dir($this->fixtures)) {
            mkdir($this->fixtures, 0o755, true);
        }

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $slug = 'ceiling-'.bin2hex(random_bytes(3));
        $this->host = $slug.'.'.$this->docsApex();

        $this->organisation = Organisation::query()->create([
            'name' => 'Ceiling Co',
            'slug' => 'ceiling-'.bin2hex(random_bytes(4)),
        ]);

        $this->context->for($this->organisation->id);

        /*
         * 🛑 `restricted` to begin with, so the mounts below are legal. See the
         * class note: a ceiling above the target's visibility can only reach a
         * published manifest by the visibility moving afterwards.
         */
        $this->project = Project::query()->create([
            'slug' => $slug,
            'name' => 'Composed',
            'visibility' => AccessLevel::Restricted->value,
        ]);

        $this->version = new ProjectVersion;
        $this->version->forceFill([
            'organisation_id' => $this->organisation->id,
            'project_id' => $this->project->id,
            'slug' => 'v1',
            'kind' => 'channel',
            'language' => 'en',
            'visibility' => AccessLevel::Restricted->value,
        ])->save();

        $this->project->forceFill(['default_version_id' => $this->version->id])->save();

        $this->components = new Components;
        $this->mounts = new Mounts;

        $this->giveTheProjectADefaultSubdomain();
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

    // ------------------------------------------------- the manifest's own half

    /**
     * 🛑 The ceiling reaches the reader at all — the defect itself, asserted
     * on the one array the serving path reads it from.
     *
     * Named first and kept separate from the HTTP tests on purpose: when this
     * fails, every refusal below fails with it, and a reader of the output
     * should be told "the manifest no longer carries the ceiling" rather than
     * "a document 200s".
     *
     * 🛑 The key is read without a `??` fallback deliberately. The reader's
     * declared shape promises it, so Larastan rejects a loader that stops
     * emitting it and this test throws if one does anyway — two different
     * failures for the same regression, neither of them silent. A `?? null`
     * here would have been the third way to write the bug that caused all
     * this.
     */
    public function test_the_manifest_hands_every_mounts_ceiling_to_the_serving_path(): void
    {
        $this->composeThenDeclassify();

        $ceilings = [];

        foreach (app(ManifestReader::class)->mounts($this->manifestId()) as $mount) {
            $ceilings[$mount['mount_path']] = $mount['min_access'];
        }

        $this->assertSame(
            [
                '' => AccessLevel::Public->value,
                'internal' => AccessLevel::Restricted->value,
                'staff' => AccessLevel::Members->value,
            ],
            $ceilings,
            '🛑 §8.7.7: a reader that drops min_access makes the fifth conjunct of §12.3 dead code',
        );
    }

    /**
     * 🛑 And {@see ManifestReader::ceilingFor()} is the one place it is read,
     * answering per mount path.
     */
    public function test_the_reader_answers_the_ceiling_for_one_matched_mount(): void
    {
        $this->composeThenDeclassify();

        $reader = app(ManifestReader::class);
        $manifestId = $this->manifestId();

        $this->assertSame(AccessLevel::Public, $reader->ceilingFor($manifestId, ''));
        $this->assertSame(AccessLevel::Restricted, $reader->ceilingFor($manifestId, 'internal'));
        $this->assertSame(AccessLevel::Members, $reader->ceilingFor($manifestId, 'staff'));
    }

    // ------------------------------------------------------- the serving path

    /**
     * 🛑 The defect, over HTTP: a `restricted` component inside a public
     * version is not served to an anonymous reader.
     *
     * 🛑 **401, not 404, and that is §8.12.23 rather than a weakness.** Its
     * case (b) permits a challenge where "the resource's **existence is
     * already public**", and here the project and the version both are: they
     * are in the sitemap. `/_/composition` used to publish this very mount path
     * too, and no longer names it to a reader who may not read it (RM-254).
     * So the same answer `ReaderAuthorisationTest` asserts for a guarded path
     * in public content applies to a guarded *component* in public content.
     * §8.2.2's rule is about 403 against 404; the reader who is refused with a
     * **credential** gets that 404, in the next test.
     *
     * The control in the same breath is not decoration: without it this test
     * would pass against a build that refused the whole host.
     */
    public function test_a_restricted_component_is_not_served_to_an_anonymous_reader(): void
    {
        $this->composeThenDeclassify();

        // The control: the public component at the version root still serves.
        $this->read('/en/v1/')->assertOk();

        $refused = $this->read('/en/v1/internal/');

        $this->assertNotSame(
            200,
            $refused->getStatusCode(),
            '🛑 §8.7.7: a restricted component mounted inside a public version is a declassification',
        );

        $refused->assertStatus(401);
        $refused->assertHeader(ReaderGate::DECISION_HEADER, 'challenge:authentication_required');
        $refused->assertHeader('WWW-Authenticate', 'Bearer realm="docup", scope="docs:read"');

        /*
         * 🛑 §8.12.24, as amended: a permitted challenge to a
         * client that is not a browser navigation carries a problem document
         * — never the component's bytes, and never HTML. It used to be an
         * empty body, which told a script nothing about where to sign in.
         */
        $this->assertStringStartsWith('application/problem+json', (string) $refused->headers->get('Content-Type'));
        $problem = json_decode((string) $refused->getContent(), true);
        $this->assertIsArray($problem);
        $this->assertSame(401, $problem['status'] ?? null);
        $this->assertStringNotContainsString('<', (string) $refused->getContent());
    }

    /**
     * 🛑 §8.7.7 (RM-447), abuse corpus `composition-019`: a component tightened
     * **after** it was published is held to what it demands now.
     *
     * The manifest is immutable and still says `public`. While the project was
     * private nobody could tell; the day it was opened, everybody could read a
     * component whose owner had closed it. A rollback goes back to a manifest
     * that says the same, so it is asked too.
     */
    public function test_a_component_tightened_after_publishing_stays_closed_when_the_project_opens(): void
    {
        $this->parts['handbook'] = $this->makeComponent('handbook', AccessLevel::Public);
        $this->parts['partner'] = $this->makeComponent('partner', AccessLevel::Public);
        $this->mounts->attach($this->version, $this->parts['handbook'], '', isPrimary: true);
        $this->mounts->attach($this->version, $this->parts['partner'], 'partner', isPrimary: false);

        foreach ($this->parts as $component) {
            $this->buildFor($component);
        }

        $publisher = app(Publisher::class);
        $publisher->publishExistingBuild($this->version, $this->latestBuildOf($this->parts['handbook']));
        $publisher->publishExistingBuild($this->version->refresh(), $this->latestBuildOf($this->parts['handbook']));

        $epoch = (int) $this->project->refresh()->authz_epoch;
        $this->components->setMinAccess($this->parts['partner'], AccessLevel::Members);
        $this->assertGreaterThan($epoch, (int) $this->project->refresh()->authz_epoch, '§10.8: a tightened ceiling is an access change');

        $this->project->forceFill(['visibility' => AccessLevel::Public->value])->save();
        $this->version->forceFill(['visibility' => AccessLevel::Public->value])->save();
        Cache::flush();

        $refusal = (int) AbuseCorpus::expect('composition-019');

        $this->read('/en/v1/')->assertOk();
        $this->assertSame($refusal, $this->read('/en/v1/partner/')->getStatusCode(), '🛑 the manifest of the day it was published opened a component that is closed now');
        $this->read('/en/v1/partner/', $this->asMember())->assertOk();

        $publisher->rollback($this->version->refresh(), 'a bad release');
        Cache::flush();

        $this->read('/en/v1/')->assertOk();
        $this->assertSame($refusal, $this->read('/en/v1/partner/')->getStatusCode(), '🛑 a rollback opened it again');
    }

    /**
     * 🛑 And the refusal **names the ceiling** when the reader holds a
     * credential — which is the assertion that proves it was §8.7.7 and not
     * some other conjunct that refused.
     *
     * 🛑 404, per §8.2.2 and §8.12.23: a 403 would confirm the resource
     * exists, and the project's own `deny_status` is not permitted to override
     * that for anybody who has not satisfied the rule that names it.
     */
    public function test_a_restricted_component_refuses_a_member_and_names_the_ceiling(): void
    {
        $this->composeThenDeclassify();

        $refused = $this->read('/en/v1/internal/', $this->asMember());

        $refused->assertNotFound();
        $refused->assertHeader(ReaderGate::DECISION_HEADER, 'deny:component_min_access');
    }

    /**
     * 🛑 The mirror, so the fix is not "refuse everything": a `members`
     * component inside the same version is refused anonymously and **served**
     * to a member.
     *
     * A ceiling that refused the reader it was satisfied by would be
     * indistinguishable from the fix working, on every test above.
     */
    public function test_a_members_component_is_served_to_a_member(): void
    {
        $this->composeThenDeclassify();

        $this->assertNotSame(200, $this->read('/en/v1/staff/')->getStatusCode());

        $served = $this->read('/en/v1/staff/', $this->asMember());

        $served->assertOk();

        // 🛑 `by=binding`, not `by=session`: with no policy row the decision
        // reports the strongest leaf the reader actually holds, and §12.3 puts
        // a dashboard member's session at the `binding` rung.
        $served->assertHeader(ReaderGate::DECISION_HEADER, 'allow:allowed;by=binding');
    }

    // ------------------------------------------------ the surfaces beside it

    /**
     * 🛑 §8.12.23: a project set to `deny_status = 403` answers a reader who
     * has signed in, and is refused by the version, with the forbidden page
     * in the version's language. The ceiling's refusal above stays a 404
     * whatever the project says; this one is the project's to choose. The
     * refusal is never cacheable.
     */
    public function test_a_signed_in_reader_refused_by_the_version_gets_the_projects_403(): void
    {
        $this->composeThenDeclassify();
        DB::table('projects')->where('id', $this->project->id)->update(['deny_status' => '403']);
        $this->version->forceFill(['visibility' => AccessLevel::Restricted->value])->save();
        Cache::flush();

        $refused = $this->read('/en/v1/', $this->asMember());

        $refused->assertStatus(403)->assertHeader('Content-Type', 'text/html; charset=utf-8');
        $this->assertSame(ReaderPages::forbidden('en'), $refused->getContent());
        $refused->assertHeader(RejectNonCanonicalPath::RESOLVER_HEADER, 'access.'.AccessReason::VersionVisibility->value);
        $this->assertStringContainsString('no-store', (string) $refused->headers->get('Cache-Control'));
    }

    /**
     * 🛑 A file missing from a version whose existence is not public is the
     * concealed 404 even for a reader who may read that version. The build's
     * own 404 page is not served and the answer is the one an unknown host
     * gets; the log keeps the reason.
     */
    public function test_a_missing_file_in_a_members_version_is_concealed_from_a_member(): void
    {
        $this->composeThenDeclassify();
        $this->version->forceFill(['visibility' => AccessLevel::Members->value])->save();
        Cache::flush();
        $cookies = $this->asMember();
        $this->read('/en/v1/', $cookies)->assertOk();
        $log = Log::spy();

        $this->read('/en/v1/no-such-page.html', $cookies)
            ->assertNotFound()
            ->assertHeader(RejectNonCanonicalPath::RESOLVER_HEADER, NotFoundChain::HEADER_RULE);

        $log->shouldHaveReceived('debug')->withArgs(
            static fn (string $message, array $context = []): bool => $message === 'docup.serving.concealed'
                && ($context['reason'] ?? null) === 'file.no_match:'.RejectionReason::FileNotFound->value,
        )->once();
    }

    /**
     * 🛑 §8.8.4's soft landing serves a path the new manifest lacks from the
     * previous one, and never across a change of ceiling. Detaching a members
     * component leaves its files in the previous manifest, and inside the
     * window its paths now fall under the public primary: landing on them
     * would hand a members page to anyone. A mount that had no build in the
     * previous manifest has nothing to land on either.
     */
    public function test_a_soft_landing_never_crosses_a_change_of_ceiling(): void
    {
        $handbook = $this->makeComponent('handbook', AccessLevel::Public);
        $staff = $this->makeComponent('staff', AccessLevel::Members);
        $pending = $this->makeComponent('pending', AccessLevel::Public);
        $this->mounts->attach($this->version, $handbook, '', isPrimary: true);
        $staffMount = $this->mounts->attach($this->version, $staff, 'staff', isPrimary: false);
        $pendingMount = $this->mounts->attach($this->version, $pending, 'pending', isPrimary: false, isRequired: false);
        $this->buildFor($handbook);
        $this->buildFor($staff);
        app(Publisher::class)->publishExistingBuild($this->version, $this->latestBuildOf($handbook));
        // Declassified after composing, as composeThenDeclassify() does.
        $this->project->forceFill(['visibility' => AccessLevel::Public->value])->save();
        $this->version->forceFill(['visibility' => AccessLevel::Public->value])->save();
        Cache::flush();
        $this->read('/en/v1/staff/', $this->asMember())->assertOk();

        $this->mounts->detach($staffMount);
        $this->mounts->detach($pendingMount);
        $this->version->refresh();
        $this->assertTrue(app(Publisher::class)->publishExistingBuild($this->version, $this->latestBuildOf($handbook))->published);
        Cache::flush();

        $this->read('/en/v1/staff/')->assertNotFound();
        $this->read('/en/v1/pending/page.html')->assertNotFound();
        $this->read('/en/v1/')->assertOk();
    }

    /**
     * 🛑 §8.7.19's offline formats carry the **primary** mount's ceiling.
     *
     * A PDF is the whole version in one file, so a `restricted` primary
     * component on a project that was later declassified would hand over in
     * one request everything the document path now refuses page by page. This
     * endpoint authorised with four of §12.3's five inputs and found the
     * primary mount only afterwards, for §8.7.19's own reason — so the ceiling
     * was never asked for.
     */
    public function test_an_offline_download_applies_the_primary_mounts_ceiling(): void
    {
        $this->composeThenDeclassify(root: AccessLevel::Restricted);

        $refused = $this->read('/_/downloads/en/v1/pdf', $this->asMember());

        $refused->assertNotFound();
        $refused->assertHeader(ReaderGate::DECISION_HEADER, 'deny:component_min_access');
        $refused->assertHeader(
            RejectNonCanonicalPath::RESOLVER_HEADER,
            'access.'.AccessReason::ComponentMinAccess->value,
        );
    }

    /**
     * 🛑 The control for it: with a `public` primary component the same URL
     * gets past the gate and refuses for the ordinary reason.
     *
     * Without this, the test above would pass against a build that refused
     * every download — and "no downloads at all" is a regression that looks
     * exactly like a working ceiling.
     */
    public function test_an_offline_download_of_a_public_component_reaches_the_format_lookup(): void
    {
        $this->composeThenDeclassify();

        $this->read('/_/downloads/en/v1/pdf')
            ->assertNotFound()
            ->assertHeader(RejectNonCanonicalPath::RESOLVER_HEADER, 'download.format_not_built');
    }

    /**
     * 🛑 §8.15.2's "authorised identically to the HTML", for the analytics
     * beacon.
     *
     * The assertion is on the **presence** of the decision header rather than
     * its value, and deliberately: a refused beacon answers
     * {@see AnalyticsBeaconController::answer()} with no header at all, while
     * anything that got past the gate carries one — whatever the installation's
     * analytics settings then decide. So this distinguishes "refused" from
     * "permitted and then not recorded", without depending on whether
     * analytics is switched on.
     */
    public function test_the_analytics_beacon_applies_the_component_ceiling(): void
    {
        $this->composeThenDeclassify();

        $member = $this->asMember();

        $refused = $this->beacon('/en/v1/internal/', $member);

        $this->assertNull(
            $refused->headers->get(AnalyticsContract::DECISION_HEADER),
            '🛑 a reader refused the page must not be able to record a view of it',
        );

        // The control: the same reader, the same beacon, a path whose component
        // they may read.
        $this->assertNotNull(
            $this->beacon('/en/v1/', $member)->headers->get(AnalyticsContract::DECISION_HEADER),
        );
    }

    /**
     * 🛑 And for the addons payload, which carries the nav, the flyout and the
     * canonical locations of the page it is asked about.
     */
    public function test_the_addons_payload_applies_the_component_ceiling(): void
    {
        $this->composeThenDeclassify();

        $member = $this->asMember();

        $refused = $this->read(
            AddonsContract::PATH.'?path='.urlencode('/en/v1/internal/'),
            $member,
        );

        $refused->assertNotFound();
        $refused->assertHeader(DocumentController::NOTICE_HEADER, 'addons.denied');

        // The control, for the reason the downloads control gives.
        $this->read(AddonsContract::PATH.'?path='.urlencode('/en/v1/'), $member)->assertOk();
    }

    /**
     * 🛑 RM-296: the page data names no component the reader may not open, and
     * still names the ones they may.
     *
     * None of these components has a menu of its own, so each is a heading. The
     * second half stores the tree as it was published before headings had a
     * link: a name nothing can judge is left out, whoever it belongs to.
     */
    public function test_the_page_data_names_no_component_the_reader_may_not_open(): void
    {
        $this->composeThenDeclassify();

        $member = $this->asMember();
        $address = AddonsContract::PATH.'?path='.urlencode('/en/v1/');

        $everybody = [$this->parts['handbook']->key];
        $members = [$this->parts['handbook']->key, $this->parts['staff']->key];

        $this->assertSame($everybody, $this->navigationLabels($address, []));
        $this->assertSame($members, $this->navigationLabels($address, $member));

        // The cross-reference map is a name and an address for each.
        $this->assertEqualsCanonicalizing($everybody, array_keys((array) $this->read($address)->json('cross_references')));
        $this->assertEqualsCanonicalizing($members, array_keys((array) $this->read($address, $member)->json('cross_references')));

        DB::table('project_version_manifests')
            ->where('project_version_id', $this->version->id)
            ->update(['nav_json' => json_encode(['nodes' => [['label' => $this->parts['internal']->key]]])]);
        Cache::flush();

        $this->assertSame([], $this->navigationLabels($address, $member));
    }

    /**
     * @param  array<string, string>  $cookies
     * @return list<string>
     */
    private function navigationLabels(string $address, array $cookies): array
    {
        $response = $this->read($address, $cookies);
        $response->assertOk();

        $nodes = $response->json('navigation');
        $this->assertIsArray($nodes);

        $labels = array_map(static fn (mixed $node): string => is_array($node) && is_string($node['label'] ?? null) ? $node['label'] : '?', $nodes);
        sort($labels);

        return $labels;
    }

    /**
     * 🛑 A page named twice is decided and described as one page (ASVS 15.3.7).
     *
     * The danger is the two halves reading different values: a decision made
     * about the public page and an answer about the restricted one. So both
     * orders are asked, and neither says anything about the restricted page.
     */
    public function test_a_path_given_twice_is_authorised_and_answered_as_one(): void
    {
        $this->composeThenDeclassify();

        $member = $this->asMember();
        $public = 'path='.urlencode('/en/v1/');
        $restricted = 'path='.urlencode('/en/v1/internal/');

        $this->read(AddonsContract::PATH."?{$public}&{$restricted}", $member)->assertNotFound();

        $twice = $this->read(AddonsContract::PATH."?{$restricted}&{$public}", $member);
        $twice->assertOk();
        $this->assertStringNotContainsString('internal', (string) $twice->getContent());
    }

    /**
     * 🛑 S1-11's ceiling half: `/_/x/{component}` applies §8.7.7 too.
     *
     * The cross-reference namespace once made no decision at all, so it
     * told anyone where a `restricted` component was mounted inside a
     * declassified public version, and handed over its inventory if it had
     * one. The member case is the discriminating one, because
     * `deny:component_min_access` to a reader holding a credential can only
     * have come from the ceiling.
     */
    public function test_the_cross_reference_namespace_applies_the_component_ceiling(): void
    {
        $this->composeThenDeclassify();

        // The control: the public root component is still located.
        $this->read('/_/x/'.$this->parts['handbook']->key)->assertStatus(302);

        $anonymous = $this->read('/_/x/'.$this->parts['internal']->key);
        $page = $this->read('/en/v1/internal/');

        $this->assertSame(AbuseCorpus::expect('composition-008'), (string) $anonymous->getStatusCode());
        $this->assertSame($page->getStatusCode(), $anonymous->getStatusCode());
        $this->assertNull($anonymous->headers->get('Location'), 'a restricted component must not be located');

        $member = $this->read('/_/x/'.$this->parts['internal']->key, $this->asMember());

        $member->assertNotFound();
        $member->assertHeader(ReaderGate::DECISION_HEADER, 'deny:component_min_access');
    }

    /**
     * 🛑 And the map lists only what the reader may read, so a reader learns of
     * no component whose root they could not open (§8.12.21's "authorised
     * view"). The member sees the `members` component and still not the
     * `restricted` one.
     */
    public function test_the_cross_reference_map_lists_only_what_the_reader_may_read(): void
    {
        $this->composeThenDeclassify();

        $path = '/_/x/'.$this->parts['handbook']->key.'/_xref.json';

        $anonymous = $this->read($path);
        $anonymous->assertOk();

        /** @var array{components: array<string, mixed>} $seen */
        $seen = $anonymous->json();
        $this->assertSame([$this->parts['handbook']->key], array_keys($seen['components']));

        $member = $this->read($path, $this->asMember());
        $member->assertOk();

        /** @var array{components: array<string, mixed>} $seen */
        $seen = $member->json();
        $keys = array_keys($seen['components']);
        sort($keys);
        $expected = [$this->parts['handbook']->key, $this->parts['staff']->key];
        sort($expected);

        $this->assertSame($expected, $keys, 'a member is shown the members component and not the restricted one');
    }

    /**
     * 🛑 §9.4's `composition-007`: the edge's subrequest endpoint answers nobody.
     *
     * It once answered 204 for a restricted component inside a public version,
     * and nginx would have served the files on that answer alone. Tier B is
     * withdrawn (§8.12.13, RM-279). If `/_/authz` ever returns, it returns
     * through this test, with the ceiling to apply. The member is the control:
     * the same reader is let in to the public page by the document path.
     */
    public function test_the_withdrawn_subrequest_endpoint_answers_nobody(): void
    {
        $this->composeThenDeclassify();

        $member = $this->asMember();
        $this->assertSame(200, $this->read('/en/v1/', $member)->getStatusCode());

        foreach (['/en/v1/internal/', '/en/v1/'] as $document) {
            foreach ([$member, []] as $reader) {
                $answer = $this->read('/_/authz?uri='.urlencode($document), $reader);

                $this->assertSame(AbuseCorpus::expect('composition-007'), (string) $answer->getStatusCode(), $document);
            }
        }
    }

    // --------------------------------------------------------- failing closed

    /**
     * 🛑 An absent ceiling is the **strictest** one, never "no ceiling".
     *
     * The opposite default from `is_primary` beside it in the same reader, and
     * the asymmetry is deliberate: a missing `is_primary` must not promote an
     * arbitrary mount to the one that emits downloads, and a missing
     * `min_access` must not declassify a component. A truncated restore
     * therefore stops serving rather than serving unprotected — a 404 an
     * operator can act on.
     */
    public function test_a_mount_whose_ceiling_is_missing_from_the_manifest_fails_closed(): void
    {
        $this->composeThenDeclassify();

        // 🛑 The PUBLIC mount, so a pass cannot come from the content being
        // restricted anyway: what is under test is the default, not the value.
        $this->forgetCeilingOf('');

        /*
         * 🛑 The named refusal, not merely "not 200", and the distinction
         * is the whole value of this test.
         *
         * `assertNotSame(200, ...)` passed on a 500 as readily as on a 404 —
         * so the day a missing `min_access` reached
         * `AccessLevel::tryFrom(null)` and raised a `TypeError`, this test
         * would have gone on passing while reporting that the ceiling failed
         * closed. It does not: {@see ManifestReader::loadMounts()} normalises
         * an absent or unrecognised value to `restricted` before anything
         * reads it. Asserting the decision header is what holds it to that
         * rather than to any non-200, and it is the outcome
         * `composition-003` names.
         *
         * Both readers, because the ceiling is `restricted` and that is
         * above `members`: a member holding a credential is refused by the
         * ceiling and not by the absence of one, which is the direction a
         * loose assertion cannot distinguish.
         */
        $refusedToMember = $this->read('/en/v1/', $this->asMember());

        $refusedToMember->assertNotFound();
        // 🛑 BY the ceiling, not by crashing: `assertHeader()` takes no
        // message, so the reason is here rather than in a third argument
        // Laravel would ignore.
        $refusedToMember->assertHeader(ReaderGate::DECISION_HEADER, 'deny:component_min_access');

        /*
         * And anonymously it is a 401 challenge rather than a 404, because
         * the gate offers the credential before it judges the ceiling it
         * cannot yet evaluate — the same pair as
         * {@see self::test_a_restricted_component_is_not_served_to_an_anonymous_reader()}
         * one screen up. Asserted rather than left loose for the same reason
         * as above: 401 and 500 are both "not 200".
         */
        $refusedAnonymously = $this->read('/en/v1/');

        $refusedAnonymously->assertStatus(401);
        $refusedAnonymously->assertHeader(
            ReaderGate::DECISION_HEADER,
            'challenge:authentication_required',
        );
    }

    /**
     * 🛑 A composition cached before the ceiling was restored is never read
     * again.
     *
     * {@see ManifestReader} caches `mounts_json` with `rememberForever` against
     * an immutable manifest id, so an entry written by the build that dropped
     * `min_access` would otherwise be read by the build that needs it — for
     * ever. Combined with failing closed, that would 404 every composed
     * document on upgrade. The shape version in the key is what makes the old
     * entries unaddressable.
     *
     * The assertion is on the **public** mount, because that is the direction
     * that hurts: a stale three-key entry makes a public document fail closed.
     */
    public function test_a_composition_cached_before_the_ceiling_was_restored_is_not_read(): void
    {
        $this->composeThenDeclassify();

        $stale = [];

        foreach (app(ManifestReader::class)->mounts($this->manifestId()) as $mount) {
            // Exactly the shape the defective reader produced: the three keys
            // it kept, rebuilt rather than pruned so that a key added later
            // cannot survive here and make this test stop testing the old entry.
            $stale[] = [
                'mount_path' => $mount['mount_path'],
                'build_id' => $mount['build_id'],
                'is_primary' => $mount['is_primary'],
            ];
        }

        Cache::forever(
            'manifest:composition:'.bin2hex($this->manifestId()),
            ['mounts' => $stale, 'shadow_redirects' => []],
        );

        $this->read('/en/v1/')->assertOk();
        $this->assertNotSame(200, $this->read('/en/v1/internal/')->getStatusCode());
    }

    // ---------------------------------------------------------------- helpers

    /**
     * A component at the root, a `restricted` one at `internal` and a
     * `members` one at `staff` — published, and only then declassified.
     *
     * `$root` is the root component's own ceiling. It is `public` for every
     * test about a document path, so that the version root is a live control;
     * the downloads test raises it, because §8.7.19 gives offline formats to
     * the **primary** mount and the primary mount is the root one.
     */
    // ------------------------------------------------- B-02: every caller supplies it

    /**
     * 🛑 B-02: the policy simulator asks with the ceiling serving
     * applies.
     *
     * It once passed none, so for a page in a `restricted` component
     * it told an operator "allowed" while every real request was refused. The
     * member case discriminates: `deny:component_min_access` to a reader who
     * holds a credential can only have come from the ceiling.
     */
    public function test_the_policy_simulator_applies_the_component_ceiling(): void
    {
        $this->composeThenDeclassify();

        $member = $this->asMember();
        $live = $this->read('/en/v1/internal/', $member);
        $live->assertHeader(ReaderGate::DECISION_HEADER, 'deny:component_min_access');

        $this->context->for($this->organisation->id);
        $simulator = app(PolicySimulator::class);
        $answer = $simulator->simulate($this->project, SimulatedIdentity::member((string) $this->member?->id), $this->host, '/en/v1/internal/');

        $this->assertNotNull($answer->decision);
        $this->assertFalse($answer->decision->allowed, '🛑 the simulator allowed what serving refuses');
        $this->assertSame(AbuseCorpus::expect('composition-009'), $answer->decision->reason->value);
        $this->assertSame($live->headers->get(ReaderGate::DECISION_HEADER), $answer->decision->header());

        // And anonymously, where the live answer is a challenge rather than a denial.
        $anonymous = $simulator->simulate($this->project, SimulatedIdentity::anonymous(), $this->host, '/en/v1/internal/');
        $this->assertNotNull($anonymous->decision);
        $this->assertSame(
            $this->read('/en/v1/internal/')->headers->get(ReaderGate::DECISION_HEADER),
            $anonymous->decision->header(),
        );

        // The control: the public root is allowed by both.
        $root = $simulator->simulate($this->project, SimulatedIdentity::anonymous(), $this->host, '/en/v1/');
        $this->assertNotNull($root->decision);
        $this->assertTrue($root->decision->allowed);
    }

    /**
     * 🛑 B-02: search applies the ceiling, the case this suite was missing.
     *
     * Each mount's scope row carries its ceiling, and the gate call for each
     * version is made with it. An anonymous reader may search the public root
     * alone; a member may search the `members` component as well, and never
     * the `restricted` one.
     */
    public function test_search_applies_the_component_ceiling(): void
    {
        $this->composeThenDeclassify();
        app(Indexer::class)->indexProject($this->project);

        $this->assertSame(['handbook'], $this->searchableParts(ReaderContext::anonymous()));
        $this->assertSame(['handbook', 'staff'], $this->searchableParts(ReaderContext::member('member-subject')));
    }

    /**
     * 🛑 B-02: a scope row that carries no ceiling is read as `restricted`.
     *
     * A stored null reached the kernel as "no component", which skipped the
     * fifth conjunct. It is now read the way {@see ScopeLevel::fromStored()}
     * reads every lattice string, so with every row nulled nothing is
     * searchable below `restricted`, the public root included.
     */
    public function test_a_scope_row_without_a_ceiling_is_read_as_restricted(): void
    {
        $this->composeThenDeclassify();
        app(Indexer::class)->indexProject($this->project);

        // The control, on the same rows before they lose their ceiling.
        $this->assertSame(['handbook'], $this->searchableParts(ReaderContext::anonymous()));

        $nulled = DB::table('search_mount_scopes')->where('project_id', $this->project->id)->update(['min_access' => null]);
        $this->assertSame(3, $nulled);
        Cache::flush();

        $this->assertSame([], $this->searchableParts(ReaderContext::anonymous()));
        $this->assertSame([], $this->searchableParts(ReaderContext::member('member-subject')));
    }

    /**
     * 🛑 B-02: the index takes the ceiling from the published manifest, the
     * one source serving reads it from.
     *
     * The indexer read the live `component_mounts` row instead. A ceiling
     * loosened on that row after publishing — or a row removed — then reached
     * search while the manifest still served the mount under its old ceiling,
     * so search answered for it on four of §12.3's five conjuncts.
     */
    public function test_the_index_takes_the_ceiling_from_the_published_manifest(): void
    {
        $this->composeThenDeclassify();

        $loosened = DB::table('component_mounts')
            ->where('project_version_id', $this->version->id)
            ->where('mount_path', 'internal')
            ->update(['min_access_snapshot' => AccessLevel::Public->value]);
        $this->assertSame(1, $loosened);

        app(Indexer::class)->indexProject($this->project);

        $stored = DB::table('search_mount_scopes')
            ->where('project_id', $this->project->id)
            ->pluck('min_access')
            ->all();

        $this->assertNotContains(null, $stored, 'a scope row was indexed without a ceiling');
        $this->assertContains(AccessLevel::Restricted->value, $stored, 'the manifest\'s ceiling was not indexed');

        $parts = $this->searchableParts(ReaderContext::anonymous());

        /*
         * The corpus case before the exact list: asserted after it, the
         * `in_array` could only ever be false, and Larastan says so. Here it is
         * the case's own check, and the list below is the control.
         */
        $this->assertSame(
            AbuseCorpus::expect('composition-010'),
            in_array('internal', $parts, true) ? 'present_in_search_scope' : 'absent_from_search_scope',
        );
        $this->assertSame(['handbook'], $parts);
    }

    /**
     * 🛑 RM-254: `/_/composition` names only the components the reader may
     * read, each decided under its own ceiling, as the cross-reference map
     * decides its entries.
     *
     * It tested the visibility columns, and this version is public, so it
     * named the restricted component's key, ref and commit to anybody who
     * could reach the host. An anonymous reader is shown the public root, a
     * member the `members` component as well, and nobody the `restricted` one.
     */
    public function test_the_composition_names_only_the_components_the_reader_may_read(): void
    {
        $this->composeThenDeclassify();

        $anonymous = $this->composedParts($this->read('/_/composition'));

        /*
         * The corpus case before the exact list, for the reason the search
         * test above gives: asserted after it, the `in_array` could only be
         * false. The list is the control.
         */
        $this->assertSame(
            AbuseCorpus::expect('composition-015'),
            in_array('internal', $anonymous, true) ? 'present_in_composition' : 'absent_from_composition',
        );
        $this->assertSame(['handbook'], $anonymous);
        $this->assertSame(['handbook', 'staff'], $this->composedParts($this->read('/_/composition', $this->asMember())));
    }

    /**
     * 🛑 RM-254: a mount whose exposure narrows a public version keeps the
     * version's composition from a reader the mount refuses (§10.5).
     *
     * The columns still say public, which is all the endpoint used to read.
     * The anonymous reader now gets what the version root gives them, and a
     * member, whom the mount admits, gets the components the ceilings allow.
     */
    public function test_a_mount_that_narrows_the_version_keeps_its_composition_from_a_reader_it_refuses(): void
    {
        $this->composeThenDeclassify();

        DB::table('domain_mounts')
            ->where('domain_id', $this->domainId)
            ->update(['mount_exposure' => AccessLevel::Members->value]);
        Cache::flush();

        $page = $this->read('/en/v1/');
        $composition = $this->read('/_/composition');

        $this->assertSame(AbuseCorpus::expect('composition-016'), (string) $composition->getStatusCode());
        $this->assertSame($page->getStatusCode(), $composition->getStatusCode(), 'the composition answers as the version root does');

        foreach ($this->parts as $component) {
            $this->assertStringNotContainsString($component->key, (string) $composition->getContent());
        }

        /*
         * The project and the version are public, so this refusal may say what
         * it refused, and says it as the page does (§8.12.24): the same rule,
         * the same decision and the same challenge, over an empty body that
         * is never publicly cacheable (§9.3.2) or sniffed into anything else.
         */
        $this->assertSame('', (string) $composition->getContent());
        $this->assertTrue($composition->headers->hasCacheControlDirective('no-store'));
        $this->assertTrue($composition->headers->hasCacheControlDirective('private'));
        $composition->assertHeader('X-Content-Type-Options', 'nosniff');

        $rule = (string) $composition->headers->get(RejectNonCanonicalPath::RESOLVER_HEADER);
        $this->assertStringStartsWith('access.', $rule);
        $this->assertSame($page->headers->get(RejectNonCanonicalPath::RESOLVER_HEADER), $rule, 'the same rule as the page');

        $this->assertNotNull($page->headers->get(ReaderGate::DECISION_HEADER), 'the control: the page names its decision');
        $this->assertSame($page->headers->get(ReaderGate::DECISION_HEADER), $composition->headers->get(ReaderGate::DECISION_HEADER));
        $this->assertNotNull($page->headers->get('WWW-Authenticate'), 'the control: the page challenges');
        $this->assertSame($page->headers->get('WWW-Authenticate'), $composition->headers->get('WWW-Authenticate'));

        $this->assertSame(['handbook', 'staff'], $this->composedParts($this->read('/_/composition', $this->asMember())));
    }

    /**
     * 🛑 B-02: a primary component the public may not read keeps its version
     * out of the public static export, the sitemap and the flyout.
     *
     * Each asks about the version root, and the root is the primary
     * component's. The export is the case §8.7.7's download note gives: the
     * whole version at once, handed over on a public project's say-so.
     */
    public function test_a_restricted_primary_component_keeps_the_version_off_derived_surfaces(): void
    {
        $this->composeThenDeclassify(AccessLevel::Restricted);

        $export = $this->exportStatically();
        $this->assertContains($this->project->slug.'/en/v1', $export['skipped_non_public']);
        $this->assertSame([], $export['trees']);

        app(GeneratedArtifacts::class)->regenerate($this->project);
        $this->assertStringNotContainsString('/en/v1/', (string) $this->read('/sitemap.xml')->getContent());

        $flyout = $this->read(AddonsContract::PATH.'?path='.urlencode('/en/v1/staff/'), $this->asMember());
        $flyout->assertOk();
        $this->assertNotContains('v1', $this->flyoutSlugs($flyout), 'the flyout lists a version whose root refuses this reader');
    }

    /** The control for the test above: a public primary component, on the same surfaces. */
    public function test_a_public_primary_component_leaves_the_version_on_derived_surfaces(): void
    {
        $this->composeThenDeclassify();

        $export = $this->exportStatically();
        $this->assertSame([], $export['skipped_non_public']);
        $this->assertNotSame([], $export['trees']);

        app(GeneratedArtifacts::class)->regenerate($this->project);
        $this->assertStringContainsString('/en/v1/', (string) $this->read('/sitemap.xml')->getContent());

        $flyout = $this->read(AddonsContract::PATH.'?path='.urlencode('/en/v1/staff/'), $this->asMember());
        $flyout->assertOk();
        $this->assertContains('v1', $this->flyoutSlugs($flyout));
    }

    private function composeThenDeclassify(AccessLevel $root = AccessLevel::Public): void
    {
        $this->parts['handbook'] = $this->makeComponent('handbook', $root);
        $this->parts['internal'] = $this->makeComponent('internal', AccessLevel::Restricted);
        $this->parts['staff'] = $this->makeComponent('staff', AccessLevel::Members);

        $this->mounts->attach($this->version, $this->parts['handbook'], '', isPrimary: true);
        $this->mounts->attach($this->version, $this->parts['internal'], 'internal', isPrimary: false);
        $this->mounts->attach($this->version, $this->parts['staff'], 'staff', isPrimary: false);

        foreach ($this->parts as $component) {
            $this->buildFor($component);
        }

        app(Publisher::class)->publishExistingBuild(
            $this->version,
            $this->latestBuildOf($this->parts['handbook']),
        );

        /*
         * 🛑 The declassification itself. `ProjectVisibilityController` does
         * this with two epoch bumps and no mount re-validation, because the
         * published manifest is immutable and there is nothing in it to
         * re-validate — which is why §8.7.7 asks for the ceiling to be
         * re-evaluated per request rather than per publish.
         */
        $this->project->forceFill(['visibility' => AccessLevel::Public->value])->save();
        $this->version->forceFill(['visibility' => AccessLevel::Public->value])->save();

        Cache::flush();
    }

    private function makeComponent(string $key, AccessLevel $minAccess): Component
    {
        return $this->components->register(
            organisationId: $this->organisation->id,
            key: $key.'-'.bin2hex(random_bytes(3)),
            name: ucfirst($key),
            minAccess: $minAccess,
        );
    }

    /**
     * A real ingested build for one component, on a throwaway version of its
     * own.
     *
     * 🛑 The staging version is `restricted` whatever the component's ceiling
     * is, because the strictest target holds every component: a public staging
     * version would refuse the `restricted` one at mount time and the fixture
     * would be testing nothing.
     */
    private function buildFor(Component $component): Build
    {
        $project = Project::query()->create([
            'slug' => 'staging-'.bin2hex(random_bytes(4)),
            'name' => 'Staging',
            'visibility' => AccessLevel::Restricted->value,
        ]);

        $staging = new ProjectVersion;
        $staging->forceFill([
            'organisation_id' => $this->organisation->id,
            'project_id' => $project->id,
            'slug' => 'latest',
            'kind' => 'channel',
            'language' => 'en',
            'visibility' => AccessLevel::Restricted->value,
        ])->save();

        $project->forceFill(['default_version_id' => $staging->id])->save();

        $this->mounts->attach($staging, $component, '', isPrimary: true);

        $writer = new ArchiveWriter;
        $writer->add(
            'html/index.html',
            "<!doctype html><html><head></head><body>{$component->key}</body></html>\n",
        );

        // The runner's door, as `BuildPipeline` publishes a component's own
        // build: since RM-211 an upload may not write a component another
        // project mounts, and this one is selected by the project under test.
        $outcome = app(Publisher::class)->publishFrom(new RunnerArtifact(
            $writer->toTarGz($this->fixtures.'/t-'.bin2hex(random_bytes(4)).'.tar.gz'),
            $staging,
            null,
            [],
        ));

        $build = $outcome->build;
        $this->assertInstanceOf(Build::class, $build);

        return $build;
    }

    private function latestBuildOf(Component $component): Build
    {
        /** @var Build */
        return Build::query()
            ->where('component_id', $component->id)
            ->whereIn('state', ['published', 'success_unpublished'])
            ->orderByDesc('finished_at')
            ->orderByDesc('id')
            ->firstOrFail();
    }

    /** @return string raw 16 bytes */
    private function manifestId(): string
    {
        $id = $this->version->refresh()->getRawOriginal('published_manifest_id');

        $this->assertIsString($id, 'the fixture did not publish');

        return $id;
    }

    /**
     * Drop `min_access` from one mount of the published manifest, as a
     * truncated restore or a pre-§8.7.7 writer would leave it.
     */
    private function forgetCeilingOf(string $mountPath): void
    {
        $manifestId = $this->manifestId();

        /** @var object{mounts_json: string} $row */
        $row = DB::table('project_version_manifests')->where('id', $manifestId)->first();

        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($row->mounts_json, true, 16, JSON_THROW_ON_ERROR);

        /** @var list<array<string, mixed>> $mounts */
        $mounts = $decoded['mounts'];

        foreach ($mounts as $index => $mount) {
            if ($mount['mount_path'] === $mountPath) {
                unset($mounts[$index]['min_access']);
            }
        }

        $decoded['mounts'] = $mounts;

        DB::table('project_version_manifests')
            ->where('id', $manifestId)
            ->update(['mounts_json' => json_encode($decoded, JSON_THROW_ON_ERROR)]);

        Cache::flush();
    }

    /**
     * A reader session on this project and this origin, as §8.12.10's handoff
     * leaves one.
     *
     * 🛑 A **session**, not a `ReaderContext` constructed in the test: the
     * session is what supplies §12.3's `members` floor, and the role
     * assignment is what makes it `members` rather than `authenticated`
     * ({@see ReaderSessions::contextFor()}).
     *
     * @return array<string, string> cookies
     */
    private function asMember(): array
    {
        $project = Project::query()->findOrFail($this->project->id);
        $user = User::query()->create([
            'name' => 'Member',
            'email' => 'm-'.bin2hex(random_bytes(5)).'@example.com',
            'password' => 'x',
        ]);
        $this->member = $user;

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

    /**
     * One real §8.17 beacon, as the chrome runtime posts it.
     *
     * @param  array<string, string>  $cookies
     * @return TestResponse<Response>
     */
    private function beacon(string $path, array $cookies = []): TestResponse
    {
        $request = Request::create(
            'https://'.$this->host.AnalyticsContract::PATH,
            'POST',
            [
                AnalyticsContract::EVENT => AnalyticsContract::EVENT_VIEW,
                AnalyticsContract::PATH_PARAMETER => $path,
            ],
            $cookies,
            [],
            ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_SEC_FETCH_SITE' => 'same-origin'],
        );

        /** @var TestResponse<Response> */
        return TestResponse::fromBaseResponse($this->app->handle($request));
    }

    /**
     * One real documentation request through the whole kernel.
     *
     * @param  array<string, string>  $cookies
     * @return TestResponse<Response>
     */
    private function read(string $path, array $cookies = []): TestResponse
    {
        $request = Request::create(
            'https://'.$this->host.$path,
            'GET',
            [],
            $cookies,
            [],
            ['REMOTE_ADDR' => '127.0.0.1'],
        );

        /** @var TestResponse<Response> */
        return TestResponse::fromBaseResponse($this->app->handle($request));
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

    /**
     * The parts of the composed version this reader may search, by name.
     *
     * Asked of {@see SearchScopes}, where search makes its access decisions,
     * rather than of the search endpoint. InnoDB indexes FULLTEXT rows at
     * commit, so inside this suite's transaction every query answers nothing,
     * and every refusal asserted through the endpoint would pass whether or not
     * anything refused.
     *
     * @return list<string>
     */
    private function searchableParts(ReaderContext $reader): array
    {
        $route = app(Resolver::class)->resolveRoute(app(RoutingSnapshotLoader::class)->load($this->host), '/en/v1/');
        $this->assertNotNull($route->mount, 'the fixture does not route');

        $builds = array_map(
            static fn (ScopeFact $fact): string => $fact->buildId,
            app(SearchScopes::class)->forMount($route->mount, $reader)->facts,
        );

        $parts = [];

        foreach ($this->parts as $name => $component) {
            if (in_array(Uuid::toText($this->latestBuildOf($component)->id), $builds, true)) {
                $parts[] = $name;
            }
        }

        sort($parts);

        return $parts;
    }

    /**
     * The parts one `/_/composition` response names, by this suite's names for
     * them, sorted.
     *
     * @param  TestResponse<Response>  $response
     * @return list<string>
     */
    private function composedParts(TestResponse $response): array
    {
        $response->assertOk();

        /** @var list<array{components: list<array{component: string}>}> $versions */
        $versions = $response->json('versions');
        $this->assertCount(1, $versions);

        $keys = array_column($versions[0]['components'], 'component');
        $parts = [];

        foreach ($this->parts as $name => $component) {
            if (in_array($component->key, $keys, true)) {
                $parts[] = $name;
            }
        }

        sort($parts);

        return $parts;
    }

    /**
     * The version slugs one addons response lists in its flyout.
     *
     * @param  TestResponse<Response>  $response
     * @return list<string>
     */
    private function flyoutSlugs(TestResponse $response): array
    {
        $payload = json_decode((string) $response->getContent(), true);
        $this->assertIsArray($payload);
        $this->assertIsArray($payload['flyout']['versions'] ?? null);

        return array_values(array_map(
            static fn (mixed $row): string => is_array($row) ? (string) ($row['slug'] ?? '') : '',
            $payload['flyout']['versions'],
        ));
    }

    /**
     * A static export of this project into a throwaway directory.
     *
     * @return array{trees: list<mixed>, skipped_non_public: list<string>}
     */
    private function exportStatically(): array
    {
        $directory = $this->fixtures.'/export-'.bin2hex(random_bytes(4));
        mkdir($directory, 0o755, true);

        try {
            /** @var array{trees: list<mixed>, skipped_non_public: list<string>} */
            return app(StaticExporter::class)->export([$this->project->refresh()], $directory);
        } finally {
            if (is_dir($directory)) {
                $files = new \RecursiveIteratorIterator(
                    new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
                    \RecursiveIteratorIterator::CHILD_FIRST,
                );

                foreach ($files as $file) {
                    $file instanceof \SplFileInfo && $file->isDir() ? @rmdir($file->getPathname()) : @unlink((string) $file);
                }

                @rmdir($directory);
            }
        }
    }
}
