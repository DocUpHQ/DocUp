<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Analytics\AnalyticsReports;
use App\Audit\ActorType;
use App\Audit\Audit;
use App\Auth\ApiTokens;
use App\Auth\Capability;
use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Branding\TokenRegistry;
use App\Models\Organisation;
use App\Models\User;
use App\Support\Uuid;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * §8.19.1's three reporting families over the API (RM-26 O-05):
 * analytics, audit export and the branding-token catalogue, and RM-145's
 * visitor-days.
 *
 * The OpenAPI live walk proves the shapes. This file proves what a shape
 * cannot: who may read each, that the audit chain is the token's own
 * organisation's and still links page to page, and that a per-window visitor
 * figure is named for what it counts.
 */
final class ReportingApiTest extends TestCase
{
    use DatabaseTransactions;

    private OrganisationContext $context;

    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();

        $this->operator = User::query()->create([
            'name' => 'Operator',
            'email' => 'reports-'.bin2hex(random_bytes(4)).'@example.test',
            'password' => 'x',
        ]);

        DB::table('role_assignments')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => null,
            'subject_type' => 'user',
            'subject_id' => $this->operator->id,
            'scope_type' => 'installation',
            'scope_id' => null,
            'role' => Role::InstallationOwner->value,
            'source' => 'manual',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->context->forget();
    }

    protected function tearDown(): void
    {
        $this->context->forget();

        parent::tearDown();
    }

    /**
     * 🛑 §6 gives analytics to the project admin. A token that may only view
     * the project does not read what its readers searched for.
     */
    public function test_analytics_needs_the_project_admin_capability(): void
    {
        [$organisation, $token, $project] = $this->projectOf();
        $viewer = $this->mintFor($organisation, [Capability::OrganisationView, Capability::ProjectView]);

        $this->withToken($viewer)->getJson('/api/v3/projects/'.$project.'/analytics')->assertForbidden();

        $this->withToken($token)
            ->getJson('/api/v3/projects/'.$project.'/analytics?days=7')
            ->assertOk()
            ->assertJsonPath('data.days', 7)
            ->assertJsonPath('data.k_anonymity', app(AnalyticsReports::class)->threshold());
    }

    /**
     * 🛑 RM-634 (§8.19.1): the analytics switches by script, as the dashboard
     * sets them, with the same audit row. They could only be clicked.
     */
    public function test_the_analytics_switches_are_set_through_the_api_and_audited(): void
    {
        Storage::fake('artifacts');
        [$organisation, $token, $project] = $this->projectOf();
        $viewer = $this->mintFor($organisation, [Capability::OrganisationView, Capability::ProjectView]);
        $switches = ['analytics_enabled' => true, 'broken_link_reports_enabled' => true];

        $this->withToken($viewer)->patchJson('/api/v3/projects/'.$project.'/analytics', $switches)->assertForbidden();

        $this->withToken($token)
            ->patchJson('/api/v3/projects/'.$project.'/analytics', $switches)
            ->assertOk()
            ->assertJsonPath('data.analytics_enabled', true)
            ->assertJsonPath('data.broken_link_reports_enabled', true);

        $this->context->spanAllOrganisations();
        $this->assertSame(1, DB::table('audit_events')->where('action', 'project.analytics.changed')->count());

        $this->withToken($token)
            ->patchJson('/api/v3/projects/'.$project.'/analytics', ['analytics_enabled' => 'sometimes'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['analytics_enabled', 'broken_link_reports_enabled']);
    }

    public function test_an_analytics_window_beyond_retention_is_refused(): void
    {
        [, $token, $project] = $this->projectOf();

        $this->withToken($token)
            ->getJson('/api/v3/projects/'.$project.'/analytics?days=100000')
            ->assertStatus(422)
            ->assertJsonValidationErrors('days');
    }

    public function test_another_organisations_analytics_are_not_found(): void
    {
        [, $token] = $this->projectOf();
        [, , $theirs] = $this->projectOf();

        $this->withToken($token)->getJson('/api/v3/projects/'.$theirs.'/analytics')->assertNotFound();
    }

    /**
     * 🛑 RM-145 (D1-14): the hash is salted per day, so one reader on seven
     * days is seven hashes. The per-page and per-domain figure counts
     * reader-days, and the field says so rather than calling it visitors.
     */
    public function test_one_reader_on_seven_days_is_seven_visitor_days_not_seven_visitors(): void
    {
        [$organisation, $token, $project] = $this->projectOf();
        $projectId = Uuid::toBytes($project);
        $domainId = Uuid::v7();
        $today = CarbonImmutable::now('UTC')->startOfDay();

        DB::table('domains')->insert([
            'id' => $domainId,
            'organisation_id' => $organisation->id,
            'host' => 'reports-'.bin2hex(random_bytes(3)).'.example',
            'kind' => 'default_subdomain',
            'state' => 'active',
            'verified_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        for ($back = 0; $back < 7; $back++) {
            DB::table('page_views')->insert([
                'id' => Uuid::v7(),
                'project_id' => $projectId,
                'domain_id' => $domainId,
                'day' => $today->subDays($back)->toDateString(),
                'path' => '/install/',
                // A new identity each day, as the daily salt produces.
                'visitor_hash' => random_bytes(32),
                'views' => 2,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $report = $this->withToken($token)
            ->getJson('/api/v3/projects/'.$project.'/analytics?days=7')
            ->assertOk()
            ->json('data');

        $this->assertIsArray($report);
        $this->assertSame([['path' => '/install/', 'views' => 14, 'visitor_days' => 7]], $report['pages']);
        $this->assertIsArray($report['domains'][0] ?? null);
        $this->assertSame(7, $report['domains'][0]['visitor_days']);
        $this->assertArrayNotHasKey('visitors', $report['domains'][0]);
    }

    /**
     * 🛑 §8.22.1: the chain is the token's own organisation's, and its pages
     * link: each record's `prev_hash` is the previous record's `hash`, across
     * a page boundary too.
     */
    public function test_the_audit_export_is_the_tokens_own_chain_and_links_across_pages(): void
    {
        [$organisation, $token] = $this->projectOf();
        [$other] = $this->projectOf();

        for ($i = 0; $i < 3; $i++) {
            Audit::record(
                action: 'test.reporting.event',
                actorType: ActorType::System,
                organisationId: (string) $organisation->id,
                payload: ['n' => (string) $i],
            );
        }

        Audit::record(
            action: 'test.reporting.theirs',
            actorType: ActorType::System,
            organisationId: (string) $other->id,
        );

        $records = [];
        $after = null;

        do {
            $page = $this->withToken($token)
                ->getJson('/api/v3/audit-events?limit=2'.($after === null ? '' : '&after='.$after))
                ->assertOk();

            /** @var list<array<string, mixed>> $data */
            $data = $page->json('data');
            $records = [...$records, ...$data];
            $after = $page->json('next_after');
        } while ($after !== null);

        $actions = array_column($records, 'action');
        $this->assertNotContains('test.reporting.theirs', $actions, 'another organisation\'s event was exported');
        $this->assertSame(3, count(array_keys($actions, 'test.reporting.event', true)));

        for ($i = 1, $n = count($records); $i < $n; $i++) {
            $this->assertSame(
                $records[$i - 1]['hash'],
                $records[$i]['prev_hash'],
                'record '.$i.' does not link to the one before it',
            );
            $this->assertSame((int) $records[$i - 1]['sequence'] + 1, (int) $records[$i]['sequence']);
        }

        $this->assertSame(bin2hex($organisation->id), $records[0]['chain_key']);
    }

    public function test_the_audit_export_needs_audit_read(): void
    {
        [$organisation] = $this->projectOf();
        $viewer = $this->mintFor($organisation, [Capability::OrganisationView, Capability::ProjectView]);

        $this->withToken($viewer)->getJson('/api/v3/audit-events')->assertForbidden();
    }

    /** §8.15.3: any member reads the catalogue, and it is the registry's. */
    public function test_the_branding_token_catalogue_is_the_registry(): void
    {
        [$organisation] = $this->projectOf();
        $viewer = $this->mintFor($organisation, [Capability::OrganisationView]);

        $tokens = $this->withToken($viewer)->getJson('/api/v3/branding-tokens')->assertOk()->json('data');

        $this->assertIsArray($tokens);
        $this->assertSame(
            array_keys(TokenRegistry::all()),
            array_column($tokens, 'name'),
        );
    }

    /**
     * @return array{0: Organisation, 1: string, 2: string}
     */
    private function projectOf(): array
    {
        $this->context->spanAllOrganisations();

        $organisation = Organisation::query()->create([
            'slug' => 'reports-'.bin2hex(random_bytes(4)),
            'name' => 'Reports Co',
            'default_timezone' => 'UTC',
        ]);

        $this->context->forget();

        $token = $this->mintFor($organisation);

        $project = $this->withToken($token)
            ->postJson('/api/v3/projects', ['slug' => 'manual', 'name' => 'The Manual'])
            ->assertCreated()
            ->json('data.id');

        return [$organisation, $token, (string) $project];
    }

    /**
     * @param  list<Capability>|null  $capabilities
     */
    private function mintFor(Organisation $organisation, ?array $capabilities = null): string
    {
        $this->context->for($organisation->id);

        [, $plaintext] = app(ApiTokens::class)->mint(
            user: $this->operator,
            organisation: $organisation,
            name: 'reports-'.bin2hex(random_bytes(3)),
            capabilities: $capabilities ?? [
                Capability::OrganisationView,
                Capability::ProjectView,
                Capability::ProjectCreate,
                Capability::ProjectUpdate,
                Capability::AuditRead,
            ],
        );

        $this->context->forget();

        return (string) $plaintext;
    }
}
