<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Operations;

use App\Audit\Exceptions\AuditKeyMissing;
use App\Auth\OrganisationContext;
use App\Credentials\EnvelopeCipher;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use App\Operations\MaintenanceMode;
use App\Readers\Grants\GrantKeys;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * §8.22.4 for what an operator does at the console.
 *
 * Before Phase 45 none of these commands wrote an audit event:
 * - re-wrapping every sealed key, and escrowing the keys themselves;
 * - exporting the audit log, a data subject's records, or a backup set;
 * - taking the dashboard down.
 * `Tests\Arch\AuditCoverageTest` found them. The event names the system as
 * the actor and says `surface: console`, because the audit log has no
 * identity for a shell (`App\Operations\OperatorAudit` says why).
 */
final class OperatorAuditTest extends TestCase
{
    use DatabaseTransactions;

    /** The events these tests look for. */
    private const array ACTIONS = [
        'installation.keys.exported', 'audit.exported', 'dsar.exported', 'installation.maintenance.entered',
        'installation.maintenance.left', 'installation.keys.rewrapped', 'installation.backed_up',
        'installation.upgraded', 'installation.exported',
    ];

    private string $temporary;

    /**
     * The ids of the audit rows these tests look for that existed before the test began.
     *
     * The log is append-only, so a test that commits, or a run killed part
     * way, leaves rows no later test can remove. Counting them would make
     * each assertion here depend on what ran before it.
     *
     * @var list<string>
     */
    private array $earlier = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->temporary = sys_get_temp_dir().'/docup-operator-audit-'.bin2hex(random_bytes(6));
        mkdir($this->temporary, 0o700, true);

