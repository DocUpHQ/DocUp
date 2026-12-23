<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Previews;

use App\Artifacts\Publisher;
use App\Auth\AccessLevel;
use App\Auth\OrganisationContext;
use App\Composition\Components;
use App\Composition\DriftGate;
use App\Composition\MirrorFallback;
use App\Composition\Mounts;
use App\Composition\ResolutionOutcome;
use App\Composition\SelectorKind;
use App\Composition\SelectorResolver;
use App\Models\Build;
use App\Models\Component;
use App\Models\ComponentMount;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\Repository;
use App\Models\VersionPreview;
use App\Previews\PreviewEffect;
use App\Previews\PreviewRefused;
use App\Previews\PreviewRequest;
use App\Previews\PreviewVersions;
use App\Support\Uuid;
use App\Versions\VersionOperations;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * §8.20.1's ephemeral version, and the three ways it could quietly be wrong.
 *
 * 🛑 The requirement is one sentence — "an ephemeral project version cloning
 * the base version's mounts and re-pinning **only** the affected mount" — and
 * each clause fails silently if it is wrong. A preview that re-pins nothing
 * shows the reviewer the base version and looks correct. One that re-pins
 * everything shows them changes nobody made and looks correct. One that
 * widens visibility serves private documentation from a host whose only
 * protection was being hard to guess, and looks correct until it does not.
 *
 * So each clause gets a test that fails if the clause is dropped.
 */
final class PreviewVersionTest extends TestCase
{
    use DatabaseTransactions;

    private OrganisationContext $context;

    private Organisation $organisation;

    /** The repository the pull request is against. */
    private Repository $changed;

    /** A second repository, feeding a mount that must be left alone. */
    private Repository $untouched;

    private Component $changedComponent;

    private Component $untouchedComponent;

    private Project $project;

    private ProjectVersion $base;

    protected function setUp(): void
    {
        parent::setUp();

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $this->organisation = Organisation::query()->create([
            'name' => 'Preview Co',
            'slug' => 'preview-'.bin2hex(random_bytes(4)),
        ]);

        $this->context->for($this->organisation->id);

        $this->changed = $this->repository('platform');
        $this->untouched = $this->repository('handbook');

        $components = new Components;

        $this->changedComponent = $components->register(
            organisationId: $this->organisation->id,
            key: 'api-'.bin2hex(random_bytes(3)),
            name: 'API',
            minAccess: AccessLevel::Public,
        );
        $components->attachSource($this->changedComponent, $this->changed, 'docs/api');

        $this->untouchedComponent = $components->register(
            organisationId: $this->organisation->id,
            key: 'guides-'.bin2hex(random_bytes(3)),
            name: 'Guides',
            minAccess: AccessLevel::Public,
        );
        $components->attachSource($this->untouchedComponent, $this->untouched, 'docs/guides');

        $this->project = Project::query()->create([
            'slug' => 'docs-'.bin2hex(random_bytes(3)),
            'name' => 'Docs',
            'visibility' => 'public',
        ]);

        $this->base = $this->version('latest', AccessLevel::Public);

        $mounts = new Mounts;
        $mounts->attach($this->base, $this->changedComponent, mountPath: 'api', isPrimary: true);
        $mounts->attach(
            $this->base,
            $this->untouchedComponent,
            mountPath: 'guides',
            isPrimary: false,
            selector: SelectorKind::TrackBranch,
            selectorValue: 'main',
        );
    }

