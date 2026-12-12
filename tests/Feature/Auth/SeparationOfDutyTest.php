<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Auth\InstallationOwners;
use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Auth\SeparationOfDuty;
use App\Auth\SessionStamps;
use App\Models\Organisation;
use App\Models\User;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\PendingCommand;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

/**
 * 🛑 §8.13.2's separation of duty, surfaced (Phase 42, RM-131 C-11).
 *
 * > "`installation_security_admin` MUST hold IdP configuration and audit
 * > export as a separation of duty from `installation_owner`. On a fresh
 * > single-operator install the owner holds both, and `doctor` MUST surface
 * > the combination as a finding."
 *
 * The walk an operator takes to resolve the finding is the test: the doctor
 * warns while one person holds both, the role commands hand the security
 * role to a second person and take it from the first, and the doctor passes.
 * Each command refuses a grantor without the authority, and the last owner
 * cannot be revoked.
 */
final class SeparationOfDutyTest extends TestCase
{
    use DatabaseTransactions;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        app(OrganisationContext::class)->spanAllOrganisations();

        // Only this test's installation roles: the doctor counts them all.
        DB::table('role_assignments')->where('scope_type', 'installation')->delete();

        $this->owner = $this->account('owner');
        app(InstallationOwners::class)->grant($this->owner, 'test');
        app(SeparationOfDuty::class)->grantFirstSecurityAdmin($this->owner, 'test');
    }

    protected function tearDown(): void
    {
        app(OrganisationContext::class)->forget();

        parent::tearDown();
    }

    public function test_the_doctor_warns_while_the_owner_holds_both(): void
    {
        $row = $this->doctorRow();

        $this->assertSame('warn', $row['status']);
        $this->assertStringContainsString('one person holds both', $row['detail']);
        $this->assertSame('SPEC 8.13.2', $row['ref']);
        $this->assertStringNotContainsString($this->owner->email, $row['detail'], 'the doctor counts, it never names');
    }

    public function test_the_doctor_warns_when_nobody_holds_the_security_role(): void
    {
        DB::table('role_assignments')
            ->where('scope_type', 'installation')
            ->where('role', Role::InstallationSecurityAdmin->value)
            ->delete();

        $row = $this->doctorRow();

        $this->assertSame('warn', $row['status']);
        $this->assertStringContainsString('nobody holds installation_security_admin', $row['detail']);
    }

    public function test_handing_the_role_to_a_second_person_resolves_the_finding(): void
    {
        $second = $this->account('security');

        $this->command('docup:roles:assign', [
            'email' => $second->email,
            'role' => 'installation_security_admin',
            '--as' => $this->owner->email,
        ])->assertSuccessful()->run();

        $this->command('docup:roles:revoke', [
            'email' => $this->owner->email,
            'role' => 'installation_security_admin',
            '--as' => $this->owner->email,
        ])->assertSuccessful()->run();

        $row = $this->doctorRow();
        $this->assertSame('pass', $row['status']);
        $this->assertSame(0, app(SeparationOfDuty::class)->combined());
        $this->assertTrue($second->fresh()?->can('installation.audit.export'));
        $this->assertFalse($this->owner->fresh()?->can('installation.audit.export'));

        $this->assertDatabaseHas('audit_events', ['action' => 'role.granted']);
        $this->assertDatabaseHas('audit_events', ['action' => 'role.revoked']);
    }

    /** Granting the second separated role says so, and still succeeds. */
    public function test_granting_the_combination_warns(): void
    {
        $second = $this->account('both');

        $this->command('docup:roles:assign', [
            'email' => $second->email,
            'role' => 'installation_owner',
            '--as' => $this->owner->email,
        ])->assertSuccessful()->run();

        $this->command('docup:roles:assign', [
            'email' => $second->email,
            'role' => 'installation_security_admin',
            '--as' => $this->owner->email,
        ])->expectsOutputToContain('which SPEC 8.13.2 separates')->assertSuccessful()->run();
    }

    /** 🛑 Running a command on the host is not a role. */
    public function test_a_grantor_without_the_authority_is_refused(): void
    {
        $nobody = $this->account('nobody');
        $target = $this->account('target');

        $this->command('docup:roles:assign', [
            'email' => $target->email,
            'role' => 'installation_security_admin',
            '--as' => $nobody->email,
        ])->expectsOutputToContain('may not grant or revoke')->assertFailed()->run();

        $this->assertSame(1, app(SeparationOfDuty::class)->securityAdmins());
    }

    public function test_an_organisation_admin_grants_within_their_organisation_only(): void
    {
        $organisation = Organisation::query()->create(['slug' => 'sod-'.bin2hex(random_bytes(3)), 'name' => 'SoD Co']);
        $other = Organisation::query()->create(['slug' => 'sod-'.bin2hex(random_bytes(3)), 'name' => 'Other Co']);
        $admin = $this->account('orgadmin');
        $member = $this->account('member');

        DB::table('role_assignments')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $organisation->id,
            'subject_type' => 'user',
            'subject_id' => $admin->id,
            'scope_type' => 'organisation',
            'scope_id' => $organisation->id,
            'role' => Role::OrgAdmin->value,
            'source' => 'manual',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->command('docup:roles:assign', [
            'email' => $member->email,
            'role' => 'org_member',
            '--organisation' => $organisation->slug,
            '--as' => $admin->email,
        ])->assertSuccessful()->run();

        $this->command('docup:roles:assign', [
            'email' => $member->email,
            'role' => 'org_member',
            '--organisation' => $other->slug,
            '--as' => $admin->email,
        ])->assertFailed()->run();

        $this->command('docup:roles:assign', [
            'email' => $member->email,
            'role' => 'org_member',
            '--as' => $admin->email,
        ])->expectsOutputToContain('--organisation')->assertFailed()->run();
    }

    /** 🛑 §12: nobody else could create an organisation afterwards. */
    public function test_the_last_owner_cannot_be_revoked(): void
    {
        $this->command('docup:roles:revoke', [
            'email' => $this->owner->email,
            'role' => 'installation_owner',
            '--as' => $this->owner->email,
        ])->expectsOutputToContain('last owner')->assertFailed()->run();

        $this->assertSame(1, app(InstallationOwners::class)->count());
    }

    public function test_the_listing_shows_every_grant_and_the_combination(): void
    {
        $output = new BufferedOutput;
        Artisan::call('docup:roles:list', ['--json' => true], $output);

        /** @var array{data: list<array{email: string, role: string, scope: string}>, separation_of_duty: array{combined: int}} $listing */
        $listing = json_decode(trim($output->fetch()), true, 512, JSON_THROW_ON_ERROR);

        $mine = array_values(array_filter($listing['data'], fn (array $row): bool => $row['email'] === $this->owner->email));
        $this->assertEqualsCanonicalizing(
            ['installation_owner', 'installation_security_admin'],
            array_column($mine, 'role'),
        );
        $this->assertSame(1, $listing['separation_of_duty']['combined']);
    }

    /**
     * 🛑 The capability now guards a surface: the security administrator
     * downloads the audit export from the dashboard, through the same writer
     * as `docup:audit:export`, and the download is itself recorded.
     */
    public function test_the_security_administrator_downloads_the_audit_export(): void
    {
        $response = $this->actingAs($this->owner)
            ->withSession(SessionStamps::fresh())
            ->get('/installation/audit-export')
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private');

        $lines = explode("\n", trim((string) $response->streamedContent()));
        $first = json_decode($lines[0], true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($first);
        $this->assertSame('export_metadata', $first['type'] ?? null);
        $this->assertSame('docup-audit-ndjson', $first['format'] ?? null);

        $this->assertDatabaseHas('audit_events', ['action' => 'audit.exported']);
    }

    /** An owner without the security role gets nothing — not even a 403. */
    public function test_an_owner_without_the_security_role_cannot_export(): void
    {
        $owner = $this->account('plainowner');
        app(InstallationOwners::class)->grant($owner, 'test');

        $this->actingAs($owner)
            ->withSession(SessionStamps::fresh())
            ->get('/installation/audit-export')
            ->assertNotFound();
    }

    /** §8.13.5: audit export is on the five-minute list. */
    public function test_the_export_needs_a_recent_confirmation(): void
    {
        $stale = now()->subMinutes(10)->getTimestamp();

        $this->actingAs($this->owner)
            ->withSession([
                SessionStamps::AUTHENTICATED_AT => $stale,
                SessionStamps::LAST_ACTIVITY_AT => now()->getTimestamp(),
                SessionStamps::CONFIRMED_AT => $stale,
            ])
            ->get('/installation/audit-export')
            ->assertRedirect();
    }

    /**
     * The doctor's separation-of-duty row.
     *
     * @return array{status: string, check: string, detail: string, ref: string}
     */
    private function doctorRow(): array
    {
        $output = new BufferedOutput;

        Artisan::call('docup:doctor', ['--json' => true], $output);

        /** @var list<array{status: string, check: string, detail: string, ref: string}> $rows */
        $rows = json_decode(trim($output->fetch()), true, 512, JSON_THROW_ON_ERROR);

        foreach ($rows as $row) {
            if ($row['check'] === 'Separation of duty') {
                return $row;
            }
        }

        $this->fail('docup:doctor reported no separation-of-duty row');
    }

    private function account(string $name): User
    {
        return User::query()->create([
            'name' => ucfirst($name),
            'email' => $name.'-'.bin2hex(random_bytes(4)).'@example.test',
            'password' => 'x',
        ]);
    }

    /**
     * `$this->artisan()`, narrowed for the analyser.
     *
     * @param  array<string, mixed>  $parameters
     */
    private function command(string $name, array $parameters): PendingCommand
    {
        $pending = $this->artisan($name, $parameters);
        $this->assertInstanceOf(PendingCommand::class, $pending);

        return $pending;
    }
}
