<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Domains;

use App\Access\ReaderPolicies;
use App\Auth\AccessLevel;
use App\Auth\OrganisationContext;
use App\Domains\DomainRefused;
use App\Domains\DomainRejection;
use App\Domains\Domains;
use App\Domains\SharedOrigin;
use App\Models\Domain;
use App\Models\DomainMount;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\ProjectVersionManifest;
use App\Projects\Projects;
use App\Support\Invalidation;
use App\Support\Uuid;
use App\Versions\VersionOperations;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Support\AbuseCorpus;
use Tests\TestCase;

/**
 * 🛑 §8.10.20's "one privacy level across those mounts", as a reader gets it
 * (L-09).
 *
 * > "A hostname carrying more than one domain mount MUST set a derived
 * > `shared_origin` flag requiring one organisation, one authentication
 * > profile and one privacy level across those mounts…"
 *
 * There are two ways to get this wrong, and both have happened. Compare the
 * stored `mount_exposure`, whose default is `inherit`, and a public project
 * and a restricted one on their defaults compare equal. Run the check after
 * the mount is saved, outside any transaction, and a refused mount stays in
 * the table and is served. Each test here fails against at least one of the
 * two.
 */
final class SharedOriginTest extends TestCase
{
    use DatabaseTransactions;

    private OrganisationContext $context;

    private Organisation $organisation;

    private Domains $domains;

    protected function setUp(): void
    {
        parent::setUp();

        // The reader-policy cache is keyed on the project and its epoch, and
        // the kernel reads through it.
        Cache::flush();

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $this->organisation = Organisation::query()->create([
            'name' => 'Shared Co',
            'slug' => 'shared-'.bin2hex(random_bytes(4)),
        ]);

        $this->context->for($this->organisation->id);

        $this->domains = app(Domains::class);
    }

    protected function tearDown(): void
    {
        $this->context->forget();

        parent::tearDown();
    }

    /**
     * 🛑 The case the rule exists for, and a refusal that leaves nothing behind.
     *
     * Both projects take the default exposure, `inherit`. Built documentation
     * is attacker-controlled script (§14), so on one origin the public
     * project's pages could fetch the restricted one's in a signed-in
     * reader's browser.
     */
    public function test_a_restricted_project_beside_a_public_one_is_refused_and_leaves_nothing_behind(): void
    {
        $public = $this->project('handbook', AccessLevel::Public);
        $restricted = $this->project('runbooks', AccessLevel::Restricted);
        $domain = $this->domain();

        $this->domains->mount($domain, $public);

        $epochBefore = $this->routingEpoch($restricted);

        try {
            $this->domains->mount($domain, $restricted, 'runbooks');
            $this->fail('🛑 §8.10.20: a public and a restricted project now share one origin');
        } catch (DomainRefused $refused) {
            $this->assertSame(AbuseCorpus::expect('domain-002'), $refused->identifier());
            // The operator is told which levels met, on which hostname.
            $this->assertStringContainsString($domain->host.' mixes public and restricted', $refused->getMessage());
        }

        // 🛑 Nothing the refused write produced survives it: no row to be
        // served, no flag, no audit entry, no routing bump.
        $this->assertSame(0, DomainMount::query()->where('project_id', $restricted->id)->count());
        $this->assertFalse($this->refreshed($domain)->shared_origin);
        $this->assertSame(1, $this->auditCount('domain.mounted'));
        $this->assertSame($epochBefore, $this->routingEpoch($restricted));
    }

    /**
     * 🛑 The kernel decides what a reader gets, not the columns.
     *
     * Both projects are `public` in every column. The second has a reader
     * policy with no rules, which §8.12.19 makes deny everybody, so a reader
     * with no credential is admitted to one and turned away from the other.
     * The lattice alone would call that one level.
     */
    public function test_a_reader_policy_that_turns_anonymous_readers_away_is_another_privacy_level(): void
    {
        $open = $this->project('handbook', AccessLevel::Public);
        $closed = $this->project('partners', AccessLevel::Public);
        $domain = $this->domain();

        app(ReaderPolicies::class)->createFor($closed);

        $this->domains->mount($domain, $open);

        try {
            $this->domains->mount($domain, $closed, 'partners');
            $this->fail('🛑 §8.10.20: a hostname admits a reader with no credential to half of itself');
        } catch (DomainRefused $refused) {
            $this->assertSame(AbuseCorpus::expect('domain-003'), $refused->identifier());
            $this->assertStringContainsString($domain->host.' would admit a reader with no credential to some', $refused->getMessage());
        }

        $this->assertSame(1, DomainMount::query()->where('domain_id', $domain->id)->count());
    }