    public function test_a_preview_clones_every_mount_and_repins_only_the_changed_one(): void
    {
        $outcome = (new PreviewVersions)->openOrUpdate($this->project, $this->request(), $this->base);

        self::assertSame(PreviewEffect::Opened, $outcome->effect);
        self::assertInstanceOf(ProjectVersion::class, $outcome->version);
        self::assertSame('preview', $outcome->version->kind);

        $cloned = $this->mountsOf($outcome->version);

        self::assertCount(2, $cloned, 'both of the base version\'s mounts must be cloned');

        /*
         * The affected mount: pinned to the pull request's head **commit**.
         *
         * 🛑 This assertion has been wrong twice, in opposite directions,
         * and both are worth keeping in view. It first read the SHA against
         * `pinned_ref`, which resolves `selector_value` by string equality
         * against a short ref name — so it resolved to nothing, silently,
         * and the write-side assertion agreed with the writer anyway
         * (§18.23's shape exactly). The fix wrote the ref name, which
         * resolves — inside the *base* repository, because a ref name is
         * namespaced to one repository. `pinned_commit` is the only form
         * with neither failure; see
         * {@see self::test_a_forks_branch_name_cannot_resolve_the_bases_branch()}.
         */
        self::assertSame('pinned_commit', $cloned['api']->selector_kind);
        self::assertSame(self::HEAD_SHA, $cloned['api']->selector_value);
        self::assertNotSame(
            'feature/login',
            $cloned['api']->selector_value,
            'a ref name in selector_value is resolved against the base repository',
        );

        /*
         * 🛑 The untouched mount keeps the base's selector verbatim. This is
         * the assertion that fails if "only" is dropped from §8.20.1 — a
         * clone that re-pinned everything would show `pinned_commit` here and a
         * reviewer would see the handbook frozen at a commit from the other
         * repository, which does not even contain it.
         */
        self::assertSame('track_branch', $cloned['guides']->selector_kind);
        self::assertSame('main', $cloned['guides']->selector_value);
    }

    /**
     * 🛑 §8.7.7's component ceiling survives the clone.
     *
     * A cloned mount whose `min_access_snapshot` fell to its column default
     * would serve a restricted component anonymously from the preview host.
     * That is a defect class the serving path has shipped before, so it is
     * asserted here rather than assumed.
     */
    public function test_a_clone_carries_the_mounts_access_ceiling_verbatim(): void
    {
        ComponentMount::query()
            ->where('project_version_id', $this->base->id)
            ->where('mount_path', 'api')
            ->update(['min_access_snapshot' => AccessLevel::Restricted->value]);

        $outcome = (new PreviewVersions)->openOrUpdate($this->project, $this->request(), $this->base);

        self::assertInstanceOf(ProjectVersion::class, $outcome->version);

        self::assertSame(
            AccessLevel::Restricted->value,
            $this->mountsOf($outcome->version)['api']->min_access_snapshot->value,
            'a restricted component must stay restricted inside a preview',
        );
    }

    /**
     * 🛑 Visibility is inherited, never widened.
     *
     * §8.20 says nothing about a preview's access level, and the tempting
     * reading of that silence is "public, the host is unguessable". This test
     * is what fails if anyone takes it.
     */
    public function test_a_preview_of_a_members_version_is_not_public(): void
    {
        $members = $this->version('v2', AccessLevel::Members);

        $outcome = (new PreviewVersions)->openOrUpdate($this->project, $this->request(), $members);

        self::assertInstanceOf(ProjectVersion::class, $outcome->version);
        self::assertSame(AccessLevel::Members, $outcome->version->visibility);
    }

    /**
     * 🛑 A preview must not appear in the reader's version switcher.
     *
     * The distinct host of §8.20.1 does not achieve this on its own: the
     * switcher is rendered from a project's version list, not from the host,
     * so a listed preview would advertise a pull request from the production
     * site.
     */
    public function test_a_preview_version_is_not_listed_and_not_published(): void
    {
        $outcome = (new PreviewVersions)->openOrUpdate($this->project, $this->request(), $this->base);

        self::assertInstanceOf(ProjectVersion::class, $outcome->version);
        self::assertTrue($outcome->version->active, 'a preview must serve');
        self::assertFalse($outcome->version->listed, 'a preview must not be in the version list');
        self::assertFalse($outcome->version->published, 'publication belongs to the build');
    }

