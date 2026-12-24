<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature;

use App\Actions\Fortify\UpdateUserProfileInformation;
use App\Audit\ActorType;
use App\Audit\Audit;
use App\Audit\CanonicalJson;
use App\Auth\Invitations;
use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Models\Organisation;
use App\Models\User;
use App\Support\Uuid;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The tamper-evident audit chain (§8.22.1, §8.22.4, §8.22.5).
 *
 * Two of Phase 02's four exit criteria live in this file and are marked 🛑
 * below. Both run against real MySQL, which is not incidental: one of them
 * exists because MySQL's native JSON column is not byte-preserving, and a
 * portable test would have proved nothing about the behaviour that actually
 * broke.
 */
final class AuditChainTest extends TestCase
{
    use DatabaseTransactions;

    private Organisation $organisation;

    private string $actorId;

    protected function setUp(): void
    {
        parent::setUp();

        app(OrganisationContext::class)->spanAllOrganisations();

        $this->organisation = Organisation::query()->create([
            'name' => 'Audit Fixture',
            'slug' => 'audit-'.bin2hex(random_bytes(4)),
        ]);

        $this->actorId = Uuid::v7();
    }

    protected function tearDown(): void
    {
        app(OrganisationContext::class)->forget();

        parent::tearDown();
    }

    /**
     * @param  array<array-key, mixed>  $payload
     */
    private function record(string $action, array $payload = []): string
    {
        return Audit::record(
            action: $action,
            actorType: ActorType::User,
            organisationId: $this->organisation->id,
            actorId: $this->actorId,
            payload: $payload,
        );
    }

    /**
     * Append a raw row, bypassing Audit::record(), to construct a state the
     * verifier should reject.
     *
     * 🛑 Why tamper by INSERT rather than UPDATE.
     *
     * The application can no longer UPDATE or DELETE an audit row at all — the
     * §8.22.1 triggers refuse it, which is the property
     * {@see AuditAppendOnlyTest} proves. So these tests cannot edit a row the
     * way they did before the triggers existed.
     *
     * A privileged second connection was tried and does not work: the test runs
     * inside an uncommitted transaction, so another connection cannot see the
     * rows, and attempting to lock them waits out the 50-second lock timeout.
     *
     * What matters is that **the verifier cannot tell how a row reached a bad
     * state** — it compares contents against hashes and links. A row whose hash
     * does not match its contents is indistinguishable from an edited one, and
     * a skipped sequence is indistinguishable from a deleted row. So the state
     * is constructed directly, which is faster, needs no credentials, and
     * exercises exactly the same detectors.
     *
     * @param  array<string, mixed>  $overrides
     */
    private function appendRaw(array $overrides = []): string
    {
        $id = Uuid::v7();

        DB::insert(
            'INSERT INTO `audit_events`
                (`id`, `occurred_at`, `organisation_id`, `sequence`, `actor_id`, `actor_type`,
                 `action`, `payload`, `prev_hash`, `hash`)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            array_values(array_merge([
                'id' => $id,
                'occurred_at' => now()->format('Y-m-d H:i:s.v'),
                'organisation_id' => $this->organisation->id,
                'sequence' => 1,
                'actor_id' => $this->actorId,
                'actor_type' => 'user',
                'action' => 'raw.appended',
                'payload' => '[]',
                'prev_hash' => null,
                'hash' => random_bytes(32),
            ], $overrides)),
        );

        return $id;
    }

    /**
     * Run the verifier and capture BOTH its exit code and its output.
     *
     * `Artisan::call()` rather than `$this->artisan()->run()`: the latter
     * returns the exit code but does not populate `Artisan::output()`, so the
     * output assertions silently compared against an empty string. Since the
     * exit code was still correct, the tamper tests passed their first
     * assertion and failed only on the one that checks the row is NAMED —
     * which is the half of the criterion that matters.
     *
     * @return array{0: int, 1: string} exit code and output
     */
    private function verify(): array
    {
        $exit = Artisan::call('docup:audit:verify');

        return [$exit, Artisan::output()];
    }

    public function test_a_chain_of_events_verifies(): void
    {
        $this->record('project.created', ['kind' => 'docs']);
        $this->record('project.updated', ['field' => 'name']);
        $this->record('project.visibility.changed', ['from' => 'restricted', 'to' => 'members']);

        [$exit, $output] = $this->verify();

        $this->assertSame(0, $exit, "verification failed on an untampered chain:\n".$output);
    }