    /**
     * And one level stored two ways is one level.
     *
     * `inherit` on a public project and an explicit `public` are different
     * strings and the same level. A comparison of the stored strings refuses
     * this pair, which is how a check on the wrong value fails in both
     * directions.
     */
    public function test_two_projects_at_one_effective_level_share_a_hostname(): void
    {
        $first = $this->project('handbook', AccessLevel::Public);
        $second = $this->project('cookbook', AccessLevel::Public);
        $domain = $this->domain();

        $this->domains->mount($domain, $first);

        // One mount is not a shared origin, in the row and in the caller's copy.
        $this->assertFalse($this->refreshed($domain)->shared_origin, 'one mount');
        $this->assertFalse($domain->shared_origin, 'one mount, as the caller holds it');
        $this->assertTrue(SharedOrigin::isConsistent($this->refreshed($domain)), 'one mount');
        $this->assertFalse(SharedOrigin::isConsistent($this->refreshed($domain)->forceFill(['shared_origin' => true])), 'a flag one mount does not earn');

        $this->domains->mount($domain, $second, 'cookbook', exposure: 'public');

        $this->assertSame(2, DomainMount::query()->where('domain_id', $domain->id)->count());
        $this->assertTrue($this->refreshed($domain)->shared_origin, '§8.10.20 derives the flag from the mount count');
        // 🛑 RM-226: the operator's acknowledgement is recorded with the flag.
        $this->assertNotNull($this->refreshed($domain)->shared_origin_acknowledged_at, '§8.10.20: the acknowledgement is recorded');
        $this->assertNotNull($domain->shared_origin_acknowledged_at, 'and the caller holds what was stored');
        $this->assertTrue($domain->shared_origin, 'and the caller holds what was stored');
        $this->assertTrue(SharedOrigin::isConsistent($this->refreshed($domain)));

        // Back to one mount, and the flag goes with the second.
        $this->domains->unmount(DomainMount::query()->where('project_id', $second->id)->sole());
        $this->assertFalse($this->refreshed($domain)->shared_origin, 'one mount left');
        $this->assertNull($this->refreshed($domain)->shared_origin_acknowledged_at, 'cleared, so a hostname shared again is acknowledged again');
    }

    /**
     * 🛑 RM-600 (§8.10.20): a public project with a members-only component
     * under a sub-path is not one privacy level, so another public project
     * may not share its hostname. Asked only about the path '', it looked
     * public, and a script from the other project's repository could read
     * the members' pages same-origin in a signed-in reader's browser.
     */
    public function test_a_members_only_component_below_a_public_root_is_another_privacy_level(): void
    {
        $handbook = $this->project('handbook', AccessLevel::Public);
        $version = ProjectVersion::query()->where('project_id', $handbook->id)->sole();

        $manifest = ProjectVersionManifest::query()->create([
            'organisation_id' => $this->organisation->id,
            'project_version_id' => $version->id,
            'revision' => 1,
            'mounts_json' => ['mounts' => [
                ['mount_path' => '', 'build_id' => null, 'is_primary' => true, 'min_access' => 'public'],
                ['mount_path' => 'internal', 'build_id' => null, 'is_primary' => false, 'min_access' => 'members'],
            ]],
        ]);
        $version->forceFill(['published' => true, 'published_manifest_id' => $manifest->id])->save();

        $domain = $this->domain();
        $this->domains->mount($domain, $handbook);

        try {
            $this->domains->mount($domain, $this->project('cookbook', AccessLevel::Public), 'cookbook', exposure: 'public');
            $this->fail('🛑 a public project shared a hostname with a members-only component');
        } catch (DomainRefused $refused) {
            $this->assertSame(DomainRejection::SharedOriginExposureMismatch, $refused->rejection);
        }
    }