    /**
     * 🛑 A redelivered or re-pushed pull request moves its preview; it does
     * not acquire a second one.
     *
     * Two preview versions for one pull request would both serve, both count
     * against §8.20.3's cap, and only one would ever be torn down.
     */
    public function test_a_second_delivery_repoints_the_same_preview(): void
    {
        $previews = new PreviewVersions;

        $first = $previews->openOrUpdate($this->project, $this->request(), $this->base);

        $moved = $previews->openOrUpdate(
            $this->project,
            $this->request(headSha: str_repeat('b', 40)),
            $this->base,
        );

        self::assertSame(PreviewEffect::RePointed, $moved->effect);
        self::assertSame($first->preview->id, $moved->preview->id);
        self::assertSame($first->version?->id, $moved->version?->id);

        self::assertSame(1, VersionPreview::query()->where('project_id', $this->project->id)->count());

        self::assertInstanceOf(ProjectVersion::class, $moved->version);

        /*
         * 🛑 What a re-point moves. The pin is on the head commit, so a push
         * to the same branch moves it — which is the whole purpose of the
         * `synchronise` event. While the pin was on the ref name this
         * assertion read the *unchanged* string and passed, and a reviewer
         * refreshing the preview after a push would have been served the
         * previous commit's build with nothing to indicate it.
         */
        self::assertSame(
            str_repeat('b', 40),
            $this->mountsOf($moved->version)['api']->selector_value,
            'a push to the branch must move the pin, or the preview shows the old commit',
        );
        self::assertSame(
            str_repeat('b', 40),
            $moved->preview->head_sha,
            'the re-point must record the new head commit',
        );
        self::assertSame(
            str_repeat('b', 40),
            $moved->version->refresh()->ref_commit_sha,
            'and the version must carry it too, because provenance reads it there',
        );

        /* Still two mounts, not four: the clone replaces rather than merges. */
        self::assertCount(2, $this->mountsOf($moved->version));
    }

    /**
     * 🛑 §8.20.2's fork decision is re-made on every re-point.
     *
     * A pull request can be retargeted from a branch to a fork. A re-point
     * that moved the head commit while leaving `from_fork` false would hand
     * that commit the repository's credentials.
     */
    public function test_retargeting_a_pull_request_to_a_fork_updates_the_fork_flag(): void
    {
        $previews = new PreviewVersions;

        $opened = $previews->openOrUpdate($this->project, $this->request(fromFork: false), $this->base);
        self::assertFalse($opened->preview->from_fork);

        $moved = $previews->openOrUpdate(
            $this->project,
            $this->request(headSha: str_repeat('c', 40), fromFork: true),
            $this->base,
        );

        self::assertTrue($moved->preview->refresh()->from_fork);
    }

    /**
     * 🛑 §8.20.4: closing stops the serving **now**, and only the artifacts
     * wait seven days.
     *
     * A closed pull request whose documentation stays readable until a cron
     * fires is the requirement not being met for however long that is.
     */
    /**
     * 🛑 RM-684 (§8.20.4): deleting a preview's base version closes the
     * preview, and purging the base keeps the preview's record. The record
     * went with the base by cascade, so nothing could expire the preview.
     */
    public function test_deleting_and_purging_the_base_closes_the_preview_and_keeps_its_record(): void
    {
        $opened = (new PreviewVersions)->openOrUpdate($this->project, $this->request(), $this->base);

        app(VersionOperations::class)->delete($this->base);

        $preview = $opened->preview->refresh();
        self::assertSame('closed', $preview->state, '🛑 the preview of a deleted version stayed open');
        self::assertFalse(ProjectVersion::query()->findOrFail($preview->project_version_id)->active);

        DB::table('project_versions')->where('id', $this->base->id)->delete();

        self::assertTrue(VersionPreview::query()->whereKey($preview->id)->exists(), '🛑 purging the base took the preview\'s record');
        self::assertNull($preview->refresh()->base_version_id);
    }

    public function test_closing_a_pull_request_stops_the_preview_immediately(): void
    {
        $previews = new PreviewVersions;

        $opened = $previews->openOrUpdate($this->project, $this->request(), $this->base);

        $closedAt = Carbon::parse('2026-12-06 11:00:00', 'UTC');
        $closed = $previews->close($opened->preview, $closedAt);

        self::assertSame(PreviewEffect::Closed, $closed->effect);

        self::assertInstanceOf(ProjectVersion::class, $closed->version);
        self::assertFalse($closed->version->refresh()->active, 'a closed preview must stop serving at once');

        $preview = $closed->preview->refresh();
        self::assertSame('closed', $preview->state);
        self::assertSame(
            $closedAt->copy()->addDays(PreviewVersions::ARTIFACT_DAYS)->toDateTimeString(),
            $preview->artifacts_purge_after?->toDateTimeString(),
            'artifacts expire seven days after close, not at close',
        );
        self::assertNull($preview->artifacts_purged_at, 'nothing is purged by closing');
    }

    /**
     * A project with nothing built yet is not an error the pull request's
     * author can act on, so it refuses with a reason rather than a trace.
     */
    public function test_a_project_with_no_version_refuses_with_a_reason(): void
    {
        $empty = Project::query()->create([
            'slug' => 'empty-'.bin2hex(random_bytes(3)),
            'name' => 'Empty',
            'visibility' => 'public',
        ]);

        try {
            (new PreviewVersions)->openOrUpdate($empty, $this->request());
            self::fail('a project with no version must refuse');
        } catch (PreviewRefused $refused) {
            self::assertSame('no_base_version', $refused->reason);
        }
    }

