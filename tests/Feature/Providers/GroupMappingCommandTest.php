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

    /**
     * 🛑 RM-817: on an installation-wide method a reader group names the
     * organisation it is for, or it is refused; with one, the list says which.
     */
    public function test_an_installation_methods_reader_group_names_its_organisation(): void
    {
        $context = app(OrganisationContext::class);
        $context->spanAllOrganisations();
        $installation = app(Bindings::class)->create(
            scopeType: 'installation',
            scopeId: null,
            type: 'portal_session',
            name: 'Everybody\'s staff',
        );
        $context->forget();

        $arguments = ['binding' => Uuid::toText($installation), 'provider_group' => 'staff', '--reader-group' => 'staff'];

        $this->assertSame(1, Artisan::call('docup:auth:map-group', $arguments, new BufferedOutput));
        $this->assertCount(0, app(GroupMappings::class)->forBinding($installation));

        $this->assertSame(0, Artisan::call('docup:auth:map-group', $arguments + ['--organisation' => Uuid::toText($this->organisation->id)], new BufferedOutput));
        $mapped = app(GroupMappings::class)->forBinding($installation);
        $this->assertCount(1, $mapped);
        $this->assertSame($this->organisation->id, $mapped[0]['organisation_id']);

        // The same group for a second organisation is a second mapping, not a duplicate (RM-817's unique key).
        $context->spanAllOrganisations();
        $second = Organisation::query()->create(['name' => 'Second Co', 'slug' => 'second-'.bin2hex(random_bytes(3))]);
        $context->forget();
        $this->assertSame(0, Artisan::call('docup:auth:map-group', $arguments + ['--organisation' => Uuid::toText($second->id)], new BufferedOutput));
        $this->assertCount(2, app(GroupMappings::class)->forBinding($installation));

        $output = new BufferedOutput;
        Artisan::call('docup:auth:map-group', ['binding' => Uuid::toText($installation), '--list' => true], $output);
        $this->assertStringContainsString('for '.Uuid::toText($this->organisation->id), $output->fetch());
    }

    /** RM-817: an organisation's own method maps for that organisation only. */
    public function test_an_organisations_method_will_not_map_for_another(): void
    {
        $this->assertSame(1, Artisan::call('docup:auth:map-group', [
            'binding' => Uuid::toText($this->bindingId),
            'provider_group' => 'staff',
            '--reader-group' => 'staff',
            '--organisation' => Uuid::toText(Uuid::v7()),
        ], new BufferedOutput));

        $this->assertSame([], app(GroupMappings::class)->forBinding($this->bindingId));
    }
}