    /**
     * 🛑 A removal is never refused, even from a hostname that already mixes
     * levels.
     *
     * The mounts here are written directly, as rows written before the check
     * existed, or restored from a backup, could be, and their stored
     * exposures differ as well as their levels. A detach that re-ran the
     * mount-time check on those strings after the delete committed would
     * throw, and skip the routing bump and the audit entry.
     */
    public function test_detaching_from_a_hostname_that_already_mixes_levels_is_never_refused(): void
    {
        $domain = $this->domain();

        $this->mountDirectly($domain, $this->project('handbook', AccessLevel::Public), '');
        $this->mountDirectly($domain, $this->project('runbooks', AccessLevel::Restricted), 'runbooks', 'restricted');
        $detached = $this->mountDirectly($domain, $this->project('cookbook', AccessLevel::Public), 'cookbook');

        $this->domains->unmount($detached);

        $this->assertSame(2, DomainMount::query()->where('domain_id', $domain->id)->count());
        $this->assertTrue($this->refreshed($domain)->shared_origin, 'two mounts remain, so the hostname is still shared');
        $this->assertTrue(SharedOrigin::isConsistent($this->refreshed($domain)));
        $this->assertSame(1, $this->auditCount('domain.unmounted'));
    }

    // ------------------------------------------------------------- fixtures

    /** A project at one visibility, with one version at the same visibility. */
    /**
     * 🛑 §8.10.20: "Cross-organisation mounts on one hostname MUST NOT be
     * permitted." The tenant scope stops a caller naming another
     * organisation's project, so these are written in an installation-wide
     * unit of work, where nothing else would stop them. At a free prefix the
     * shared-origin check refuses; at a taken one the database index does,
     * and both are named as the cross-tenant refusal they are.
     */
    public function test_a_project_from_another_organisation_is_refused_at_any_prefix(): void
    {
        $ours = $this->project('handbook', AccessLevel::Public);
        $domain = $this->domain();
        $this->domains->mount($domain, $ours);

        $other = Organisation::query()->create(['name' => 'Other Co', 'slug' => 'other-'.bin2hex(random_bytes(4))]);
        $this->context->for($other->id);
        $theirs = $this->project('theirs', AccessLevel::Public);
        $this->context->for($this->organisation->id);

        foreach (['a free prefix' => 'theirs', 'the taken prefix' => ''] as $case => $prefix) {
            try {
                $this->context->acrossAllOrganisations(fn () => $this->domains->mount($domain, $theirs, $prefix));
                $this->fail('🛑 §8.10.20: two organisations on one hostname, at '.$case);
            } catch (DomainRefused $refused) {
                $this->assertSame('domain.shared_origin_cross_tenant', $refused->identifier(), $case);
            }
        }

        $this->assertSame(0, $this->context->acrossAllOrganisations(
            static fn (): int => DomainMount::query()->where('project_id', $theirs->id)->count(),
        ), '🛑 nothing of the refused mounts survives');
        $this->assertFalse($this->refreshed($domain)->shared_origin);
    }

    /**
     * Detaching a project bumps it and every project left on the hostname,
     * because each one's routing named the detached one's prefix. Nobody
     * acting is the system acting, and the audit entry says which mount
     * went. A project's only mount leaves no successor to promote.
     */
    public function test_a_detach_bumps_the_detached_project_and_every_one_left(): void
    {
        $domain = $this->domain();
        $left = $this->project('handbook', AccessLevel::Public);
        $detached = $this->project('cookbook', AccessLevel::Public);
        $this->domains->mount($domain, $left);
        $mount = $this->domains->mount($domain, $detached, 'cookbook');

        $before = [$this->routingEpoch($left), $this->routingEpoch($detached)];
        $this->domains->unmount($mount);

        $this->assertGreaterThan($before[0], $this->routingEpoch($left), 'the project left on the hostname');
        $this->assertGreaterThan($before[1], $this->routingEpoch($detached), 'the detached project');

        $audit = DB::table('audit_events')->where('action', 'domain.unmounted')->where('subject_id', $mount->id)->sole();
        $payload = json_decode((string) $audit->payload, true);
        $this->assertIsArray($payload);
        ksort($payload);

        $this->assertSame('system', $audit->actor_type);
        $this->assertSame(
            ['host' => $domain->host, 'path_prefix' => 'cookbook', 'project' => Uuid::toText($detached->id), 'was_canonical' => true],
            $payload,
        );
        $this->assertSame(0, DB::table('domain_events')->where('event', 'mode_changed')->where('organisation_id', $this->organisation->id)->count(), 'nothing to promote');
    }