    /**
     * 🛑 The slug cannot contain `--`, because `HostMatcher` splits a preview
     * label on its last one to recover `<project>--<version>`. A branch
     * called `feature--login` is attacker-chosen on a fork pull request.
     */
    public function test_the_version_slug_is_derived_from_the_number_not_the_branch(): void
    {
        $request = $this->request(headRef: 'feature--login');

        self::assertSame('pr-41', $request->versionSlug());
        self::assertStringNotContainsString('--', $request->versionSlug());
    }

    /**
     * 🛑 §8.8.7's drift gate must not apply to a preview's own pointer.
     *
     * `publish_mode = 'manual'` reads as caution and behaves as a freeze.
     * `DriftGate::permitsAutomaticPublication()` consults this column
     * directly, and `Publisher::gateOnDrift()` exempts only the **first**
     * publication (there is nothing to drift from). So a `manual` preview
     * publishes the pull request's first commit and then gates every push
     * after it as drift awaiting an approval that §8.20 provides no surface
     * to grant: the preview sticks at commit one while the comment and the
     * status check both name the newest.
     */
    public function test_a_preview_publishes_its_own_builds_without_approval(): void
    {
        $outcome = (new PreviewVersions)->openOrUpdate($this->project, $this->request(), $this->base);

        self::assertInstanceOf(ProjectVersion::class, $outcome->version);
        self::assertSame(
            'auto',
            $outcome->version->publish_mode,
            'a manual preview freezes at its first commit with nobody able to approve the rest',
        );
        self::assertTrue(app(DriftGate::class)->permitsAutomaticPublication($outcome->version));
    }

    /**
     * 🛑 §8.6.14's pointer is explicit, "not derived" — the migration that
     * added `default_version_id` says so in those words.
     *
     * The fallback ordering prefers a published `release` over a published
     * `channel`, so deriving the default was not a weaker guess but a
     * different answer: a project whose operator pointed at `latest` would
     * have previewed an older release's mounts **and its visibility**, with
     * nothing reporting that the pointer had been ignored.
     */
    public function test_an_omitted_base_follows_the_projects_explicit_default(): void
    {
        /* A published release, which the derivation below would prefer. */
        $release = $this->version('v1.0', AccessLevel::Public);
        $release->forceFill(['kind' => 'release', 'published' => true])->save();

        $chosen = $this->version('latest-2', AccessLevel::Members);
        $chosen->forceFill(['published' => true])->save();

        $this->project->forceFill(['default_version_id' => $chosen->id])->save();

        $outcome = (new PreviewVersions)->openOrUpdate($this->project, $this->request());

        self::assertSame($chosen->id, $outcome->preview->base_version_id);
        self::assertSame(
            AccessLevel::Members,
            $outcome->version?->visibility,
            'cloning the wrong base clones the wrong visibility, which is the part that leaks',
        );
    }

    /**
     * 🛑 A widening re-inheritance must not leave the old manifest served.
     *
     * The base's visibility can change while a pull request is open.
     * `rePoint()` re-reads it — but `published_manifest_id` still names a
     * composition built under the **old**, narrower level, and raising the
     * version's visibility without withdrawing that pointer serves those
     * bytes at the wider level until a replacement build publishes, or for
     * ever if it fails.
     *
     * That is §18.23's declassification shape arriving by a different door:
     * no rule widens, the content simply stops being covered by the one it
     * was published under.
     */
    public function test_repointing_withdraws_a_publication_the_base_has_widened_past(): void
    {
        $restricted = $this->version('members-base', AccessLevel::Members);

        $previews = new PreviewVersions;
        $first = $previews->openOrUpdate($this->project, $this->request(), $restricted);

        self::assertInstanceOf(ProjectVersion::class, $first->version);

        /* The build published the restricted composition. */
        $first->version->forceFill([
            'published' => true,
            'published_manifest_id' => $this->manifestFor($first->version),
        ])->save();

        /* The base is opened up, then another commit arrives. */
        $restricted->forceFill(['visibility' => AccessLevel::Public->value])->save();

        $moved = $previews->openOrUpdate(
            $this->project,
            $this->request(headSha: str_repeat('d', 40)),
            $restricted->refresh(),
        );

        self::assertInstanceOf(ProjectVersion::class, $moved->version);
        self::assertSame(AccessLevel::Public, $moved->version->visibility);
        self::assertFalse(
            $moved->version->published,
            'the members-era manifest must not be served as public',
        );
        self::assertNull($moved->version->published_manifest_id);
    }