    /**
     * 🛑 **Phase 02 exit criterion.** After a manual row edit,
     * `docup:audit:verify` must fail AND name the offending row.
     *
     * Naming it is the half that matters in practice. "Verification failed" on
     * a 400-day log is not an answer an operator can act on — the next question
     * is always "which row", and a tool that cannot say turns an incident into
     * a weekend of bisecting by hand.
     *
     * The edit targets `action`, a plain visible column rather than the hash
     * itself, because that is the realistic attack: make the log read
     * differently. An earlier draft of this system hashed a stored canonical
     * blob instead of the row's fields, and this exact edit would have passed
     * verification — the visible row would say one thing while the chain
     * vouched for another.
     */
    public function test_a_row_whose_contents_do_not_match_its_hash_is_named(): void
    {
        $this->record('project.created');
        $this->record('project.updated');

        // A third row carrying a hash that does not describe it: exactly the
        // state a hand-edited row leaves behind.
        $planted = $this->appendRaw([
            'sequence' => 3,
            'action' => 'project.destroyed',
            'prev_hash' => DB::selectOne(
                'SELECT `hash` FROM `audit_events` WHERE `chain_key` = ? ORDER BY `sequence` DESC LIMIT 1',
                [$this->organisation->id],
            )->hash,
        ]);

        [$exit, $output] = $this->verify();

        $this->assertSame(1, $exit, 'a row inconsistent with its hash verified clean');
        $this->assertStringContainsString('hash mismatch', $output);
        $this->assertStringContainsString(
            Uuid::toText($planted),
            $output,
            'the failure did not name the offending row, which is the half of the criterion that matters'
        );
    }

    /** A missing row is caught twice over: the gap and the broken link. */
    /**
     * 🛑 RM-741 (§8.22.1): one case per hashed column. The row carries a hash
     * that is right for its true fields, and one column is then written
     * differently; verify names the row. No test altered a real field, so the
     * hash could stop covering any column and stay green.
     *
     * @return array<string, array{string, string|int|null}>
     */
    public static function hashedColumns(): array
    {
        return [
            // The control: written as hashed, it verifies, so a failure below is the column's.
            'nothing changed' => ['action', 'project.updated'],
            'action' => ['action', 'project.destroyed'],
            'actor type' => ['actor_type', 'system'],
            'occurred at' => ['occurred_at', '2020-01-01 00:00:00.000'],
            'payload' => ['payload', '{"field":"visibility"}'],
            'subject type' => ['subject_type', 'organisation'],
            'reason code' => ['reason_code', 'forged'],
        ];
    }

    #[DataProvider('hashedColumns')]
    public function test_a_change_to_any_hashed_column_is_named(string $column, string|int|null $altered): void
    {
        $this->record('project.created');

        /** @var object{hash: string, sequence: int|string} $head */
        $head = DB::selectOne(
            'SELECT `hash`, `sequence` FROM `audit_events` WHERE `chain_key` = ? ORDER BY `sequence` DESC LIMIT 1',
            [$this->organisation->id],
        );

        $id = Uuid::v7();
        $true = [
            'occurred_at' => now()->format('Y-m-d H:i:s.v'),
            'action' => 'project.updated',
            'actor_type' => 'user',
            'payload' => '{"field":"name"}',
            'subject_type' => 'project',
            'reason_code' => null,
        ];

        $hash = Audit::chainHash(Audit::canonicalEvent([
            'action' => $true['action'],
            'actor_id' => bin2hex($this->actorId),
            'actor_type' => $true['actor_type'],
            'chain_key' => bin2hex($this->organisation->id),
            'id' => bin2hex($id),
            'occurred_at' => $true['occurred_at'],
            'organisation_id' => bin2hex($this->organisation->id),
            'payload_json' => $true['payload'],
            'reason_code' => $true['reason_code'],
            'rule_id' => null,
            'sequence' => (int) $head->sequence + 1,
            'subject_id' => null,
            'subject_type' => $true['subject_type'],
        ]), $head->hash, Audit::key());

        $written = array_merge($true, [$column => $altered]);
        DB::insert(
            'INSERT INTO `audit_events`
                (`id`, `occurred_at`, `organisation_id`, `sequence`, `actor_id`, `actor_type`,
                 `action`, `payload`, `subject_type`, `reason_code`, `prev_hash`, `hash`)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $id, $written['occurred_at'], $this->organisation->id, (int) $head->sequence + 1, $this->actorId,
                $written['actor_type'], $written['action'], $written['payload'], $written['subject_type'],
                $written['reason_code'], $head->hash, $hash,
            ],
        );

        [$exit, $output] = $this->verify();

        if ($written === $true) {
            $this->assertSame(0, $exit, 'the row as hashed does not verify, so this test measures nothing:'.PHP_EOL.$output);

            return;
        }