    /**
     * §10.5: one mount per path prefix of a hostname. A second at a taken
     * prefix is refused by the index and named for what it is: not the
     * canonical rule, which a first mount's INSERT happens to mention, and
     * not the cross-tenant rule, which needs a second organisation.
     */
    public function test_a_taken_prefix_is_refused_by_name(): void
    {
        $domain = $this->domain();
        $this->domains->mount($domain, $this->project('handbook', AccessLevel::Public));
        $guide = $this->project('guide', AccessLevel::Public);

        try {
            $this->domains->mount($domain, $guide);
            $this->fail('§10.5: two mounts at one prefix');
        } catch (DomainRefused $refused) {
            $this->assertSame('domain.path_prefix_taken', $refused->identifier());
        }

        $this->assertSame(0, DomainMount::query()->where('project_id', $guide->id)->count());
    }

    /**
     * §8.10.3: one canonical mount per project. Two requests can both see
     * none and both insert one; the database index refuses the second, and
     * the refusal names the canonical rule. The race is staged by committing
     * the competing row as the second insert begins.
     */
    public function test_a_canonical_mount_raced_in_first_is_refused_by_name(): void
    {
        $project = $this->project('handbook', AccessLevel::Public);
        $first = $this->domain();
        $second = $this->domain();
        $raced = false;

        Event::listen('eloquent.creating: '.DomainMount::class, function () use (&$raced, $first, $project): void {
            if ($raced) {
                return;
            }

            $raced = true;
            $this->mountDirectly($first, $project, '', mode: 'canonical');
        });

        try {
            $this->domains->mount($second, $project);
            $this->fail('§8.10.3: two canonical mounts for one project');
        } catch (DomainRefused $refused) {
            $this->assertSame('domain.canonical_mount_exists', $refused->identifier());
        }

        $this->assertTrue($raced, 'the competing insert ran');
        $this->assertSame(0, DomainMount::query()->where('domain_id', $second->id)->count());
    }

    /**
     * A mount whose project row cannot be read has no privacy level to
     * compare, so a second mount beside it is refused rather than admitted.
     * Only a broken foreign key leaves one, so the row is broken here on
     * purpose.
     */
    public function test_a_mount_whose_project_cannot_be_read_refuses_a_neighbour(): void
    {
        $domain = $this->domain();
        $gone = $this->project('gone', AccessLevel::Public);
        $this->mountDirectly($domain, $gone, '', mode: 'canonical');
        $this->withoutForeignKeys(static fn () => DB::table('projects')->where('id', $gone->id)->delete());

        try {
            $this->domains->mount($domain, $this->project('handbook', AccessLevel::Public), 'handbook');
            $this->fail('a mount beside an unreadable one was admitted');
        } catch (DomainRefused $refused) {
            $this->assertSame('domain.shared_origin_exposure_mismatch', $refused->identifier());
            $this->assertStringContainsString('cannot be read', $refused->getMessage());
        }

        $this->assertSame([bin2hex($gone->id)], SharedOrigin::projectsRefusingAnonymousReaders($domain), 'named by its id when its slug is gone');
    }

    /**
     * 🛑 §8.11's passthrough question, asked of the hostname: which of its
     * projects turn an anonymous reader away? A project that does is named;
     * TLS passthrough is refused on its account, because a shared cache
     * would otherwise hold what only some readers may see.
     */
    public function test_the_projects_refusing_anonymous_readers_are_named(): void
    {
        $domain = $this->domain();
        $this->assertSame([], SharedOrigin::projectsRefusingAnonymousReaders($domain), 'no mounts, nobody refused');

        $public = $this->project('handbook', AccessLevel::Public);
        $this->mountDirectly($domain, $public, '', mode: 'canonical');
        $this->assertSame([], SharedOrigin::projectsRefusingAnonymousReaders($domain), 'a public project');

        $members = $this->project('runbooks', AccessLevel::Members);
        $this->mountDirectly($domain, $members, 'runbooks');
        $narrowed = $this->project('notes', AccessLevel::Public);
        $this->mountDirectly($domain, $narrowed, 'notes', 'members');

        $this->assertEqualsCanonicalizing(
            [$members->slug, $narrowed->slug],
            SharedOrigin::projectsRefusingAnonymousReaders($domain),
            'a members project, and a public one its mount narrows',
        );
    }