    /**
     * 🛑 RM-606 (§8.20.1): narrowing a base version narrows its open
     * previews at once, without a push. The preview stayed at the old level,
     * readable to anybody at its guessable address, until a push re-pointed it.
     */
    public function test_narrowing_the_base_narrows_its_open_previews_at_once(): void
    {
        $base = $this->version('narrowed-base', AccessLevel::Public);
        $opened = (new PreviewVersions)->openOrUpdate($this->project, $this->request(), $base);
        self::assertSame(AccessLevel::Public, $opened->version?->visibility);

        app(VersionOperations::class)->setVisibility($base, AccessLevel::Members);

        self::assertSame(AccessLevel::Members, $opened->version->refresh()->visibility, '🛑 a preview stayed public after its base was narrowed');

        // Widening the base again does not widen the preview.
        app(VersionOperations::class)->setVisibility($base->refresh(), AccessLevel::Public);
        self::assertSame(AccessLevel::Members, $opened->version->refresh()->visibility);
    }

    /** A narrowing re-inheritance exposes nothing, so the publication stands. */
    public function test_repointing_keeps_a_publication_the_base_has_narrowed(): void
    {
        $base = $this->version('public-base', AccessLevel::Public);

        $previews = new PreviewVersions;
        $first = $previews->openOrUpdate($this->project, $this->request(), $base);

        self::assertInstanceOf(ProjectVersion::class, $first->version);
        $first->version->forceFill([
            'published' => true,
            'published_manifest_id' => $this->manifestFor($first->version),
        ])->save();

        $base->forceFill(['visibility' => AccessLevel::Members->value])->save();

        $moved = $previews->openOrUpdate(
            $this->project,
            $this->request(headSha: str_repeat('e', 40)),
            $base->refresh(),
        );

        self::assertTrue($moved->version?->published);
    }

    /**
     * 🛑 §8.20.4's seven days run from the **first** closure.
     *
     * Providers redeliver, and a `closed` followed by a `merged` for one
     * pull request is ordinary. Recomputing the deadline from "now" each
     * time would make the one auditable number — when these bytes go — a
     * function of how chatty the provider was.
     */
    public function test_a_redelivered_closure_does_not_extend_the_purge_deadline(): void
    {
        $previews = new PreviewVersions;
        $opened = $previews->openOrUpdate($this->project, $this->request(), $this->base);

        $first = Carbon::parse('2026-12-06 09:00:00');
        $previews->close($opened->preview, $first);

        $deadline = $opened->preview->refresh()->artifacts_purge_after;
        self::assertInstanceOf(Carbon::class, $deadline);
        self::assertSame('2026-12-13', $deadline->toDateString());

        /* The provider's second thought, a day later. */
        $previews->close($opened->preview->refresh(), Carbon::parse('2026-12-07 09:00:00'));

        self::assertSame(
            '2026-12-13',
            $opened->preview->refresh()->artifacts_purge_after?->toDateString(),
            'a redelivery must not roll the window forward',
        );
    }

    /**
     * 🛑 Reopening clears the first purge's date with the rest of the
     * closure, so a second closure is purged too. It was kept, and the sweep
     * skips a row that has one, so the files of a pull request closed twice
     * were kept for ever (RM-792, B18-5).
     */
    public function test_a_reopened_preview_can_be_purged_again(): void
    {
        $previews = new PreviewVersions;
        $opened = $previews->openOrUpdate($this->project, $this->request(), $this->base);

        $previews->close($opened->preview, Carbon::parse('2026-12-01 09:00:00'));
        $opened->preview->refresh()->forceFill(['artifacts_purged_at' => Carbon::parse('2026-12-08 09:00:00')])->save();

        $previews->openOrUpdate($this->project, $this->request(), $this->base);
        self::assertNull($opened->preview->refresh()->artifacts_purged_at, 'reopening kept the first purge\'s date');

        $previews->close($opened->preview->refresh(), Carbon::parse('2026-12-10 09:00:00'));
        $preview = $opened->preview->refresh();

        self::assertSame('closed', $preview->state);
        self::assertSame('2026-12-17', $preview->artifacts_purge_after?->toDateString());
        self::assertNull($preview->artifacts_purged_at, 'the sweep would skip the second closure');
    }

