<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature;

use App\Audit\AuditExports;
use App\Audit\Jobs\WriteAuditExport;
use App\Auth\InstallationOwners;
use App\Auth\OrganisationContext;
use App\Auth\SeparationOfDuty;
use App\Auth\SessionStamps;
use App\Models\User;
use App\Notifications\CatalogueNotification;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

/**
 * 🛑 §8.22.1's audit export from the dashboard, asked for and then taken
 * (RM-192).
 *
 * Only `installation.audit.export` reaches any of it, after a recent
 * confirmation. The request and every download are in the audit log. The file
 * is served for its retention period and not a minute longer, whether or not
 * the sweep has run.
 */
final class AuditExportsTest extends TestCase
{
    use DatabaseTransactions;

    private const string PAGE = '/installation/audit-export';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        // 🛑 docup:purge reads the whole artifact store (RM-820): never the real one.
        Storage::fake('artifacts');

        app(OrganisationContext::class)->spanAllOrganisations();
        Storage::fake(AuditExports::DISK);
        Notification::fake();
        // The worker, in this process: a container's own environment names a real queue.
        config(['queue.default' => 'sync']);

        DB::table('role_assignments')->where('scope_type', 'installation')->delete();

        $owner = $this->account('owner');
        app(InstallationOwners::class)->grant($owner, 'test');
        app(SeparationOfDuty::class)->grantFirstSecurityAdmin($owner, 'test');
        $this->admin = $owner;
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        app(OrganisationContext::class)->forget();

