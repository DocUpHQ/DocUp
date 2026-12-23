<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Providers;

use App\Auth\OrganisationContext;
use App\Auth\Providers\Bindings;
use App\Auth\Providers\Federation\GroupMappings;
use App\Models\Organisation;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

/**
 * §8.13.7 (RM-502): an operator can map a provider's group. Nothing could
 * write a mapping before, so `create_reader_and_map_groups` reconciled every
 * sign-in against an empty list and no provider reader reached `members`.
 */
final class GroupMappingCommandTest extends TestCase
{
    use DatabaseTransactions;

    private Organisation $organisation;

    private string $bindingId;

    protected function setUp(): void
    {
        parent::setUp();

        $context = app(OrganisationContext::class);
        $context->spanAllOrganisations();
        $this->organisation = Organisation::query()->create(['name' => 'Map Co', 'slug' => 'map-'.bin2hex(random_bytes(3))]);
        $this->bindingId = app(Bindings::class)->create(
            scopeType: 'organisation',
            scopeId: $this->organisation->id,
            type: 'portal_session',
            name: 'Map Co staff',
            organisationId: $this->organisation->id,
        );
        $context->forget();
    }

    public function test_a_group_is_mapped_listed_and_removed_with_a_record(): void
    {
        $output = new BufferedOutput;
        $this->assertSame(0, Artisan::call('docup:auth:map-group', [
            'binding' => Uuid::toText($this->bindingId),
            'provider_group' => 'engineers',
            '--reader-group' => 'engineering',
        ], $output));
        $this->assertMatchesRegularExpression('/^mapping=[0-9a-f-]{36}$/m', $output->fetch());

        $mapped = app(GroupMappings::class)->forBinding($this->bindingId);
        $this->assertSame([['engineers', 'group', 'engineering']], array_map(
            static fn (array $row): array => [$row['provider_group'], $row['target'], $row['target_value']],
            $mapped,
        ), 'sign-in reconciles against it');
        $this->assertTrue(DB::table('audit_events')->where('action', 'authz.group_mapping.added')->exists());

        Artisan::call('docup:auth:map-group', ['binding' => Uuid::toText($this->bindingId), '--list' => true], $output);
        $listed = $output->fetch();
        $this->assertStringContainsString("engineers\tgroup=engineering", $listed);

        $id = substr($listed, 0, 36);
        $this->assertSame(0, Artisan::call('docup:auth:map-group', ['binding' => Uuid::toText($this->bindingId), '--remove' => $id], $output));
        $this->assertSame([], app(GroupMappings::class)->forBinding($this->bindingId));
        $this->assertTrue(DB::table('audit_events')->where('action', 'authz.group_mapping.removed')->exists());
    }

    /** 🛑 A mapped role's scope lies in the binding's own organisation. */
    public function test_a_role_in_another_organisation_is_refused(): void
    {
        $output = new BufferedOutput;
        $code = Artisan::call('docup:auth:map-group', [
            'binding' => Uuid::toText($this->bindingId),
            'provider_group' => 'admins',
            '--role' => 'org_admin',
            '--scope' => 'organisation',
            '--scope-id' => Uuid::toText(Uuid::toBytes(Uuid::v7())),
        ], $output);

        $this->assertSame(1, $code);
        $this->assertSame([], app(GroupMappings::class)->forBinding($this->bindingId));
    }
}