    /**
     * 🛑 Two repositories, one project, the same pull-request number.
     *
     * §8.7 exists so one project can compose several repositories, and
     * `pr-41` is a number each of them issues independently. Both previews
     * are legitimate — `version_previews_pr_unique` includes the repository
     * — but both wanted the slug `pr-41`, and `project_versions_slug_unique`
     * on `(project_id, language, slug)` rejected the second insert. The
     * delivery failed with a database error on the ordinary
     * multi-repository setup.
     */
    public function test_two_repositories_can_both_have_pull_request_41(): void
    {
        $previews = new PreviewVersions;

        $first = $previews->openOrUpdate($this->project, $this->request(), $this->base);

        $second = $previews->openOrUpdate(
            $this->project,
            $this->request(
                repository: $this->untouched,
                fullName: 'docup/handbook',
            ),
            $this->base,
        );

        self::assertSame(PreviewEffect::Opened, $second->effect);
        self::assertNotSame($first->preview->id, $second->preview->id);

        self::assertSame('pr-41', $first->version?->slug, 'the common case stays readable');
        self::assertNotSame(
            'pr-41',
            $second->version?->slug,
            'the second repository needs a slug of its own or its insert is rejected',
        );
        self::assertStringStartsWith('pr-41-', (string) $second->version?->slug);
        self::assertStringNotContainsString(
            '--',
            (string) $second->version?->slug,
            'a `--` would move HostMatcher\'s project boundary',
        );
    }

    /**
     * 🛑 `mirror_label` is the one selector whose meaning depends on the
     * version it sits in, so copying its fields verbatim changes its answer.
     *
     * §8.7.5's mirror resolves "the component build whose label mirrors the
     * project version's own slug", read from `$version->slug`. A preview's
     * slug is `pr-41`, which is not a semantic version — so a mount that
     * resolved `v1.0` under a base called `v2.3` through `newest_semver_lte`
     * finds no ceiling to compare against and goes unresolved, or silently
     * takes `newest`. Either way the reviewer sees a sibling the base does
     * not compose, from a clone that looked verbatim.
     */
    public function test_an_unaffected_mirror_label_mount_keeps_the_bases_answer(): void
    {
        $build = $this->successfulBuild($this->untouchedComponent, ref: 'v1.0');

        $semver = $this->version('v2.3', AccessLevel::Public);

        $mounts = new Mounts;
        $mounts->attach($semver, $this->changedComponent, mountPath: 'api', isPrimary: true);
        $mounts->attach(
            $semver,
            $this->untouchedComponent,
            mountPath: 'guides',
            isPrimary: false,
            selector: SelectorKind::MirrorLabel,
            mirrorFallback: MirrorFallback::NewestSemverLte,
        );

        /* The base itself resolves the mirror to v1.0 through the fallback. */
        $baseMount = $this->mountsOf($semver)['guides'];
        $baseAnswer = app(SelectorResolver::class)->resolve($baseMount, $semver);
        self::assertSame($build->id, $baseAnswer->build?->id, 'the premise: the base resolves v1.0');

        $outcome = (new PreviewVersions)->openOrUpdate($this->project, $this->request(), $semver);

        self::assertInstanceOf(ProjectVersion::class, $outcome->version);
        $cloned = $this->mountsOf($outcome->version)['guides'];

        self::assertSame(
            SelectorKind::PinnedBuild->value,
            $cloned->selector_kind,
            'a mirror carried verbatim would re-derive from the slug `pr-41`',
        );

        $previewAnswer = app(SelectorResolver::class)->resolve($cloned, $outcome->version);

        self::assertTrue($previewAnswer->resolved());
        self::assertSame(
            $build->id,
            $previewAnswer->build?->id,
            'the preview must compose the same sibling build its base does',
        );
    }