        parent::tearDown();
    }

    /** The request, the worker and the download, as one walk. */
    public function test_the_security_administrator_asks_is_told_and_downloads(): void
    {
        $this->signedIn()->post(self::PAGE, ['from' => '2026-01-01', 'to' => '2030-01-01'])->assertRedirect(self::PAGE);

        $id = $this->onlyExport('ready');

        $asked = DB::table('audit_events')->where('action', 'audit.exported')->where('subject_id', Uuid::toBytes($id))->first();
        $this->assertNotNull($asked);
        $this->assertSame($this->admin->id, $asked->actor_id);

        Notification::assertSentOnDemand(
            CatalogueNotification::class,
            fn (CatalogueNotification $sent, array $channels, AnonymousNotifiable $to): bool => $to->routes['mail'] === $this->admin->email
                && $sent->toArray($to)['event'] === 'audit.export_ready'
                && $sent->toMail($to)->actionUrl === route('dashboard.audit-export'),
        );

        $download = $this->signedIn()->get(self::PAGE.'/'.$id)
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertDownload("docup-audit-{$id}.ndjson");

        $first = json_decode(explode("\n", (string) $download->streamedContent())[0], true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($first);
        $this->assertSame('docup-audit-ndjson', $first['format'] ?? null);
        $this->assertSame('2026-01-01', $first['from'] ?? null);
        $this->assertSame('2030-01-01', $first['to'] ?? null);

        $this->assertDatabaseHas('audit_events', ['action' => 'audit.export_downloaded', 'subject_id' => Uuid::toBytes($id)]);
    }

    /**
     * RM-336: the page promised an email on an installation whose mail never
     * left it. It now says which, from the mailer actually configured.
     */
    public function test_an_email_is_promised_only_where_mail_leaves(): void
    {
        foreach (['log' => false, 'array' => false, 'smtp' => true] as $mailer => $mailed) {
            config(['mail.default' => $mailer]);

            $this->signedIn()->get(self::PAGE)->assertOk()->assertInertia(
                fn (AssertableInertia $page): AssertableInertia => $page->where('mailed', $mailed),
            );
        }

        foreach (['en', 'fr'] as $locale) {
            $this->assertStringNotContainsString('email', (string) __('dashboard.audit_export.intro', [], $locale));
            $this->assertStringNotContainsString('e-mail', (string) __('dashboard.audit_export.intro', [], $locale));
        }

        // RM-336 note 3: the maintainer's own wording, a plain statement of the setting.
        $this->assertSame('Email notifications are currently disabled.', __('dashboard.audit_export.not_mailed', [], 'en'));
    }

    /** 🛑 404 and not 403, on the page, the request and the file alike. */
    public function test_an_owner_without_the_security_role_reaches_none_of_it(): void
    {
        $this->signedIn()->post(self::PAGE)->assertRedirect(self::PAGE);
        $id = $this->onlyExport('ready');

        $owner = $this->account('plainowner');
        app(InstallationOwners::class)->grant($owner, 'test');

        $this->signedIn($owner)->get(self::PAGE)->assertNotFound();
        $this->signedIn($owner)->post(self::PAGE)->assertNotFound();
        $this->signedIn($owner)->get(self::PAGE.'/'.$id)->assertNotFound();

        $this->signedIn($owner)->get('/dashboard')
            ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page->where('can_export_audit', false));
        $this->signedIn()->get('/dashboard')
            ->assertInertia(fn (AssertableInertia $page): AssertableInertia => $page->where('can_export_audit', true));

        $this->assertSame(1, DB::table('audit_events')->where('action', 'audit.exported')->where('subject_id', Uuid::toBytes($id))->count());
    }

    /**
     * 🛑 The state the page polls answers after the five minutes, so a page
     * left open is not turned into the password prompt. It is still 404 to
     * anyone without the capability, and asking and downloading keep the
     * step-up (RM-785, B39-13).
     */
    public function test_the_polled_state_outlives_the_step_up_and_nothing_else_does(): void
    {
        $this->signedIn()->post(self::PAGE)->assertRedirect(self::PAGE);
        $id = $this->onlyExport('ready');

        $stale = now()->subMinutes(10)->getTimestamp();
        $session = [
            SessionStamps::AUTHENTICATED_AT => $stale,
            SessionStamps::LAST_ACTIVITY_AT => now()->getTimestamp(),
            SessionStamps::CONFIRMED_AT => $stale,
        ];

        $state = $this->actingAs($this->admin)->withSession($session)->getJson(self::PAGE.'/state')->assertOk();
        $this->assertSame($id, $state->json('exports.0.id'));
        $this->assertStringContainsString('no-store', (string) $state->headers->get('Cache-Control'));

        $owner = $this->account('stateowner');
        app(InstallationOwners::class)->grant($owner, 'test');
        $this->signedIn($owner)->getJson(self::PAGE.'/state')->assertNotFound();
    }

    /** §8.13.5: audit export is on the five-minute list, and the file is the export. */
    public function test_every_route_needs_a_recent_confirmation(): void
    {
        $stale = now()->subMinutes(10)->getTimestamp();
        $session = [
            SessionStamps::AUTHENTICATED_AT => $stale,
            SessionStamps::LAST_ACTIVITY_AT => now()->getTimestamp(),
            SessionStamps::CONFIRMED_AT => $stale,
        ];

        foreach ([['get', self::PAGE], ['post', self::PAGE], ['get', self::PAGE.'/'.Uuid::toText(Uuid::v7())]] as [$method, $path]) {
            $this->actingAs($this->admin)->withSession($session)->{$method}($path)->assertRedirectContains('confirm-password');
        }

        $this->assertSame([], app(AuditExports::class)->held());
    }

    public function test_a_malformed_day_asks_for_nothing(): void
    {
        $this->signedIn()->post(self::PAGE, ['from' => 'yesterday'])->assertSessionHasErrors('from');

        $this->assertSame([], app(AuditExports::class)->held());
    }

    /**
     * 🛑 A worker stops a job at the limit in its payload, or at 60 seconds
     * where it names none, and a second one takes over past `retry_after`.
     */
    public function test_the_queued_job_has_a_limit_a_second_worker_waits_for(): void
    {
        Queue::fake();

        $this->signedIn()->post(self::PAGE)->assertRedirect(self::PAGE);

        $this->onlyExport('pending');
        Queue::assertPushed(WriteAuditExport::class, static fn (WriteAuditExport $job): bool => $job->tries === 1
            && $job->timeout === 3600
            && $job->timeout < config()->integer('queue.connections.database.retry_after'));
    }

    /** A half-written export is dropped, shown as failed, and cannot be downloaded. */
    public function test_a_failed_export_says_so(): void
    {
        Queue::fake();
        $this->signedIn()->post(self::PAGE)->assertRedirect(self::PAGE);
        $id = $this->onlyExport('pending');

        $this->signedIn()->get(self::PAGE.'/'.$id)->assertNotFound();

        (new WriteAuditExport($id, $this->admin->id, null, null))->failed(new \RuntimeException('disk full'));

        $this->assertSame($id, $this->onlyExport('failed'));
        $this->signedIn()->get(self::PAGE.'/'.$id)->assertNotFound();
        Notification::assertNothingSent();
    }

    /** 🛑 Refused once past the period even if the sweep never ran; then the sweep deletes it. */
    public function test_an_export_past_its_period_is_refused_and_swept(): void
    {
        $this->signedIn()->post(self::PAGE)->assertRedirect(self::PAGE);
        $id = $this->onlyExport('ready');
        $disk = Storage::disk(AuditExports::DISK);
        $disk->put('.gitignore', '*');

        $this->assertSame(0, app(AuditExports::class)->prune());

        touch($disk->path("{$id}.ndjson"), now()->subDays(2)->subMinute()->getTimestamp());

        $this->signedIn()->get(self::PAGE.'/'.$id)->assertNotFound();
        $this->assertSame([], app(AuditExports::class)->held());

        $this->assertSame(1, app(AuditExports::class)->prune(dryRun: true));
        $disk->assertExists("{$id}.ndjson");

        Artisan::call('docup:purge', [], new BufferedOutput);

        $disk->assertMissing("{$id}.ndjson");
        $disk->assertExists('.gitignore');
    }

    /** The identifier in the URL is never a path. */
    public function test_an_identifier_that_is_not_one_reaches_no_file(): void
    {
        Storage::disk(AuditExports::DISK)->put('notes.ndjson', 'x');

        foreach (['notes', '..%2Fnotes', 'notes.ndjson'] as $name) {
            $this->signedIn()->get(self::PAGE.'/'.$name)->assertNotFound();
        }
    }

    /**
     * 🛑 The folder ships with the product, because whoever creates it owns it.
     *
     * Behind nginx, PHP serves as `www-data`. Left to the first use, the folder
     * was made by whichever process came first, and an operator's `docup:purge`
     * runs as root: the page then answered 500. A folder in the tree is handed
     * to `www-data` at start, by deploy/fpm-entrypoint.sh, with the rest of
     * `storage`.
     */
    public function test_the_export_folder_ships_with_the_product(): void
    {
        $folder = 'storage/app/private/audit-exports';

        $this->assertSame(base_path($folder), config('filesystems.disks.'.AuditExports::DISK.'.root'));
        $this->assertFileExists(base_path($folder.'/.gitignore'));
        $this->assertStringContainsString("!audit-exports/\n", (string) file_get_contents(base_path('storage/app/private/.gitignore')));
        $this->assertStringContainsString('for dir in storage ', (string) file_get_contents(base_path('deploy/fpm-entrypoint.sh')));
    }

    /** The only export held, in the state named; the page shows the same. */
    private function onlyExport(string $state): string
    {
        $held = app(AuditExports::class)->held();

        $this->assertCount(1, $held);
        $this->assertSame($state, $held[0]['state']);

        $this->signedIn()->get(self::PAGE)->assertOk()->assertInertia(
            fn (AssertableInertia $page): AssertableInertia => $page
                ->component('Installation/AuditExport')
                ->where('exports.0.id', $held[0]['id'])
                ->where('exports.0.state', $state),
        );

        return $held[0]['id'];
    }

    private function signedIn(?User $as = null): self
    {
        return $this->actingAs($as ?? $this->admin)->withSession(SessionStamps::fresh());
    }

    private function account(string $name): User
    {
        return User::query()->create([
            'name' => ucfirst($name),
            'email' => $name.'-'.bin2hex(random_bytes(4)).'@example.test',
            'password' => 'x',
        ]);
    }
}