        $this->earlier = array_values(array_map(strval(...), DB::table('audit_events')->whereIn('action', self::ACTIONS)->pluck('id')->all()));
    }

    protected function tearDown(): void
    {
        // 🛑 The flag is a file, which no transaction rolls back; left set, it
        // would take the dashboard down for every test after this one.
        app(MaintenanceMode::class)->disable();

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->temporary, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }

        rmdir($this->temporary);

        parent::tearDown();
    }

    public function test_escrowing_the_keys_is_audited_and_showing_fingerprints_is_not(): void
    {
        Artisan::call('docup:keys:export');
        $this->assertSame([], $this->events('installation.keys.exported'), 'fingerprints disclose nothing');

        $this->assertSame(0, Artisan::call('docup:keys:export', ['--out' => $this->temporary.'/keys.env']));
        $this->assertSame([['operator_keys', null, 'console']], $this->events('installation.keys.exported'));
    }

    /** 🛑 A disclosure is recorded before it happens, so one the audit log cannot take does not happen. */
    public function test_keys_the_audit_log_cannot_record_are_not_written(): void
    {
        config(['docup.audit.key' => null]);

        // Thrown before the file is opened.
        $this->assertThrows(fn () => Artisan::call('docup:keys:export', ['--out' => $this->temporary.'/keys.env']), AuditKeyMissing::class);

        $this->assertFileDoesNotExist($this->temporary.'/keys.env');
    }

    public function test_exporting_the_audit_log_is_audited_as_the_dashboard_download_is(): void
    {
        $this->assertSame(0, Artisan::call('docup:audit:export', ['--output' => $this->temporary.'/audit.ndjson']));

        $this->assertSame([['audit_log', null, 'console']], $this->events('audit.exported'));

        // Recorded before the first line is written, so the file carries the record of its own making.
        $this->assertStringContainsString('"action":"audit.exported"', (string) file_get_contents($this->temporary.'/audit.ndjson'));
    }

    public function test_a_subject_access_export_is_audited_without_the_address(): void
    {
        $person = User::factory()->create();

        $this->assertSame(0, Artisan::call('docup:dsar:export', ['subject' => $person->email, '--json' => true]));

        $this->assertSame([['user', $person->id, 'console']], $this->events('dsar.exported'));
        $this->assertStringNotContainsString((string) $person->email, (string) DB::table('audit_events')->where('action', 'dsar.exported')->value('payload'));
    }

    public function test_taking_the_dashboard_down_and_back_up_is_audited_once_each(): void
    {
        Artisan::call('docup:maintenance', ['state' => 'on']);
        Artisan::call('docup:maintenance', ['state' => 'off']);
        Artisan::call('docup:maintenance', ['state' => 'off']);

        $this->assertSame([['installation', null, 'console']], $this->events('installation.maintenance.entered'));
        $this->assertSame([['installation', null, 'console']], $this->events('installation.maintenance.left'), 'an already-up dashboard changes nothing');
    }

    /** 🛑 §8.22.4 gives way here, and only here: the switch works when the audit log does not. */
    public function test_maintenance_mode_engages_even_when_the_audit_log_cannot_take_it(): void
    {
        config(['docup.audit.key' => null]);

        $this->assertSame(0, Artisan::call('docup:maintenance', ['state' => 'on']));

        $this->assertTrue(app(MaintenanceMode::class)->active(), 'the dashboard stayed up because the audit write failed');
        $this->assertStringContainsString('was not written', Artisan::output());
    }

    public function test_re_wrapping_the_keys_is_audited_and_a_dry_run_is_not(): void
    {
        $previous = random_bytes(32);
        $this->seal(new EnvelopeCipher($previous));

        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        config(['app.previous_keys' => ['base64:'.base64_encode($previous)]]);

        Artisan::call('docup:keys:rotate');
        $this->assertSame([], $this->events('installation.keys.rewrapped'), 'a dry run changes nothing');

        Artisan::call('docup:keys:rotate', ['--confirm' => true]);
        $this->assertSame([['installation', null, 'console']], $this->events('installation.keys.rewrapped'));
    }

    public function test_a_backup_is_audited_before_it_is_written(): void
    {
        mkdir($this->temporary.'/artifacts', 0o755, true);
        mkdir($this->temporary.'/theme', 0o755, true);
        config()->set('filesystems.disks.artifacts.root', $this->temporary.'/artifacts');
        config()->set('filesystems.disks.theme-assets.root', $this->temporary.'/theme');

        $this->assertSame(0, Artisan::call('docup:backup', ['--destination' => $this->temporary.'/out', '--json' => true]));

        $this->assertSame([['installation', null, 'console']], $this->events('installation.backed_up'));
    }

    public function test_an_upgrade_is_audited_once_the_schema_is_in_place(): void
    {
        /*
         * Pin the release the installation came from, inside this test's
         * transaction. The release log holds whatever earlier tests left: in
         * MySQL a migration's DDL commits implicitly, so a row another test
         * wrote can outlive its rollback, and a major jump from it is refused.
         */
        DB::table('schema_releases')->where('outcome', 'running')->update(['outcome' => 'failed']);
        DB::table('schema_releases')->insert([
            'id' => Uuid::v7(),
            'release' => '41.2.0',
            'outcome' => 'succeeded',
            'migrations_run' => 0,
            'started_at' => now()->addMinute(),
            'finished_at' => now()->addMinute(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // A patch release with nothing pending: the upgrade runs, migrates nothing, and records it.
        config(['docup.release' => '41.2.1']);

        $this->assertSame(0, Artisan::call('docup:upgrade', ['--confirm' => true]), Artisan::output());

        $this->assertSame([['installation', null, 'console']], $this->events('installation.upgraded'));
    }

    public function test_an_export_is_audited_before_anything_is_written(): void
    {
        $organisation = Organisation::query()->create(['name' => 'Exported', 'slug' => 'exported-'.bin2hex(random_bytes(4))]);
        app(OrganisationContext::class)->for($organisation->id);
        $project = Project::query()->create(['slug' => 'manual-'.bin2hex(random_bytes(3)), 'name' => 'Manual', 'visibility' => 'public']);

        mkdir($this->temporary.'/bundle');
        Artisan::call('docup:export', ['--project' => [$project->slug], '--to' => $this->temporary.'/bundle', '--no-artifacts' => true, '--json' => true]);

        $this->assertSame([['projects', null, 'console']], $this->events('installation.exported'));
    }

    /**
     * The subject type, subject id and surface of each event with this action that this test wrote.
     *
     * @return list<array{string, string|null, string}>
     */
    private function events(string $action): array
    {
        return array_values(DB::table('audit_events')
            ->where('action', $action)
            ->whereNotIn('id', $this->earlier)
            ->get(['subject_type', 'subject_id', 'actor_type', 'payload'])
            ->map(function (object $row): array {
                $this->assertSame('system', $row->actor_type, 'a console command has no dashboard identity to name');
                $payload = json_decode((string) $row->payload, true);

                return [(string) $row->subject_type, $row->subject_id === null ? null : (string) $row->subject_id, is_array($payload) ? (string) ($payload['surface'] ?? '') : ''];
            })
            ->all());
    }

    /** A grant signing key sealed under the given key, for the rotation to re-wrap. */
    private function seal(EnvelopeCipher $cipher): void
    {
        $kid = 'audit-'.bin2hex(random_bytes(6));
        $sealed = $cipher->seal(['private_key' => 'not-a-real-key'], GrantKeys::aad($kid));

        DB::table('grant_signing_keys')->insert([
            'id' => Uuid::v7(),
            'kid' => $kid,
            'state' => 'retired',
            'public_key' => random_bytes(32),
            'envelope_version' => $sealed->version,
            'kek_fingerprint' => $sealed->kekFingerprint,
            'wrapped_key' => $sealed->wrappedKey,
            'ciphertext' => $sealed->ciphertext,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