    /**
     * 🛑 The read side of the re-pin, which is the half §18.23 says gets
     * forgotten.
     *
     * Every other assertion in this file reads what `PreviewVersions` wrote
     * and agrees with it. That is worth nothing on its own: the first
     * implementation wrote a 40-hex SHA into `selector_value`, the
     * write-side assertion agreed, Larastan was clean and the suite was
     * green — and {@see SelectorResolver::byRef()}
     * compares that column to `build_sources.ref` by string equality, so
     * the mount resolved to **nothing**. The symptom would have been a
     * preview composing every component except the one whose pull request
     * produced it, with no error anywhere.
     *
     * So this test asks the resolver instead of the writer.
     */
    public function test_the_repinned_mount_actually_resolves(): void
    {
        $build = $this->successfulBuild($this->changedComponent, ref: 'feature/login');

        $outcome = (new PreviewVersions)->openOrUpdate($this->project, $this->request(), $this->base);

        self::assertInstanceOf(ProjectVersion::class, $outcome->version);

        $mount = $this->mountsOf($outcome->version)['api'];

        $resolution = app(SelectorResolver::class)->resolve($mount, $outcome->version);

        self::assertTrue(
            $resolution->resolved(),
            'the re-pinned mount must resolve, or the preview composes without the changed component',
        );
        self::assertSame(ResolutionOutcome::CommitMatched, $resolution->outcome);
        self::assertSame($build->id, $resolution->build?->id);
        self::assertSame('feature/login', $resolution->ref);
    }

    /**
     * 🛑 A fork's branch name must not resolve the base repository's branch
     * of that name (§8.20.1, §8.20.2).
     *
     * The defect this replaces was invisible from the write side and from
     * the read side: the mount resolved, the preview built, and the content
     * came from the base repository. A contributor opening a pull request
     * from their fork's `main` would have had the project's own `main`
     * previewed back to them under their pull request's URL, and a reviewer
     * approving it would have been reading the thing the change was
     * supposed to alter.
     *
     * The build here is of the ref the fork's branch is *called*, at a
     * different commit. Nothing in the project knows the fork's commit, so
     * the only correct answer is "unresolved".
     */
    public function test_a_forks_branch_name_cannot_resolve_the_bases_branch(): void
    {
        $this->successfulBuild($this->changedComponent, ref: 'develop', commit: str_repeat('d', 40));

        $outcome = (new PreviewVersions)->openOrUpdate(
            $this->project,
            $this->request(headSha: str_repeat('f', 40), fromFork: true, headRef: 'develop'),
            $this->base,
        );

        self::assertInstanceOf(ProjectVersion::class, $outcome->version);

        $resolution = app(SelectorResolver::class)->resolve(
            $this->mountsOf($outcome->version)['api'],
            $outcome->version,
        );

        self::assertFalse(
            $resolution->resolved(),
            'the base repository\'s own `develop` must not stand in for a fork\'s',
        );
    }

    /**
     * 🛑 A 12-character head SHA resolves (§8.20.5).
     *
     * Bitbucket Cloud abbreviates `source.commit.hash` to 12 characters on
     * its pull-request payloads and sends 40 on its push payloads
     * (measured 2026-12-04). An exact-length comparison in the resolver
     * would therefore mean previews that resolve to nothing on exactly one
     * of the five supported providers, and the symptom — a preview missing
     * the component whose pull request produced it — carries no error,
     * because an unactionable delivery is answered 202 by design.
     */
    public function test_an_abbreviated_head_sha_still_resolves(): void
    {
        $build = $this->successfulBuild($this->changedComponent, ref: 'feature/login');

        $outcome = (new PreviewVersions)->openOrUpdate(
            $this->project,
            $this->request(headSha: substr(self::HEAD_SHA, 0, 12)),
            $this->base,
        );

        self::assertInstanceOf(ProjectVersion::class, $outcome->version);

        $resolution = app(SelectorResolver::class)->resolve(
            $this->mountsOf($outcome->version)['api'],
            $outcome->version,
        );

        self::assertTrue($resolution->resolved(), 'a 12-character abbreviation must resolve');
        self::assertSame($build->id, $resolution->build?->id);
    }

