<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\DataProtection;

use App\Audit\ActorType;
use App\Audit\Audit;
use App\Auth\ApiTokens;
use App\Auth\Capability;
use App\Auth\InstallationOwners;
use App\Auth\OrganisationContext;
use App\Auth\Providers\Bindings;
use App\Auth\Providers\ReaderCredentials;
use App\Auth\Role;
use App\Auth\RoleAssignments;
use App\Auth\Scope;
use App\DataProtection\DataSubject;
use App\DataProtection\ErasureAction;
use App\DataProtection\Jobs\EraseSubject;
use App\DataProtection\PersonalDataRegister;
use App\DataProtection\SubjectLookup;
use App\Domains\Domains;
use App\Models\DocsSession;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use App\Notifications\CatalogueNotification;
use App\Retention\RetentionSweep;
use App\Support\SecretToken;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\TestCase;

/**
 * 🛑 Phase 35's erasure exit criterion, both halves of it.
 *
 * "`docup:erase` leaves no platform personal data **while `audit:verify` still
 * passes**."
 *
 * Those two requirements are in tension, and the tension is the whole point of
 * §8.22.5: "denormalising a name into the chained payload makes 'erasure
 * removes all personal data' and 'the chain still verifies' mutually
 * exclusive. It is a Phase-00 immutable, not a late discovery." So the chain
 * hashes `actor_id` and the label lives in a separate mutable table that
 * erasure overwrites — and a test that asserted only the first half would pass
 * on an implementation that deleted the `users` row and broke every audit
 * reference to it.
 */
final class ErasureTest extends TestCase
{
    use DatabaseTransactions;

    /** A recognisable trace, so a survivor is this fixture's and not a default. */
    private const string SEEN = '2026-03-04 05:06:07.000';

    private const string HOUR = '2026-03-04 05:00:00';

    private OrganisationContext $context;

    protected function setUp(): void
    {
        parent::setUp();

        $this->context = app(OrganisationContext::class);
        $this->context->spanAllOrganisations();
    }

    /**
     * 🛑 An address that differs by an accent is another person: the
     * collation matched josé@ to jose@, so an erasure of one erased the other
     * (RM-781, B35-9).
     */
    public function test_an_address_differing_by_an_accent_finds_nobody(): void
    {
        $address = 'jose-'.bin2hex(random_bytes(3)).'@example.com';
        User::factory()->create(['email' => $address]);

        $lookup = app(SubjectLookup::class);

        $this->assertNotNull($lookup->find(DataSubject::User, strtoupper($address)), 'the same address in capitals is the same person');
        $this->assertNull($lookup->find(DataSubject::User, str_replace('jose-', 'josé-', $address)));
    }

    /**
     * 🛑 Not one personal value of the subject's survives, column by column.
     *
     * Driven by the register rather than by a list written here: every column
     * the register declares is read back after the erasure and asserted to
     * hold no original value. A column added to the register is covered the
     * moment it is added, which is the same property `ColumnCoverageTest` gives
     * the export.
     */
    public function test_erasure_leaves_no_declared_personal_value(): void
    {
        $subject = $this->subjectWithDataEverywhere();

        /*
         * 🛑 RM-743: the fixture holds a row in every table the register ties
         * to a person, or the assertion below proves nothing about the ones
         * it skips. Reader sessions and shared credentials were missing, so
         * an erasure that left a person signed in passed.
         */
        $empty = [];

        foreach (PersonalDataRegister::tablesFor(DataSubject::User) as $table) {
            $entry = PersonalDataRegister::table($table, DataSubject::User);

            if ($entry['via'] !== null && ! DB::table($table)->where($entry['via'], $entry['match'] === 'email' ? $subject['email'] : $subject['id'])->exists()) {
                $empty[] = $table;
            }
        }

        $this->assertSame([], $empty, 'the fixture holds nothing in these tables, so their erasure is untested');

        $output = new BufferedOutput;
        $this->assertSame(
            0,
            Artisan::call('docup:erase', ['subject' => $subject['email'], '--confirm' => true, '--now' => true], $output),
            $output->fetch(),
        );

        $survivors = [];

        foreach (PersonalDataRegister::tablesFor(DataSubject::User) as $table) {
            $entry = PersonalDataRegister::table($table, DataSubject::User);
            $via = $entry['via'];

            if ($via === null) {
                continue;
            }

            $rows = $entry['match'] === 'email'
                ? DB::table($table)->where($via, $subject['email'])->get()
                : DB::table($table)->where($via, $subject['id'])->get();

            foreach ($rows as $row) {
                /** @var array<string, mixed> $values */
                $values = (array) $row;

                foreach ($entry['columns'] as $column => $declared) {
                    if ($declared['action'] === ErasureAction::Retain) {
                        continue;
                    }

                    $value = $values[$column] ?? null;
                    $original = $subject['originals'][$table.'.'.$column] ?? null;

                    if ($original !== null && $value === $original) {
                        $survivors[] = $table.'.'.$column;
                    }
                }
            }
        }

        $this->assertSame(
            [],
            $survivors,
            '🛑 these personal values survived `docup:erase`, so "erasure removes all platform personal '
                .'data" is false and nothing in the product would have said so: '.implode(', ', $survivors),
        );
    }