        $this->assertSame(1, $exit, '🛑 a changed '.$column.' verified clean, so the hash does not cover it');
        $this->assertStringContainsString('hash mismatch', $output);
        $this->assertStringContainsString(Uuid::toText($id), $output);
    }

    /**
     * 🛑 RM-742 (§8.22.1): an anchor signed with another key is refused,
     * though its head matches the real one. No test made verify see one.
     */
    public function test_an_anchor_signed_with_another_key_is_refused(): void
    {
        $this->record('project.created');

        /** @var object{hash: string, sequence: int|string} $head */
        $head = DB::selectOne(
            'SELECT `hash`, `sequence` FROM `audit_events` WHERE `chain_key` = ? ORDER BY `sequence` DESC LIMIT 1',
            [$this->organisation->id],
        );
        $on = now()->subDay()->format('Y-m-d');

        DB::insert(
            'INSERT INTO `audit_anchors`
                (`id`, `chain_key`, `anchored_on`, `head_hash`, `head_sequence`, `event_count`, `signature`, `created_at`, `updated_at`)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                Uuid::v7(), $this->organisation->id, $on, $head->hash, (int) $head->sequence, 1,
                Audit::anchorSignature($head->hash, $this->organisation->id, $on, str_repeat('k', 32)),
                now(), now(),
            ],
        );

        [$exit, $output] = $this->verify();

        $this->assertSame(1, $exit, '🛑 an anchor signed with another key verified clean');
        $this->assertStringContainsString('anchor signature mismatch', $output);
    }

    /**
     * 🛑 A row written before RM-803, whose payload held a list of more than
     * ten items, still verifies: it was hashed with that list as an object,
     * and the verifier checks such a row in that form (B67-1). A row matching
     * neither form is still a mismatch.
     */
    public function test_a_row_hashed_in_the_form_before_the_fix_still_verifies(): void
    {
        $id = Uuid::v7();
        $occurredAt = now()->format('Y-m-d H:i:s.v');
        $payload = ['tables' => range(1, 12)];
        $fields = [
            'action' => 'user.erased',
            'actor_id' => bin2hex($this->actorId),
            'actor_type' => 'user',
            'chain_key' => bin2hex($this->organisation->id),
            'id' => bin2hex($id),
            'occurred_at' => $occurredAt,
            'organisation_id' => bin2hex($this->organisation->id),
            'payload_json' => CanonicalJson::encodeLegacy($payload),
            'reason_code' => null,
            'rule_id' => null,
            'sequence' => 1,
            'subject_id' => null,
            'subject_type' => null,
        ];

        $this->appendRaw([
            'id' => $id,
            'occurred_at' => $occurredAt,
            'action' => 'user.erased',
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            'hash' => Audit::chainHash(Audit::canonicalEvent($fields), null, Audit::key()),
        ]);

        [$exit, $output] = $this->verify();

        $this->assertSame(0, $exit, $output);
    }

    public function test_a_missing_row_is_detected(): void
    {
        $this->record('a');
        $this->record('b');

        // Sequence 4 where 3 is expected: what a deleted row leaves behind.
        $this->appendRaw(['sequence' => 4, 'prev_hash' => random_bytes(32)]);

        [$exit, $output] = $this->verify();

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('sequence gap', $output);
        $this->assertStringContainsString('broken link', $output);
    }

    /**
     * 🛑 **Phase 02 exit criterion**, and §8.22.5's whole reason for existing:
     * erasing a user's label leaves the chain verifying.
     *
     * This is the single most important data-model consequence of the erasure
     * promise. If a human-readable name were denormalised into the hashed
     * payload, then "erasure removes all personal data" and "the chain still
     * verifies" would be mutually exclusive — you could honour either, never
     * both. The specification calls it a Phase-00 immutable precisely so it is
     * not discovered late, with the whole log already written.
     *
     * So the test erases for real: it overwrites the label with a tombstone,
     * exactly as `docup:erase` will, and then requires the chain to verify.
     */
    public function test_erasing_an_actor_label_leaves_the_chain_verifying(): void
    {
        DB::table('actor_labels')->insert([
            'id' => Uuid::v7(),
            'actor_id' => $this->actorId,
            'label' => 'Dana Example <dana@example.com>',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->record('project.created');
        $this->record('project.updated');

        [$exitBefore] = $this->verify();
        $this->assertSame(0, $exitBefore, 'the chain did not verify before erasure');

        // Erasure, as §8.22.5 specifies it: the label is overwritten with a
        // tombstone, not deleted, so the audit log still reads as "a deleted
        // account" rather than a bare identifier.
        DB::table('actor_labels')
            ->where('actor_id', $this->actorId)
            ->update(['label' => '[erased]', 'tombstoned_at' => now(), 'updated_at' => now()]);

        [$exitAfter, $output] = $this->verify();

        $this->assertSame(
            0,
            $exitAfter,
            "🛑 §8.22.5 violated: erasing an actor label broke the audit chain.\n".$output
        );

        $this->assertDatabaseHas('actor_labels', ['actor_id' => $this->actorId, 'label' => '[erased]']);
    }

    /**
     * 🛑 The erasure promise has a second half: the chain must not contain the
     * personal data in the first place.
     *
     * A chain that verifies after erasure is worthless if the name is sitting
     * in the payload — it would mean erasure simply missed it. So this asserts
     * the absence directly.
     */
    public function test_no_event_payload_contains_the_actor_label(): void
    {
        /*
         * Real audited actions on a named person, through the services the
         * product uses: a rename, an e-mail change and an invitation to an
         * address. The test used to record one event with no name in it,
         * which could not fail for anything the product does (RM-769, B53-9).
         */
        $name = 'Dana Quillfeather';
        $renamed = 'Dana Quillfeather-Rowe';
        $address = 'dana.quillfeather@example.test';
        $newAddress = 'dana.rowe@example.test';
        $invitee = 'quillfeather.invitee@example.test';

        $dana = User::factory()->create(['name' => $name, 'email' => $address]);
        DB::table('role_assignments')->insert([
            'id' => Uuid::v7(),
            'organisation_id' => $this->organisation->id,
            'subject_type' => 'user',
            'subject_id' => $dana->id,
            'role' => Role::OrgAdmin->value,
            'scope_type' => 'organisation',
            'scope_id' => $this->organisation->id,
            'source' => 'manual',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $before = (int) DB::table('audit_events')->count();

        $this->actingAs($dana);
        // The profile update reads the session, as it does inside a request.
        request()->setLaravelSession(app('session.store'));
        app(UpdateUserProfileInformation::class)->update($dana, ['name' => $renamed, 'email' => $address]);
        app(UpdateUserProfileInformation::class)->update($dana->refresh(), ['name' => $renamed, 'email' => $newAddress, 'current_password' => 'password']);

        app(OrganisationContext::class)->for($this->organisation->id);
        app(Invitations::class)->issue($this->organisation, $invitee, Role::OrgMember, $dana->refresh());
        app(OrganisationContext::class)->spanAllOrganisations();

        /** @var list<object{payload: string, action: string}> $rows */
        $rows = DB::select('SELECT `payload`, `action` FROM `audit_events` ORDER BY `sequence`');

        $this->assertGreaterThan($before, count($rows), 'the premise: the actions were audited');

        foreach ($rows as $row) {
            foreach ([$name, $renamed, $address, $newAddress, $invitee, 'Quillfeather', 'quillfeather'] as $personal) {
                $this->assertStringNotContainsString($personal, $row->payload, '§8.22.5: '.$row->action.' put personal data into the hashed payload');
            }
        }
    }

    /** Chains are per organisation (§10.6), so one tenant cannot renumber another. */
    public function test_each_organisation_has_an_independent_chain(): void
    {
        $other = Organisation::query()->create([
            'name' => 'Other',
            'slug' => 'other-'.bin2hex(random_bytes(4)),
        ]);

        $this->record('a');
        $this->record('b');

        Audit::record(
            action: 'a',
            actorType: ActorType::User,
            organisationId: $other->id,
            actorId: $this->actorId,
        );

        $mine = DB::selectOne(
            'SELECT MAX(`sequence`) AS top FROM `audit_events` WHERE `organisation_id` = ?',
            [$this->organisation->id],
        );
        $theirs = DB::selectOne(
            'SELECT MAX(`sequence`) AS top FROM `audit_events` WHERE `organisation_id` = ?',
            [$other->id],
        );

        $this->assertSame(2, (int) $mine->top);
        $this->assertSame(1, (int) $theirs->top, 'the second chain continued the first chain’s numbering');

        [$exit] = $this->verify();
        $this->assertSame(0, $exit);
    }

    /**
     * Installation-scope events form their own chain rather than joining an
     * arbitrary tenant's.
     */
    public function test_installation_events_form_their_own_chain(): void
    {
        Audit::record(action: 'installation.booted', actorType: ActorType::System);
        $this->record('project.created');

        $installation = DB::selectOne(
            'SELECT COUNT(*) AS n FROM `audit_events` WHERE `organisation_id` IS NULL AND `chain_key` = ?',
            [str_repeat("\x00", 16)],
        );

        $this->assertSame(1, (int) $installation->n);

        [$exit] = $this->verify();
        $this->assertSame(0, $exit);
    }

    /** §8.22.4: an audit row must not survive its mutation rolling back. */
    public function test_a_rolled_back_transaction_leaves_no_audit_row(): void
    {
        $before = (int) DB::selectOne('SELECT COUNT(*) AS n FROM `audit_events`')->n;

        try {
            DB::transaction(function (): void {
                $this->record('project.created');

                throw new \RuntimeException('the mutation failed after the audit row was written');
            });
        } catch (\RuntimeException) {
            // expected
        }

        $after = (int) DB::selectOne('SELECT COUNT(*) AS n FROM `audit_events`')->n;

        $this->assertSame($before, $after, 'an audit row outlived the transaction that wrote it');
    }
}