    /**
     * 🛑 Two repositories registered in the same ~50-day window get
     * different preview slugs (§8.20.1).
     *
     * The first fix for the `pr-41` collision took the first eight hex
     * characters of the repository's UUIDv7 — which is the high 32 bits of
     * a millisecond timestamp, identical for every repository created
     * inside the same window. It therefore reintroduced the collision it
     * was written to remove, for any project whose repositories were
     * registered in the same month: the ordinary case.
     *
     * The two identifiers here are made to share that prefix deliberately.
     */
    public function test_a_shared_identifier_prefix_still_yields_distinct_slugs(): void
    {
        $prefix = substr(bin2hex($this->changed->id), 0, 8);

        $sibling = $this->repository('sibling');
        $sibling->forceFill(['id' => hex2bin($prefix.substr(bin2hex($sibling->id), 8))])->save();

        self::assertSame(
            $prefix,
            substr(bin2hex($sibling->id), 0, 8),
            'the fixture must actually share the prefix, or this test proves nothing',
        );

        $first = $this->request(repository: $this->changed)->qualifiedVersionSlug();
        $second = $this->request(repository: $sibling)->qualifiedVersionSlug();

        self::assertNotSame($first, $second);
        self::assertStringNotContainsString('--', $first, 'HostMatcher splits a label on `--`');
        self::assertStringNotContainsString('--', $second);
    }

    /**
     * A published manifest row, because `published_manifest_id` carries a
     * real foreign key and the guard under test clears it.
     */
    private function manifestFor(ProjectVersion $version): string
    {
        $id = Uuid::v7();

        DB::table('project_version_manifests')->insert([
            'id' => $id,
            'organisation_id' => $this->organisation->id,
            'project_version_id' => $version->id,
            'revision' => 1,
            'mounts_json' => json_encode([]),
            'created_at' => now(),
        ]);

        return $id;
    }

    /**
     * A succeeded build of one component on one ref, by insert.
     *
     * Deliberately not {@see Publisher}: the resolver reads
     * `builds` and `build_sources` and nothing else, so a real publish would
     * add an archive, a content key and artifact rows to a test whose
     * subject is a string comparison.
     */
    private function successfulBuild(Component $component, string $ref, ?string $commit = null): Build
    {
        $commit ??= self::HEAD_SHA;

        $sourceId = DB::table('component_sources')
            ->where('component_id', $component->id)
            ->value('id');

        self::assertIsString($sourceId);

        $build = new Build;
        $build->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'component_id' => $component->id,
            'content_key' => hash('sha256', $ref.$commit),
            'state' => 'success_unpublished',
            'kind' => 'full',
            'log_capped' => false,
            'commit_sha' => $commit,
            'finished_at' => now(),
        ])->save();

        DB::table('build_sources')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'build_id' => $build->id,
            'repository_id' => $this->changed->id,
            'component_source_id' => $sourceId,
            'ref' => $ref,
            'commit_sha' => $commit,
            'source_path' => 'docs/api',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $build;
    }

    private const string HEAD_SHA = 'a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4e5f6a1b2';

    private function request(
        ?string $headSha = null,
        bool $fromFork = false,
        string $headRef = 'feature/login',
        ?Repository $repository = null,
        string $fullName = 'docup/platform',
        int $number = 41,
    ): PreviewRequest {
        return new PreviewRequest(
            repositoryId: ($repository ?? $this->changed)->id,
            provider: 'github',
            repositoryFullName: $fullName,
            number: $number,
            headRef: $headRef,
            headSha: $headSha ?? self::HEAD_SHA,
            fromFork: $fromFork,
            baseRef: 'main',
        );
    }

    private function repository(string $name): Repository
    {
        $repository = new Repository;
        $repository->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'provider' => 'github',
            'provider_host' => 'github.com',
            'clone_url' => "https://github.com/docup/{$name}.git",
            'normalised_url' => "https://github.com/docup/{$name}",
            'default_branch' => 'main',
            'provider_repo_id' => (string) random_int(1000, PHP_INT_MAX),
        ])->save();

        return $repository;
    }

    private function version(string $slug, AccessLevel $visibility): ProjectVersion
    {
        $version = new ProjectVersion;
        $version->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'project_id' => $this->project->id,
            'slug' => $slug,
            'kind' => 'channel',
            'language' => 'en',
            'active' => true,
            'listed' => true,
            'published' => false,
            'visibility' => $visibility->value,
        ])->save();

        return $version;
    }

    /**
     * The preview's mounts, keyed by mount path.
     *
     * @return array<string, ComponentMount>
     */
    private function mountsOf(ProjectVersion $version): array
    {
        $byPath = [];

        foreach (ComponentMount::query()->where('project_version_id', $version->id)->get() as $mount) {
            $byPath[$mount->mount_path] = $mount;
        }

        return $byPath;
    }
}