    /**
     * 🛑 And `audit:verify` still passes.
     *
     * The other half, and the half an implementation that deleted the `users`
     * row would fail. The audit events written before the erasure refer to the
     * subject's key; the chain covers them; the key must still mean something.
     */
    public function test_the_audit_chain_still_verifies_after_an_erasure(): void
    {
        $subject = $this->subjectWithDataEverywhere();

        // An event naming the subject as actor, written while they existed.
        Audit::record(
            action: 'project.visibility_changed',
            actorType: ActorType::User,
            organisationId: $subject['organisation'],
            actorId: $subject['id'],
            subjectType: 'project',
            subjectId: Uuid::v7(),
        );

        $before = new BufferedOutput;
        $this->assertSame(0, Artisan::call('docup:audit:verify', [], $before), $before->fetch());

        $this->assertSame(
            0,
            Artisan::call('docup:erase', ['subject' => $subject['email'], '--confirm' => true, '--now' => true], new BufferedOutput),
        );

        $after = new BufferedOutput;
        $this->assertSame(
            0,
            Artisan::call('docup:audit:verify', [], $after),
            '🛑 §8.22.5: erasure broke the audit chain, which means a name reached the hashed payload: '
                .$after->fetch(),
        );
    }

    /**
     * 🛑 The account survives as an opaque identifier, holding no name.
     *
     * §8.22.5's model made concrete. Deleting the row would satisfy "no
     * personal data" and leave every `actor_id` in the audit log pointing at
     * nothing — so the row stays, the name goes, and the label beside it is
     * tombstoned.
     */
    public function test_the_account_survives_without_a_name(): void
    {
        $subject = $this->subjectWithDataEverywhere();

        Artisan::call('docup:erase', ['subject' => $subject['email'], '--confirm' => true, '--now' => true], new BufferedOutput);

        $user = DB::table('users')->where('id', $subject['id'])->first(['name', 'email', 'display_timezone']);

        $this->assertNotNull($user, '§8.22.5: the row every audit event refers to must survive');

        /** @var object{name: string, email: string, display_timezone: string|null} $user */
        $this->assertSame('Erased user', $user->name);
        $this->assertStringEndsWith('@erased.invalid', $user->email, 'RFC 2606 reserves `.invalid`');
        $this->assertStringNotContainsString($subject['email'], $user->email);
        $this->assertNull($user->display_timezone);

        $label = DB::table('actor_labels')->where('actor_id', $subject['id'])->first(['label', 'tombstoned_at']);

        // A rename after erasure does not bring a label back over the tombstone.
        $erased = User::query()->findOrFail($subject['id']);
        $erased->forceFill(['name' => 'Somebody new'])->save();
        $this->assertSame('Erased user', DB::table('actor_labels')->where('actor_id', $subject['id'])->value('label'));

        $this->assertNotNull($label);

        /** @var object{label: string, tombstoned_at: string|null} $label */
        $this->assertSame('Erased user', $label->label);
        $this->assertNotNull(
            $label->tombstoned_at,
            '§8.22.5: an overwritten label without a tombstone is indistinguishable from a label somebody set',
        );
    }

    /**
     * 🛑 RM-498: an erased account can do nothing. Its API token stops
     * working, its roles and memberships go, and the password and two-step
     * secret on the surviving row are replaced with nothing usable.
     */
    public function test_an_erased_account_keeps_no_way_in(): void
    {
        $organisation = Organisation::query()->create(['name' => 'Erase Co', 'slug' => 'erase-'.bin2hex(random_bytes(3))]);
        $user = User::query()->create(['name' => 'Leaver', 'email' => 'leaver-'.bin2hex(random_bytes(3)).'@example.test', 'password' => 'Old-password-42!']);
        $user->forceFill(['two_factor_secret' => 'secret', 'two_factor_confirmed_at' => now()])->save();
        app(RoleAssignments::class)->grant(user: $user, role: Role::OrgAdmin, scope: Scope::Organisation, scopeId: $organisation->id, organisationId: $organisation->id, source: 'manual');

        $this->context->for($organisation->id);
        [, $plaintext] = app(ApiTokens::class)->mint(user: $user, organisation: $organisation, name: 'Leaver CI', capabilities: [Capability::ProjectView]);
        $this->context->spanAllOrganisations();

        $this->assertNotNull(app(ApiTokens::class)->find((string) $plaintext, '203.0.113.5'), 'the control: the token works');

        Artisan::call('docup:erase', ['subject' => $user->email, '--confirm' => true, '--now' => true], new BufferedOutput);

        $this->assertNull(app(ApiTokens::class)->find((string) $plaintext, '203.0.113.5'), 'the token stops working');

        $row = User::query()->findOrFail($user->id);
        $this->assertFalse(Hash::check('Old-password-42!', $row->password), 'the old password signs nobody in');
        $this->assertNull($row->getAttribute('two_factor_secret'));
        $this->assertSame(0, DB::table('role_assignments')->where('subject_id', $user->id)->count());
    }

