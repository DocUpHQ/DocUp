<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Access\AccessLeaf;
use App\Access\ComponentCeiling;
use App\Access\ReaderGate;
use App\Access\ReaderPolicies;
use App\Auth\OrganisationContext;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * What the reader-policy writes store and audit, and when the policy read is cached.
 *
 * RM-229 moved every write into a transaction with the shared-hostname
 * re-check, and the mutation gate found that nothing asserted what those
 * writes put in the row or the audit record, or that the read used inside
 * them skips the cache while every other read keeps it. A column dropped from
 * an insert, or a cache turned on for an uncommitted read, passed every test.
 */
final class ReaderPolicyWritesTest extends TestCase
{
    use DatabaseTransactions;

    private Project $project;

    private ReaderPolicies $policies;

    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        $organisation = Organisation::query()->create([
            'name' => 'Writes Co',
            'slug' => 'writes-'.bin2hex(random_bytes(3)),
        ]);

        app(OrganisationContext::class)->for($organisation->id);

        $this->actor = User::factory()->create();

        $this->project = Project::query()->create([
            'organisation_id' => $organisation->id,
            'slug' => 'manual',
            'name' => 'Manual',
            'visibility' => 'members',
        ]);

        $this->policies = app(ReaderPolicies::class);
    }

    #[Test]
    public function creating_a_policy_stores_the_whole_row_and_audits_the_escape_hatch(): void
    {
        $id = $this->policies->createFor($this->project, allowNetworkOnlyAccess: true, actorId: $this->actor->id);

        $row = DB::table('reader_policies')->where('id', $id)->first();

        $this->assertNotNull($row);
        $this->assertSame($this->project->organisation_id, $row->organisation_id);
        $this->assertSame($this->project->id, $row->project_id);
        $this->assertSame('closed', $row->fail_mode);
        $this->assertSame('deny', $row->default_effect);
        $this->assertSame(1, (int) $row->allow_network_only_access);
        $this->assertSame(0, (int) $row->epoch, 'a new policy starts at epoch 0; the authz epoch is the project\'s');
        $this->assertNotNull($row->created_at);
        $this->assertNotNull($row->updated_at);

        $this->assertSame('1', $this->auditPayload('reader_policy.created')['network_only'] ?? null);
    }

    #[Test]
    public function a_policy_without_the_escape_hatch_audits_it_as_off(): void
    {
        $this->policies->createFor($this->project, actorId: $this->actor->id);

        $this->assertSame('0', $this->auditPayload('reader_policy.created')['network_only'] ?? null);
    }

    #[Test]
    public function adding_a_rule_stores_every_column_and_audits_its_position_and_effect(): void
    {
        $this->policies->createFor($this->project);

        $id = $this->policies->addRule(
            project: $this->project,
            label: 'everyone reads v1',
            allow: true,
            requirement: ['leaf' => AccessLeaf::Public->value],
            versionSlugs: ['v1'],
            publicCacheMode: true,
            listedOverride: true,
            position: 7,
            grantTtlSeconds: 900,
            actorId: $this->actor->id,
        );

        $row = DB::table('reader_policy_rules')->where('id', $id)->first();

        $this->assertNotNull($row);
        $this->assertSame(900, (int) $row->grant_ttl_seconds);
        $this->assertSame('public', $row->cache_mode);
        $this->assertSame(1, (int) $row->listed_override);
        $this->assertSame('allow', $row->effect);
        $this->assertNotNull($row->created_at);
        $this->assertNotNull($row->updated_at);

        $payload = $this->auditPayload('reader_policy_rule.created');
        $this->assertSame(Uuid::toText($id), $payload['rule'] ?? null);
        $this->assertSame('7', $payload['position'] ?? null);
        $this->assertSame('allow', $payload['effect'] ?? null);
    }

    #[Test]
    public function a_deny_rule_is_stored_private_and_audited_as_a_denial(): void
    {
        $this->policies->createFor($this->project);

        $id = $this->policies->addRule(
            project: $this->project,
            label: 'nobody reads drafts',
            allow: false,
            requirement: ['leaf' => AccessLeaf::Public->value],
            versionSlugs: ['drafts'],
        );

        $row = DB::table('reader_policy_rules')->where('id', $id)->first();

        $this->assertNotNull($row);
        $this->assertSame('private', $row->cache_mode);
        $this->assertNull($row->listed_override);
        $this->assertSame('deny', $this->auditPayload('reader_policy_rule.created')['effect'] ?? null);
    }

    #[Test]
    public function removing_a_rule_says_whether_there_was_one_and_audits_only_a_real_removal(): void
    {
        $this->policies->createFor($this->project);
        $id = $this->policies->addRule(
            project: $this->project,
            label: 'everyone reads v1',
            allow: true,
            requirement: ['leaf' => AccessLeaf::Public->value],
            versionSlugs: ['v1'],
        );

        $this->assertFalse($this->policies->removeRule($this->project, Uuid::toBytes(Uuid::v7())), 'no such rule: nothing removed');
        $this->assertSame(0, DB::table('audit_events')->where('action', 'reader_policy_rule.deleted')->count());

        $this->assertTrue($this->policies->removeRule($this->project, $id, $this->actor->id));
        $this->assertSame(['rule' => Uuid::toText($id)], array_intersect_key($this->auditPayload('reader_policy_rule.deleted'), ['rule' => true]));
        $this->assertSame(0, DB::table('reader_policy_rules')->where('id', $id)->count());
    }

    /**
     * 🛑 The cache is the default and the uncached read is the exception
     * (RM-229): the serving path reads a policy per request and must not pay a
     * query for it, and only a caller inside a transaction that may roll back
     * may skip it.
     */
    #[Test]
    public function the_policy_read_is_cached_by_default_and_never_when_uncommitted(): void
    {
        $this->policies->createFor($this->project);
        $key = 'authz:policy:'.Uuid::toText((string) $this->project->id).':41';

        $this->policies->forProject((string) $this->project->id, 41, uncached: true);
        $this->assertFalse(Cache::has($key), 'an uncommitted read must store nothing');

        $this->policies->forProject((string) $this->project->id, 41);
        $this->assertTrue(Cache::has($key), 'the default read is the cached one');
    }

    #[Test]
    public function the_gate_reads_the_policy_through_the_cache_unless_told_otherwise(): void
    {
        $this->policies->createFor($this->project);
        $gate = app(ReaderGate::class);
        $key = 'authz:policy:'.Uuid::toText((string) $this->project->id).':42';

        $read = fn (bool $uncommitted): bool => $gate->anonymousMayRead(
            projectId: (string) $this->project->id,
            projectVisibility: 'public',
            versionVisibility: 'public',
            mountExposure: 'public',
            versionSlug: 'v1',
            authzEpoch: 42,
            componentCeiling: ComponentCeiling::none(),
            uncommitted: $uncommitted,
        );

        $read(true);
        $this->assertFalse(Cache::has($key));

        $gate->anonymousMayRead(
            projectId: (string) $this->project->id,
            projectVisibility: 'public',
            versionVisibility: 'public',
            mountExposure: 'public',
            versionSlug: 'v1',
            authzEpoch: 42,
            componentCeiling: ComponentCeiling::none(),
        );
        $this->assertTrue(Cache::has($key));
    }

    /**
     * The newest audit payload for an action, decoded.
     *
     * @return array<string, mixed>
     */
    private function auditPayload(string $action): array
    {
        $event = DB::table('audit_events')->where('action', $action)->orderByDesc('id')->first();
        $this->assertNotNull($event, 'no '.$action.' audit event');

        $payload = json_decode((string) $event->payload, true);
        $this->assertIsArray($payload);

        /** @var array<string, mixed> $payload */
        return $payload;
    }
}