    /**
     * Only the versions a mount serves count. A restricted version outside a
     * mount's version scope is not on the hostname; a preview version is on
     * a preview host only. A scope that names no string serves every
     * version, as the mount write treats it.
     */
    public function test_only_the_versions_a_mount_serves_are_asked_about(): void
    {
        $domain = $this->domain();
        $project = $this->project('handbook', AccessLevel::Public);
        $mount = $this->mountDirectly($domain, $project, '', mode: 'canonical');
        $this->version($project, 'v2', 'channel', AccessLevel::Restricted);
        $this->version($project, 'pr-7', 'preview', AccessLevel::Restricted);

        $scopes = [
            null => [$project->slug],
            '["v1"]' => [],
            '{"only": "v1"}' => [],
            '["v1", "v2"]' => [$project->slug],
            '[3, null, ["v1"]]' => [$project->slug],
            '"v1"' => [$project->slug],
        ];

        foreach ($scopes as $scope => $refusing) {
            DB::table('domain_mounts')->where('id', $mount->id)->update(['version_scope' => $scope === '' ? null : $scope]);

            $this->assertSame($refusing, SharedOrigin::projectsRefusingAnonymousReaders($domain), 'scope '.json_encode($scope));
        }

        DB::table('domain_mounts')->where('id', $mount->id)->update(['version_scope' => null]);
        DB::table('project_versions')->where('project_id', $project->id)->where('slug', 'v2')->update(['visibility' => 'public']);
        $this->assertSame([], SharedOrigin::projectsRefusingAnonymousReaders($domain), '🛑 the restricted preview is not on this host');
    }

    // ------------------------------------------------ RM-229: after the mount

    /**
     * 🛑 A project made restricted beside a public one is refused, and the
     * refusal leaves nothing behind.
     *
     * The mount-time check passed: both were public. Before RM-229 the
     * visibility change then split the origin with no check at all.
     */
    public function test_a_project_made_restricted_on_a_shared_hostname_is_refused(): void
    {
        $domain = $this->domain();
        $this->domains->mount($domain, $this->project('handbook', AccessLevel::Public));
        $runbooks = $this->project('runbooks', AccessLevel::Public);
        $this->domains->mount($domain, $runbooks, 'runbooks');
        $authzBefore = $this->authzEpoch($runbooks);

        try {
            app(Projects::class)->setVisibility($runbooks, AccessLevel::Restricted);
            $this->fail('🛑 §8.10.20: a visibility change split one origin into two privacy levels');
        } catch (DomainRefused $refused) {
            $this->assertSame(AbuseCorpus::expect('domain-008'), $refused->identifier());
            $this->assertStringContainsString($domain->host.' mixes', $refused->getMessage());
        }

        $this->assertSame('public', DB::table('projects')->where('id', $runbooks->id)->value('visibility'));
        $this->assertSame($authzBefore, $this->authzEpoch($runbooks), 'no epoch bump survives the refusal');
        $this->assertSame(0, $this->auditCount('project.visibility.changed'));
    }

    /**
     * 🛑 The recheck holds the hostname's lock, the one admit() takes, so a
     * visibility change and a mount arriving on the same hostname are
     * serialised. Unlocked, each would check the other's committed state and
     * both would pass, leaving the hostname split.
     */
    public function test_a_visibility_change_takes_the_shared_hostnames_lock(): void
    {
        $domain = $this->domain();
        $this->domains->mount($domain, $this->project('handbook', AccessLevel::Public));
        $runbooks = $this->project('runbooks', AccessLevel::Public);
        $this->domains->mount($domain, $runbooks, 'runbooks');

        $locks = 0;
        DB::listen(static function (QueryExecuted $query) use (&$locks): void {
            if (str_contains($query->sql, 'from `domains`') && str_ends_with($query->sql, 'for update')) {
                $locks++;
            }
        });

        try {
            app(Projects::class)->setVisibility($runbooks, AccessLevel::Restricted);
            $this->fail('🛑 §8.10.20: a visibility change split one origin into two privacy levels');
        } catch (DomainRefused) {
            // The refusal is the test above's subject; this one is about what was held while it was decided.
        }

        $this->assertSame(1, $locks, 'the recheck locks the one shared hostname before it reads its mounts');
    }