    /** 🛑 RM-498: the last installation owner is never erased; that would leave nobody to run it. */
    public function test_the_last_installation_owner_is_not_erased(): void
    {
        DB::table('role_assignments')->where('role', Role::InstallationOwner->value)->delete();
        $owner = User::query()->create(['name' => 'Owner', 'email' => 'owner-'.bin2hex(random_bytes(3)).'@example.test', 'password' => 'x']);
        app(InstallationOwners::class)->grant($owner, 'test');

        $code = Artisan::call('docup:erase', ['subject' => $owner->email, '--confirm' => true, '--now' => true], new BufferedOutput);

        $this->assertNotSame(0, $code);
        $this->assertSame('Owner', User::query()->findOrFail($owner->id)->name);
    }

    /**
     * 🛑 RM-523 (§8.22.7, §8.22.8): somebody invited who never made an account
     * can be exported and erased by address. Before, both commands said no
     * user matched, and the register's rule for invitations, which works by
     * address, could only run once an account was found. The erasure runs at
     * once: queued, it would look its subject up again by a key that names
     * no row.
     */
    public function test_an_address_only_invitations_hold_is_exported_and_erased(): void
    {
        $subject = $this->subjectWithDataEverywhere();
        $invited = 'never-joined-'.bin2hex(random_bytes(3)).'@example.test';
        DB::table('invitations')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => DB::table('invitations')->where('email', $subject['email'])->value('organisation_id'),
            'email' => $invited,
            'token_hash' => hash('sha256', bin2hex(random_bytes(16))),
            'token_hash_prefix' => bin2hex(random_bytes(6)),
            'role' => 'org_member',
            'invited_by' => $subject['id'],
            'scope_type' => 'organisation',
            'scope_id' => DB::table('invitations')->where('email', $subject['email'])->value('organisation_id'),
            'expires_at' => now()->subDays(3),
            'created_at' => now()->subDays(17),
            'updated_at' => now()->subDays(17),
        ]);

        $bundle = storage_path('framework/dsar-'.bin2hex(random_bytes(6)).'.json');
        $this->assertSame(0, Artisan::call('docup:dsar:export', ['subject' => $invited, '--output' => $bundle], new BufferedOutput));
        $exported = (string) file_get_contents($bundle);

        // 🛑 RM-801 (B25-15): readable by its owner alone, and not overwritten without --force.
        clearstatcache();
        $this->assertSame(0o600, fileperms($bundle) & 0o777, 'the export was readable by other accounts');
        $this->assertSame(1, Artisan::call('docup:dsar:export', ['subject' => $invited, '--output' => $bundle], new BufferedOutput));
        $this->assertSame(0, Artisan::call('docup:dsar:export', ['subject' => $invited, '--output' => $bundle, '--force' => true], new BufferedOutput));
        unlink($bundle);
        $this->assertStringContainsString('org_member', $exported, 'the export carries the invitation');

        $this->assertSame(0, Artisan::call('docup:erase', ['subject' => $invited, '--confirm' => true], new BufferedOutput));
        $this->assertFalse(DB::table('invitations')->where('email', $invited)->exists(), '🛑 the invited address survived its erasure');
        $this->assertTrue(DB::table('users')->where('id', $subject['id'])->where('email', $subject['email'])->exists(), 'nobody else was touched');

        $this->assertNotSame(0, Artisan::call('docup:erase', ['subject' => 'nobody-'.bin2hex(random_bytes(3)).'@example.test'], new BufferedOutput));

        // RM-801 (B25-14): a rehearsal under --json is one JSON object, not prose.
        $rehearsal = new BufferedOutput;
        $this->assertSame(0, Artisan::call('docup:erase', ['subject' => $subject['email'], '--json' => true], $rehearsal));
        $decoded = json_decode($rehearsal->fetch(), true);
        $this->assertIsArray($decoded, 'the rehearsal printed no JSON');
        $this->assertFalse($decoded['erased']);
    }

    /**
     * RM-523 (§20.3): `docup:purge` removes an invitation thirty days after it
     * was accepted, revoked or ran out, and never a pending one, whose row is
     * what accepts it.
     */
    public function test_ended_invitations_are_purged_and_pending_ones_kept(): void
    {
        $subject = $this->subjectWithDataEverywhere();
        $organisationId = DB::table('invitations')->where('email', $subject['email'])->value('organisation_id');
        $invite = function (string $label, array $state) use ($subject, $organisationId): string {
            $email = $label.'-'.bin2hex(random_bytes(3)).'@example.test';
            DB::table('invitations')->insert([
                'id' => Uuid::v7(),
                'organisation_id' => $organisationId,
                'email' => $email,
                'token_hash' => hash('sha256', bin2hex(random_bytes(16))),
                'token_hash_prefix' => bin2hex(random_bytes(6)),
                'role' => 'org_member',
                'invited_by' => $subject['id'],
                'scope_type' => 'organisation',
                'scope_id' => $organisationId,
                'expires_at' => now()->addDays(14),
                'created_at' => now()->subDays(60),
                'updated_at' => now()->subDays(60),
                ...$state,
            ]);

            return $email;
        };

        $gone = [
            $invite('expired', ['expires_at' => now()->subDays(31)]),
            $invite('accepted', ['accepted_at' => now()->subDays(31)]),
            $invite('revoked', ['revoked_at' => now()->subDays(31)]),
        ];
        $kept = [
            $invite('pending', []),
            $invite('recently-expired', ['expires_at' => now()->subDays(29)]),
        ];

        app(RetentionSweep::class)->run();

        foreach ($gone as $email) {
            $this->assertFalse(DB::table('invitations')->where('email', $email)->exists(), $email.' was kept past its retention');
        }

        foreach ($kept as $email) {
            $this->assertTrue(DB::table('invitations')->where('email', $email)->exists(), $email.' was purged early');
        }
    }

    /**
     * 🛑 Two erasures on one installation both succeed.
     *
     * `users.email` is UNIQUE, so a single constant replacement would make the
     * second erasure fail on a duplicate key — and fail at the END, after the
     * first erasure had committed and the operator had been told it worked.
     */
    public function test_a_second_erasure_does_not_collide_on_the_unique_email(): void
    {
        $first = $this->subjectWithDataEverywhere();
        $second = $this->subjectWithDataEverywhere();

        $this->assertSame(
            0,
            Artisan::call('docup:erase', ['subject' => $first['email'], '--confirm' => true, '--now' => true], new BufferedOutput),
        );
        $this->assertSame(
            0,
            Artisan::call('docup:erase', ['subject' => $second['email'], '--confirm' => true, '--now' => true], new BufferedOutput),
            'a second erasure collided on `users.email`, which is UNIQUE',
        );

        $emails = DB::table('users')
            ->whereIn('id', [$first['id'], $second['id']])
            ->pluck('email')
            ->all();

        $this->assertCount(2, array_unique($emails));
    }

    /**
     * 🛑 §8.22.9's tombstone is written, and names no name.
     *
     * The record of erasure is the one record erasure must leave. It is also
     * the most tempting place to break §8.22.5 — a tombstone reading "erased
     * Jane Smith" would retain exactly the value it exists to record the
     * removal of.
     */
    public function test_the_tombstone_records_the_erasure_and_no_personal_data(): void
    {
        $subject = $this->subjectWithDataEverywhere();

        Artisan::call('docup:erase', ['subject' => $subject['email'], '--confirm' => true, '--now' => true], new BufferedOutput);

        /*
         * The binary identifiers rendered, because the point of the assertion
         * below is to read EVERY value the row holds and find no name in any
         * of them — and raw `BINARY(16)` is not valid UTF-8, so a bundle
         * including it could not be encoded to search.
         */
        $tombstone = DB::table('erasure_requests')
            ->select([
                DB::raw('BIN_TO_UUID(`id`) AS `id`'),
                DB::raw('BIN_TO_UUID(`subject_id`) AS `subject_id`'),
                DB::raw('BIN_TO_UUID(`requested_by`) AS `requested_by`'),
                'subject_type',
                'actor_label',
                'tables_affected',
                'rows_deleted',
                'values_overwritten',
                'operator_actions',
                'content_procedure_acknowledged',
                'erased_at',
            ])
            ->where('subject_type', 'user')
            ->where('subject_id', $subject['id'])
            ->first();

        $this->assertNotNull($tombstone, '§8.22.9: erasure leaves a tombstone');

        /** @var object{actor_label: string|null, tables_affected: string, operator_actions: string, rows_deleted: int, values_overwritten: int, content_procedure_acknowledged: int} $tombstone */
        $encoded = json_encode((array) $tombstone, JSON_THROW_ON_ERROR);

        $this->assertStringNotContainsString($subject['email'], $encoded, 'the tombstone holds the erased address');
        $this->assertStringNotContainsString($subject['name'], $encoded, 'the tombstone holds the erased name');

        $this->assertSame('console', $tombstone->actor_label, 'a role, never a name');
        $this->assertGreaterThan(0, $tombstone->values_overwritten);

        /*
         * 🛑 False, and it must be. §8.22.9's content half is the operator's
         * responsibility, and a command that marked it done because it printed
         * the procedure would be the product marking the operator's homework.
         */
        $this->assertSame(0, (int) $tombstone->content_procedure_acknowledged);

        /*
         * §8.22.9's boundary, recorded. An empty list is a real answer and
         * means the automatic erasure was complete — so the assertion is that
         * the key exists and decodes, not that it has entries.
         */
        /** @var list<string> $actions */
        $actions = json_decode($tombstone->operator_actions, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame([], array_filter($actions, static fn (string $a): bool => $a === ''));
    }

    /**
     * 🛑 Without `--confirm` nothing happens, and the boundary is printed.
     *
     * §8.22.9 asks for the boundary to be stated honestly. A statement that
     * lives only in the operator documentation is a statement nobody reads at
     * the moment it matters, so it is printed before the irreversible step
     * rather than after it.
     */
    public function test_a_rehearsal_erases_nothing_and_states_the_boundary(): void
    {
        $subject = $this->subjectWithDataEverywhere();

        $output = new BufferedOutput;
        $this->assertSame(0, Artisan::call('docup:erase', ['subject' => $subject['email']], $output));

        $printed = $output->fetch();

        $this->assertStringContainsString('Not erased', $printed);
        $this->assertStringContainsString('git provenance', $printed, 'the content half of the boundary');
        $this->assertStringContainsString('audit log is NOT erased', $printed);
        $this->assertStringContainsString('--confirm', $printed);

        $user = DB::table('users')->where('id', $subject['id'])->first(['name', 'email']);
        $this->assertNotNull($user);

        /** @var object{name: string, email: string} $user */
        $this->assertSame($subject['name'], $user->name, 'a rehearsal erased something');
        $this->assertSame($subject['email'], $user->email);

        $this->assertSame(
            0,
            DB::table('erasure_requests')->where('subject_id', $subject['id'])->count(),
            'a rehearsal wrote a tombstone, so the record says an erasure happened that did not',
        );
    }

    /**
     * 🛑 A soft-deleted account is still reached.
     *
     * An account inside §8.22.6's recovery window holds every personal column
     * it ever did. A lookup that respected the soft delete would report "no
     * user matches" about a row holding a name and an address, which is the
     * precise failure §8.22.6 describes: `deleted_at` as a state rather than a
     * window.
     */
    public function test_a_soft_deleted_account_is_still_erasable(): void
    {
        $subject = $this->subjectWithDataEverywhere();

        DB::table('users')->where('id', $subject['id'])->update(['deleted_at' => now()]);

        $this->assertSame(
            0,
            Artisan::call('docup:erase', ['subject' => $subject['email'], '--confirm' => true, '--now' => true], new BufferedOutput),
            '§8.22.6: a soft-deleted account still holds everything and must still be erasable',
        );

        $user = DB::table('users')->where('id', $subject['id'])->first(['name']);
        $this->assertNotNull($user);

        /** @var object{name: string} $user */
        $this->assertSame('Erased user', $user->name);
    }

    /**
     * 🛑 RM-192: `--confirm` hands the work to a worker, and the queued row
     * names the subject by identifier. An address there would outlive the
     * erasure whenever the job failed.
     */
    public function test_a_confirmed_erasure_is_queued_without_the_address(): void
    {
        $subject = $this->subjectWithDataEverywhere();
        $queue = 'erase-'.bin2hex(random_bytes(4));
        config(['queue.default' => 'database', 'queue.connections.database.queue' => $queue]);

        $output = new BufferedOutput;
        $this->assertSame(0, Artisan::call('docup:erase', ['subject' => $subject['email'], '--confirm' => true], $output));
        $this->assertStringContainsString('Queued', $output->fetch());

        $payload = DB::table('jobs')->where('queue', $queue)->value('payload');
        $this->assertIsString($payload);
        $this->assertStringContainsString(Uuid::toText($subject['id']), $payload);
        $this->assertStringNotContainsString($subject['email'], $payload);
        $this->assertStringNotContainsString($subject['name'], $payload);

        $this->assertSame($subject['email'], DB::table('users')->where('id', $subject['id'])->value('email'), 'the command erased in the foreground');
    }

    /** The worker's half: the data goes, and the receipt goes to the address held before. */
    public function test_the_worker_erases_and_sends_one_receipt_to_the_former_address(): void
    {
        $subject = $this->subjectWithDataEverywhere();
        Notification::fake();

        $job = new EraseSubject(DataSubject::User, $subject['id']);
        $this->app->call([$job, 'handle']);

        $this->assertSame('Erased user', DB::table('users')->where('id', $subject['id'])->value('name'));
        $this->assertReceipts($subject['email'], 1);

        // A second run finds only the placeholder address, and tells nobody.
        $this->app->call([$job, 'handle']);
        Notification::assertCount(1);
    }

    /** 🛑 A mail server that is down does not undo an erasure, and the log does not keep the address. */
    public function test_a_receipt_that_cannot_be_sent_does_not_undo_the_erasure(): void
    {
        $subject = $this->subjectWithDataEverywhere();
        $logged = [];
        Log::listen(static function (MessageLogged $entry) use (&$logged): void {
            $logged[$entry->message] = json_encode($entry->context, JSON_THROW_ON_ERROR);
        });
        Mail::shouldReceive('mailer')->andThrow(new TransportException('refused for '.$subject['email']));

        $this->assertSame(
            0,
            Artisan::call('docup:erase', ['subject' => $subject['email'], '--confirm' => true, '--now' => true], new BufferedOutput),
        );

        $this->assertSame('Erased user', DB::table('users')->where('id', $subject['id'])->value('name'));
        $this->assertArrayHasKey('notification.not_sent', $logged);
        $this->assertStringContainsString('erasure.completed', $logged['notification.not_sent']);
        $this->assertStringNotContainsString($subject['email'], $logged['notification.not_sent']);
    }

    private function assertReceipts(string $address, int $count): void
    {
        Notification::assertSentOnDemandTimes(CatalogueNotification::class, $count);
        Notification::assertSentOnDemand(
            CatalogueNotification::class,
            static fn (CatalogueNotification $sent, array $channels, AnonymousNotifiable $to): bool => $to->routes['mail'] === $address
                && $sent->toArray($to)['event'] === 'erasure.completed',
        );
    }

    /** The export answers for the same subject, and finds what erasure would reach. */
    public function test_the_export_reports_the_rows_erasure_would_reach(): void
    {
        $subject = $this->subjectWithDataEverywhere();

        $output = new BufferedOutput;
        $this->assertSame(
            0,
            Artisan::call('docup:dsar:export', ['subject' => $subject['email'], '--json' => true], $output),
        );

        /** @var array{subject: array{type: string}, tables: array<string, array{rows: list<array<string, mixed>>}>, boundary: list<string>} $bundle */
        $bundle = json_decode($output->fetch(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('user', $bundle['subject']['type']);
        $this->assertNotSame([], $bundle['boundary'], '§8.22.9: the bundle states its own boundary');

        // Every table the register ties to a user appears, held or not.
        foreach (PersonalDataRegister::tablesFor(DataSubject::User) as $table) {
            $this->assertArrayHasKey(
                $table,
                $bundle['tables'],
                '"we hold nothing here" is an answer a subject-access request is entitled to',
            );
        }

        $this->assertCount(1, $bundle['tables']['users']['rows']);
        $this->assertSame($subject['email'], $bundle['tables']['users']['rows'][0]['email']);
        $this->assertNotSame([], $bundle['tables']['notification_subscriptions']['rows']);
    }

    /**
     * 🛑 RM-743 (§8.22.7, §8.22.9): a reader identity is exported and erased
     * by `--reader`, through every table the register ties to one. No test
     * ran either, so display_label, last_seen_at and sealed_directory_dn
     * were never shown to be erased.
     */
    public function test_a_reader_identity_is_exported_and_erased(): void
    {
        $organisation = new Organisation;
        $organisation->forceFill(['id' => Uuid::v7(), 'name' => 'Readers', 'slug' => 'readers-'.bin2hex(random_bytes(5))])->save();
        $this->context->for($organisation->id);
        $project = new Project;
        $project->forceFill(['id' => Uuid::v7(), 'organisation_id' => $organisation->id, 'slug' => 'r-'.bin2hex(random_bytes(4)), 'name' => 'Readers'])->save();
        $binding = app(Bindings::class)->create(
            scopeType: 'project',
            scopeId: $project->id,
            type: 'password',
            name: 'readers',
            secrets: ['password' => 'Reading-Room-42'],
            organisationId: $organisation->id,
        );

        $reader = Uuid::v7();
        $subjectHash = random_bytes(32);
        DB::table('reader_identities')->insert([
            'id' => $reader,
            'organisation_id' => $organisation->id,
            'binding_id' => $binding,
            'subject_hash' => $subjectHash,
            'display_label' => 'Reader '.bin2hex(random_bytes(3)),
            'sealed_directory_dn' => 'sealed:cn=reader,ou=people',
            'last_seen_at' => self::SEEN,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->agentRowsFor($organisation->id, 'reader_identity', $reader, ['binding_id' => $binding, 'subject_hash' => $subjectHash]);

        // RM-803 (B07-13): the reader's own live session, which export and erasure left out.
        $handle = SecretToken::generate('docup_rsess');
        DB::table(DocsSession::TABLE)->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $organisation->id,
            'project_id' => $project->id,
            'domain_id' => app(Domains::class)->add($organisation->id, 'reader-'.bin2hex(random_bytes(4)).'.example.test')->id,
            'reader_identity_id' => $reader,
            'handle_hash' => SecretToken::hash($handle),
            'handle_hash_prefix' => SecretToken::prefix($handle),
            'last_seen_at' => self::SEEN,
            'idle_expires_at' => now()->addHour()->format('Y-m-d H:i:s.v'),
            'absolute_expires_at' => now()->addDay()->format('Y-m-d H:i:s.v'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->context->spanAllOrganisations();

        foreach (PersonalDataRegister::tablesFor(DataSubject::ReaderIdentity) as $table) {
            $entry = PersonalDataRegister::table($table, DataSubject::ReaderIdentity);
            $this->assertTrue(DB::table($table)->where((string) $entry['via'], $reader)->exists(), 'the fixture holds nothing in '.$table);
        }

        $output = new BufferedOutput;
        $this->assertSame(0, Artisan::call('docup:dsar:export', ['subject' => Uuid::toText($reader), '--reader' => true, '--json' => true], $output));
        /** @var array{subject: array{type: string}, tables: array<string, array{rows: list<array<string, mixed>>}>} $bundle */
        $bundle = json_decode($output->fetch(), true, 512, JSON_THROW_ON_ERROR);

        foreach (PersonalDataRegister::tablesFor(DataSubject::ReaderIdentity) as $table) {
            $this->assertNotSame([], $bundle['tables'][$table]['rows'] ?? [], 'the export leaves out '.$table);
        }

        $output = new BufferedOutput;
        $this->assertSame(
            0,
            Artisan::call('docup:erase', ['subject' => Uuid::toText($reader), '--reader' => true, '--confirm' => true, '--now' => true], $output),
            $output->fetch(),
        );

        $identity = DB::table('reader_identities')->where('id', $reader)->first();
        $this->assertNotNull($identity, 'the identity stays: the reader may still be entitled to read');
        $this->assertNull($identity->display_label);
        $this->assertNull($identity->last_seen_at);
        $this->assertNull($identity->sealed_directory_dn);
        $this->assertFalse(DB::table('oauth_grants')->where('reader_identity_id', $reader)->exists(), 'an agent can still read as the erased reader');
        $this->assertFalse(DB::table('agent_usage_hourly')->where('principal_id', $reader)->exists());
        $this->assertFalse(DB::table(DocsSession::TABLE)->where('reader_identity_id', $reader)->exists(), 'the reader\'s session kept its last_seen_at');
    }

    /**
     * An AI agent's grant and an hour of its use, for a user or a reader. A
     * reader's grant also names the binding and subject it was issued under.
     *
     * @param  array{binding_id: string, subject_hash: string}|array{}  $readerColumns
     */
    private function agentRowsFor(string $organisationId, string $kind, string $principal, array $readerColumns = []): void
    {
        DB::table('oauth_grants')->insert($readerColumns + [
            'id' => Uuid::v7(),
            'organisation_id' => $organisationId,
            $kind === 'user' ? 'user_id' : 'reader_identity_id' => $principal,
            'client' => 'https://agent.example.test/client',
            'resource' => 'https://docs.example.test/mcp',
            'expires_at' => now()->addDay(),
            'last_used_at' => self::SEEN,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('agent_usage_hourly')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $organisationId,
            'hour' => self::HOUR,
            'principal_kind' => $kind,
            'principal_id' => $principal,
            'tool' => 'search',
            'dimension_hash' => random_bytes(32),
        ]);
    }

    /**
     * One account with a row in every user-tied table the register names.
     *
     * 🛑 Every table, deliberately. A fixture covering three of eleven would
     * make the coverage assertion above pass while proving nothing about the
     * other eight — and the eight are exactly where a forgotten column hides.
     *
     * @return array{id: string, email: string, name: string, organisation: string, originals: array<string, mixed>}
     */
    private function subjectWithDataEverywhere(): array
    {
        $organisation = new Organisation;
        $organisation->forceFill([
            'id' => Uuid::v7(),
            'name' => 'Erasure',
            'slug' => 'erase-'.bin2hex(random_bytes(5)),
        ])->save();

        $this->context->for($organisation->id);

        $project = new Project;
        $project->forceFill([
            'id' => Uuid::v7(),
            'organisation_id' => $organisation->id,
            'slug' => 'p-'.bin2hex(random_bytes(4)),
            'name' => 'Erasure',
        ])->save();

        $id = Uuid::v7();
        $email = 'subject-'.bin2hex(random_bytes(5)).'@example.test';
        $name = 'Subject '.bin2hex(random_bytes(3));

        $user = new User;
        $user->forceFill([
            'id' => $id,
            'name' => $name,
            'email' => $email,
            'password' => 'irrelevant-'.bin2hex(random_bytes(8)),
            'display_timezone' => 'Europe/London',
        ])->save();

        // Written by the account itself, as every account's is (RM-794, B07-17).
        $this->assertSame($name, DB::table('actor_labels')->where('actor_id', $id)->value('label'));

        DB::table('invitations')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $organisation->id,
            'email' => $email,
            'token_hash' => hash('sha256', bin2hex(random_bytes(16))),
            'token_hash_prefix' => bin2hex(random_bytes(6)),
            'role' => 'org_member',
            'invited_by' => $id,
            'scope_type' => 'organisation',
            'scope_id' => $organisation->id,
            'expires_at' => now()->addDays(14),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('password_reset_tokens')->insert([
            'email' => $email,
            'token' => hash('sha256', bin2hex(random_bytes(16))),
            'created_at' => now(),
        ]);

        DB::table('notification_subscriptions')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $organisation->id,
            'user_id' => $id,
            'channel' => 'mail',
            'digest' => 'daily',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('notification_digest_items')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $organisation->id,
            'user_id' => $id,
            'event' => 'build.failed',
            'payload' => json_encode(['build' => Uuid::toText(Uuid::v7())], JSON_THROW_ON_ERROR),
            'digest' => 'daily',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('notification_suppressions')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $organisation->id,
            'address' => $email,
            'reason' => 'unsubscribed',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('sessions')->insert([
            'id' => bin2hex(random_bytes(20)),
            'user_id' => $id,
            'ip_address' => '203.0.113.7',
            'user_agent' => 'Mozilla/5.0 (erasure fixture)',
            'payload' => base64_encode('irrelevant'),
            'last_activity' => now()->getTimestamp(),
        ]);

        DB::table('break_glass_grants')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $organisation->id,
            'project_id' => $project->id,
            'user_id' => $id,
            'reason' => 'Opened for '.$name,
            'opened_at' => now(),
            'expires_at' => now()->addHours(2),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $binding = app(Bindings::class)->create(
            scopeType: 'project',
            scopeId: $project->id,
            type: 'password',
            name: 'readers',
            secrets: ['password' => 'Reading-Room-42'],
            organisationId: $organisation->id,
        );
        $handle = SecretToken::generate('docup_rsess');

        DB::table(DocsSession::TABLE)->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $organisation->id,
            'project_id' => $project->id,
            'domain_id' => app(Domains::class)->add($organisation->id, 'erase-'.bin2hex(random_bytes(4)).'.example.test')->id,
            'user_id' => $id,
            'handle_hash' => SecretToken::hash($handle),
            'handle_hash_prefix' => SecretToken::prefix($handle),
            'last_seen_at' => self::SEEN,
            'idle_expires_at' => now()->addHour()->format('Y-m-d H:i:s.v'),
            'absolute_expires_at' => now()->addDay()->format('Y-m-d H:i:s.v'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $secret = SecretToken::generate('docup_rlink');
        DB::table(ReaderCredentials::TABLE)->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $organisation->id,
            'project_id' => $project->id,
            'binding_id' => $binding,
            'kind' => 'shared_link',
            'label' => 'for the auditors',
            'secret_hash' => SecretToken::hash($secret),
            'secret_hash_prefix' => SecretToken::prefix($secret),
            'version_selector' => '[]',
            'path_patterns' => '[]',
            'expires_at' => now()->addWeek(),
            'created_by' => $id,
            'last_used_at' => self::SEEN,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->agentRowsFor($organisation->id, 'user', $id);

        $this->context->spanAllOrganisations();

        return [
            'id' => $id,
            'email' => $email,
            'name' => $name,
            'organisation' => $organisation->id,
            'originals' => [
                'users.name' => $name,
                'users.email' => $email,
                'users.display_timezone' => 'Europe/London',
                'actor_labels.label' => $name,
                'invitations.email' => $email,
                'password_reset_tokens.email' => $email,
                'notification_suppressions.address' => $email,
                'sessions.ip_address' => '203.0.113.7',
                'sessions.user_agent' => 'Mozilla/5.0 (erasure fixture)',
                'break_glass_grants.reason' => 'Opened for '.$name,
                'docs_sessions.last_seen_at' => self::SEEN,
                'reader_credentials.last_used_at' => self::SEEN,
                'oauth_grants.last_used_at' => self::SEEN,
                'agent_usage_hourly.hour' => self::HOUR,
            ],
        ];
    }
}
