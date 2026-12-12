<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Domains;

use App\Access\ReaderPolicies;
use App\Auth\AccessLevel;
use App\Auth\OrganisationContext;
use App\Domains\DomainRefused;
use App\Domains\Domains;
use App\Domains\SharedOrigin;
use App\Models\Domain;
use App\Models\DomainMount;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Support\AbuseCorpus;
use Tests\TestCase;

/**
 * 🛑 §8.10.20's "one privacy level across those mounts", as a reader gets it
 * (Phase 40, L-09).
 *
 * > "A hostname carrying more than one domain mount MUST set a derived
 * > `shared_origin` flag requiring one organisation, one authentication
 * > profile and one privacy level across those mounts…"
 *
 * Until Phase 40 the level compared was the stored `mount_exposure`, whose
 * default is `inherit`, so a public project and a restricted one on their
 * defaults compared equal. And the check ran after the mount was saved,
 * outside any transaction, so a refused mount stayed in the table and was
 * served. Each test here fails against at least one of those two defects.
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
        }

        $this->assertSame(1, DomainMount::query()->where('domain_id', $domain->id)->count());
    }

    /**
     * And one level stored two ways is one level.
     *
     * `inherit` on a public project and an explicit `public` are different
     * strings and the same level. The comparison before Phase 40 refused this
     * pair, which is how a check on the wrong value fails in both directions.
     */
    public function test_two_projects_at_one_effective_level_share_a_hostname(): void
    {
        $first = $this->project('handbook', AccessLevel::Public);
        $second = $this->project('cookbook', AccessLevel::Public);
        $domain = $this->domain();

        $this->domains->mount($domain, $first);
        $this->domains->mount($domain, $second, 'cookbook', exposure: 'public');

        $this->assertSame(2, DomainMount::query()->where('domain_id', $domain->id)->count());
        $this->assertTrue($this->refreshed($domain)->shared_origin, '§8.10.20 derives the flag from the mount count');
        $this->assertTrue(SharedOrigin::isConsistent($this->refreshed($domain)));
    }

    /**
     * 🛑 A removal is never refused, even from a hostname that already mixes
     * levels.
     *
     * The mounts here are written directly, as a hostname shared before Phase
     * 40 could have been, and their stored exposures differ as well as their
     * levels. Before Phase 40, detaching one re-ran the mount-time check on
     * those strings after the delete had committed, threw, and skipped the
     * routing bump and the audit entry.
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
    ): DomainMount {
        $id = Uuid::v7();

        DB::table('domain_mounts')->insert([
            'id' => $id,
            'organisation_id' => $this->organisation->id,
            'domain_id' => $domain->id,
            'project_id' => $project->id,
            'path_prefix' => $prefix,
            'mode' => 'serve',
            'mount_exposure' => $exposure,
            'position' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return DomainMount::query()->whereKey($id)->firstOrFail();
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