    /** The same change on a hostname of its own is not this rule's business. */
    public function test_a_project_with_a_hostname_of_its_own_changes_visibility_freely(): void
    {
        $this->domains->mount($this->domain(), $this->project('handbook', AccessLevel::Public));
        $alone = $this->project('runbooks', AccessLevel::Public);
        $this->domains->mount($this->domain(), $alone);

        app(Projects::class)->setVisibility($alone, AccessLevel::Restricted);

        $this->assertSame('restricted', DB::table('projects')->where('id', $alone->id)->value('visibility'));
    }

    /** 🛑 A version is a conjunct of its own: one made restricted is refused too. */
    public function test_a_version_made_restricted_on_a_shared_hostname_is_refused(): void
    {
        $domain = $this->domain();
        $this->domains->mount($domain, $this->project('handbook', AccessLevel::Public));
        $runbooks = $this->project('runbooks', AccessLevel::Public);
        $this->domains->mount($domain, $runbooks, 'runbooks');
        $version = ProjectVersion::query()->where('project_id', $runbooks->id)->sole();

        try {
            app(VersionOperations::class)->setVisibility($version, AccessLevel::Restricted);
            $this->fail('🛑 §8.10.20: a version visibility change split one origin');
        } catch (DomainRefused $refused) {
            $this->assertSame(AbuseCorpus::expect('domain-008'), $refused->identifier());
        }

        $this->assertSame('public', DB::table('project_versions')->where('id', $version->id)->value('visibility'));
        $this->assertFalse(
            (bool) DB::table('projects')->where('id', $runbooks->id)->value('has_ever_been_guarded'),
            '§8.6.3\'s latch is part of the write, and goes with it',
        );
    }

    /**
     * 🛑 A reader policy is a privacy level too, and a refused one is not
     * cached under the epoch its transaction bumped.
     *
     * The bump is `authz_epoch + 1` on the row, so after the rollback the
     * next committed bump reaches the same number. A policy cached inside the
     * refused write would then be served under it: a zero-rule policy that
     * never existed, denying every reader of a public project.
     */
    public function test_a_reader_policy_on_a_shared_hostname_is_refused_and_never_cached(): void
    {
        $domain = $this->domain();
        $this->domains->mount($domain, $this->project('handbook', AccessLevel::Public));
        $partners = $this->project('partners', AccessLevel::Public);
        $this->domains->mount($domain, $partners, 'partners');
        $policies = app(ReaderPolicies::class);

        try {
            $policies->createFor($partners);
            $this->fail('🛑 §8.10.20: a zero-rule policy turned anonymous readers away from half a hostname');
        } catch (DomainRefused $refused) {
            $this->assertSame(AbuseCorpus::expect('domain-008'), $refused->identifier());
        }

        $this->assertNull($policies->policyRow($partners), 'the policy went with the refusal');

        Invalidation::bumpAuthz(projectId: (string) $partners->id, cause: 'test', organisationId: (string) $this->organisation->id);

        $this->assertFalse(
            $policies->forProject((string) $partners->id, $this->authzEpoch($partners))->exists,
            '🛑 the refused write\'s policy was cached under an epoch a real bump has now reached',
        );
    }

    /** 🛑 And removing the rule that kept a project open is refused the same way. */
    public function test_removing_the_rule_that_kept_a_project_open_is_refused(): void
    {
        $domain = $this->domain();
        $partners = $this->project('partners', AccessLevel::Public);
        $policies = app(ReaderPolicies::class);
        $policies->createFor($partners);
        $rule = $policies->addRule($partners, label: 'everyone', allow: true, requirement: ['leaf' => 'public']);

        $this->domains->mount($domain, $this->project('handbook', AccessLevel::Public));
        $this->domains->mount($domain, $partners, 'partners');

        try {
            $policies->removeRule($partners, $rule);
            $this->fail('🛑 §8.10.20: removing the open rule split one origin');
        } catch (DomainRefused $refused) {
            $this->assertSame(AbuseCorpus::expect('domain-008'), $refused->identifier());
        }

        $this->assertNotNull($policies->ruleRow($rule), 'the rule is still there');
    }

    /**
     * 🛑 `docup:doctor` names a hostname that already mixes levels: rows
     * written before RM-229, or a version discovery created.
     */
    public function test_doctor_fails_on_a_shared_hostname_that_mixes_levels(): void
    {
        $domain = $this->domain();
        $this->mountDirectly($domain, $this->project('handbook', AccessLevel::Public), '');
        $this->mountDirectly($domain, $this->project('runbooks', AccessLevel::Restricted), 'runbooks');
        DB::table('domains')->where('id', $domain->id)->update(['shared_origin' => true, 'shared_origin_acknowledged_at' => now()]);

        $this->assertSame(
            DomainRejection::SharedOriginExposureMismatch->identifier().': '.$domain->host.' mixes public and restricted',
            SharedOrigin::mismatch($this->refreshed($domain)),
            'doctor quotes the refusal admit() would have thrown, identifier first',
        );

        $this->context->forget();
        Artisan::call('docup:doctor', ['--json' => true]);
        $this->context->for($this->organisation->id);

        /** @var list<array{check?: string, status?: string, detail?: string}> $results */
        $results = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
        $row = array_values(array_filter($results, static fn (array $r): bool => ($r['check'] ?? null) === 'Shared origins'))[0] ?? [];

        $this->assertSame('fail', $row['status'] ?? null, (string) ($row['detail'] ?? 'no Shared origins row'));
        $this->assertStringContainsString($domain->host, (string) ($row['detail'] ?? ''));
    }

    /** And one that agrees is not named. */
    public function test_a_shared_hostname_at_one_level_has_no_mismatch(): void
    {
        $domain = $this->domain();
        $this->domains->mount($domain, $this->project('handbook', AccessLevel::Public));
        $this->domains->mount($domain, $this->project('cookbook', AccessLevel::Public), 'cookbook');

        $this->assertNull(SharedOrigin::mismatch($this->refreshed($domain)));
        $this->assertNull(SharedOrigin::mismatch($this->domain()), 'no mounts, nothing to compare');
    }

    private function authzEpoch(Project $project): int
    {
        return (int) DB::table('projects')->where('id', $project->id)->value('authz_epoch');
    }

    private function project(string $name, AccessLevel $visibility): Project
    {
        $project = Project::query()->create([
            'slug' => $name.'-'.bin2hex(random_bytes(3)),
            'name' => ucfirst($name),
            'visibility' => $visibility->value,
        ]);

        (new ProjectVersion)->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'project_id' => $project->id,
            'slug' => 'v1',
            'kind' => 'channel',
            'language' => 'en',
            'active' => true,
            'listed' => true,
            'published' => false,
            'visibility' => $visibility->value,
        ])->save();

        return $project;
    }

    private function domain(): Domain
    {
        return $this->domains->add($this->organisation->id, 'shared-'.bin2hex(random_bytes(4)).'.example');
    }

    /** A mount written as a row, bypassing every check. */
    private function mountDirectly(
        Domain $domain,
        Project $project,
        string $prefix,
        string $exposure = 'inherit',
        string $mode = 'serve',
    ): DomainMount {
        $id = Uuid::v7();

        DB::table('domain_mounts')->insert([
            'id' => $id,
            'organisation_id' => $this->organisation->id,
            'domain_id' => $domain->id,
            'project_id' => $project->id,
            'path_prefix' => $prefix,
            'mode' => $mode,
            'mount_exposure' => $exposure,
            'position' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return DomainMount::query()->whereKey($id)->firstOrFail();
    }

    private function version(Project $project, string $slug, string $kind, AccessLevel $visibility): void
    {
        (new ProjectVersion)->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'project_id' => $project->id,
            'slug' => $slug,
            'kind' => $kind,
            'language' => 'en',
            'active' => true,
            'listed' => true,
            'published' => false,
            'visibility' => $visibility->value,
        ])->save();
    }

    /**
     * Runs one write with foreign keys unchecked, to leave a row a broken
     * key would. Session-scoped, and put back however the write ends.
     */
    private function withoutForeignKeys(callable $write): void
    {
        DB::statement('SET FOREIGN_KEY_CHECKS = 0');

        try {
            $write();
        } finally {
            DB::statement('SET FOREIGN_KEY_CHECKS = 1');
        }
    }

    private function refreshed(Domain $domain): Domain
    {
        return Domain::query()->whereKey($domain->id)->firstOrFail();
    }

    private function routingEpoch(Project $project): int
    {
        return (int) DB::table('projects')->where('id', $project->id)->value('routing_epoch');
    }

    private function auditCount(string $action): int
    {
        return DB::table('audit_events')
            ->where('organisation_id', $this->organisation->id)
            ->where('action', $action)
            ->count();
    }
}
