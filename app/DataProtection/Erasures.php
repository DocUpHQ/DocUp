<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\DataProtection;

use App\Audit\ActorType;
use App\Audit\Audit;
use App\Auth\ApiTokens;
use App\Auth\InstallationOwners;
use App\Auth\OrganisationContext;
use App\Auth\Role;
use App\Auth\RoleAssignments;
use App\Auth\RoleResolver;
use App\Models\User;
use App\Notifications\NotificationEvent;
use App\Notifications\Notifications;
use App\OAuth\Grants;
use App\Organisations\Teams;
use App\Support\SecretToken;
use App\Support\Uuid;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Applies §8.22.9's erasure, from §8.22.7's register.
 *
 * 🛑 **Register-driven, like {@see DsarExport}, and for the same reason.** The
 * clause requires export and erasure to be "verified complete against that
 * classification by an automated column-coverage test", which is only possible
 * if both read the classification. A hand-written list of `UPDATE` statements
 * here would pass every test in the suite while omitting whatever was added
 * last month.
 *
 * ## What Phase 35's exit criterion actually demands
 *
 * "`docup:erase` leaves no platform personal data **while `audit:verify` still
 * passes**." Those two halves are in tension, and §8.22.5 is the resolution:
 * the audit chain hashes opaque identifiers only, so the `users` row survives
 * as a key that names nothing and the label beside it is overwritten. An
 * erasure that deleted the `users` row would satisfy the first half and break
 * the second, which is why the register says `Overwrite` and not `DeleteRow`.
 *
 * ## One transaction
 *
 * §8.22.4: "the mutation and its audit row MUST commit in **one
 * transaction**." A partial erasure is worse than none — the report says what
 * it reached, and what it reached is then not what happened.
 */
final class Erasures
{
    /**
     * Each table's columns, read once.
     *
     * @var array<string, list<string>>
     */
    private array $columns = [];

    /** The address an erased account is left with; nothing is delivered to it. */
    private const string ERASED_DOMAIN = '@erased.invalid';

    /**
     * @param  OrganisationContext  $context  reads across organisations
     * @param  Notifications  $notifications  sends the receipt (§8.18.1's `erasure.completed`)
     * @param  Grants  $agentGrants  §8.24.10's grants, ended when a person is erased
     */
    public function __construct(
        private readonly OrganisationContext $context,
        private readonly Notifications $notifications,
        private readonly Grants $agentGrants,
    ) {}

    /**
     * Erase one subject's platform personal data.
     *
     * @param  string  $subjectId  raw 16 bytes
     * @param  string|null  $email  the subject's address, for the tables tied by address
     * @param  string|null  $actorId  who ran it, raw 16 bytes, where there is a session
     * @return array{
     *     subject: array{type: string, id: string},
     *     tables: array<string, array{deleted: int, overwritten: int}>,
     *     operator_actions: list<string>,
     *     retained: list<string>,
     *     rows_deleted: int,
     *     values_overwritten: int,
     *     tombstone: string,
     * }
     */
    public function erase(
        DataSubject $subject,
        string $subjectId,
        ?string $email = null,
        ?string $actorId = null,
        ?string $actorRole = null,
    ): array {
        /** @var array{subject: array{type: string, id: string}, tables: array<string, array{deleted: int, overwritten: int}>, operator_actions: list<string>, retained: list<string>, rows_deleted: int, values_overwritten: int, tombstone: string} $result */
        $result = $this->context->acrossAllOrganisations(
            fn (): array => DB::transaction(
                fn (): array => $this->run($subject, $subjectId, $email, $actorId, $actorRole),
            ),
        );

        /*
         * The receipt, once the erasure has committed, to the address held
         * before it: the row no longer has one. A second erasure of the same
         * account finds only the placeholder address, and sends nothing.
         */
        if ($email !== null && ! str_ends_with($email, self::ERASED_DOMAIN)) {
            $this->notifications->tellSubject(NotificationEvent::ErasureCompleted, $email);
        }

        return $result;
    }

    /**
     * The erasure itself, inside the transaction.
     *
     * @return array{subject: array{type: string, id: string}, tables: array<string, array{deleted: int, overwritten: int}>, operator_actions: list<string>, retained: list<string>, rows_deleted: int, values_overwritten: int, tombstone: string}
     */
    private function run(
        DataSubject $subject,
        string $subjectId,
        ?string $email,
        ?string $actorId,
        ?string $actorRole,
    ): array {
        $tables = [];
        $operatorActions = [];
        $retained = [];
        $deleted = 0;
        $overwritten = 0;

        /*
         * 🛑 §8.24.8, §8.24.14: an erased person's agents stop reading as
         * them. Revoked first, so the chain records each grant's end, and then
         * deleted with their tokens by the register's walk below.
         */
        match ($subject) {
            DataSubject::User => $this->agentGrants->revokeForUser($subjectId, null, 'user_erased'),
            DataSubject::ReaderIdentity => $this->agentGrants->revokeForReader($subjectId, 'reader_erased'),
            DataSubject::Installation => 0,
        };

        if ($subject === DataSubject::User) {
            $this->withdrawAccess($subjectId, $actorId);
        }

        foreach (PersonalDataRegister::tablesFor($subject) as $table) {
            $entry = PersonalDataRegister::table($table, $subject);
            $outcome = ['deleted' => 0, 'overwritten' => 0];

            $overwrites = [];

            foreach ($entry['columns'] as $column => $declared) {
                switch ($declared['action']) {
                    case ErasureAction::DeleteRow:
                        // Counted once per table below; the row goes whole.
                        break;

                    case ErasureAction::Overwrite:
                        $overwrites[$column] = $this->replacement($table, $column, $declared, $subjectId);
                        break;

                    case ErasureAction::Retain:
                        $retained[] = $table.'.'.$column.' — '.($declared['why'] ?? '');
                        break;

                    case ErasureAction::OperatorAction:
                        $operatorActions[] = $table.'.'.$column.' — '.($declared['why'] ?? '');
                        break;
                }
            }

            $query = $this->scoped($table, $entry, $subjectId, $email);

            if ($query === null) {
                $tables[$table] = $outcome;

                continue;
            }

            $deletes = array_filter(
                $entry['columns'],
                static fn (array $declared): bool => $declared['action'] === ErasureAction::DeleteRow,
            );

            if ($deletes !== []) {
                /*
                 * 🛑 The row goes, and the whole row goes.
                 *
                 * Nulling a session's IP address while leaving the session
                 * alive would leave the person signed in, which is not what
                 * "erase me" means. The register says `DeleteRow` for exactly
                 * the tables whose rows exist because the person does.
                 */
                $outcome['deleted'] = $query->delete();
                $deleted += $outcome['deleted'];
            } elseif ($overwrites !== []) {
                $outcome['overwritten'] = $this->overwrite($table, $entry, $subjectId, $email, $overwrites);
                $overwritten += $outcome['overwritten'];
            }

            $tables[$table] = $outcome;
        }

        $tombstone = $this->tombstone(
            $subject,
            $subjectId,
            $actorId,
            $actorRole,
            $tables,
            $operatorActions,
            $deleted,
            $overwritten,
        );

        /*
         * 🛑 The audit event carries identifiers and counts, never values.
         *
         * §8.22.5 again: an event payload naming the address that was erased
         * would put it into the hash chain, where it can never be removed —
         * and the chain exists to be unalterable, so the mistake is permanent
         * by construction. The subject is the opaque id; the detail is in the
         * tombstone, which is a mutable table.
         */
        Audit::record(
            action: 'user.erased',
            actorType: $actorId === null ? ActorType::System : ActorType::User,
            actorId: $actorId,
            subjectType: $subject->value,

            /*
             * 🛑 The raw 16 bytes, as §9.1.1 requires everywhere:
             * `audit_events.subject_id` is `BINARY(16)`, and a canonical
             * string here would be truncated to the first 16 characters of the
             * hex — silently, into a column the chain hashes. The chain would
             * still verify and the event would name the wrong subject.
             */
            subjectId: $subjectId,
            payload: [
                'rows_deleted' => $deleted,
                'values_overwritten' => $overwritten,
                'tables' => array_keys($tables),
                'operator_actions' => count($operatorActions),
                'tombstone' => $tombstone,
            ],
        );

        return [
            'subject' => ['type' => $subject->value, 'id' => bin2hex($subjectId)],
            'tables' => $tables,
            'operator_actions' => $operatorActions,
            'retained' => $retained,
            'rows_deleted' => $deleted,
            'values_overwritten' => $overwritten,
            'tombstone' => $tombstone,
        ];
    }

    /**
     * 🛑 §8.13.6 and §8.22.9 (RM-498): an erased account can do nothing.
     *
     * The `users` row survives erasure as the opaque identifier the audit
     * chain points at, so nothing that hangs off it went away: an API token
     * kept working with the person's roles for up to a year, and the password
     * hash, the two-step secret and the roles stayed on the row. The address
     * is replaced with one derived from the account id, which the person's
     * own export shows, so the old password could sign in again. So the
     * tokens are revoked, the roles and team memberships removed, each
     * through the service that owns it and so audited, and the credentials
     * on the row replaced with nothing usable.
     *
     * @throws \LogicException for the last installation owner, which
     *                         `docup:erase` refuses before it gets here
     */
    private function withdrawAccess(string $userId, ?string $actorId): void
    {
        $user = User::query()->find($userId);

        if (! $user instanceof User) {
            return;
        }

        if (self::isLastOwner($user)) {
            throw new \LogicException('the last installation owner cannot be erased: make someone else an owner first');
        }

        app(ApiTokens::class)->revokeAllFor($user, 'user_erased', $actorId);
        app(RoleAssignments::class)->revokeAllFor($user, $actorId);
        app(Teams::class)->removeFromAll($user, $actorId);

        $user->forceFill([
            'password' => Hash::make(SecretToken::generate('docup_erased')),
            'remember_token' => null,
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
        ])->save();
    }

    /** Whether erasing this user would leave the installation with no owner (RM-498). */
    public static function isLastOwner(User $user): bool
    {
        return in_array(Role::InstallationOwner, app(RoleResolver::class)->rolesAnywhere($user), true)
            && app(InstallationOwners::class)->count() <= 1;
    }

    /**
     * The value that replaces a personal one.
     *
     * 🛑 `users.email` is unique, so its replacement is derived from the
     * subject's own key: one constant would make the second erasure on an
     * installation fail on a duplicate key, after the first had committed.
     * `.invalid` is reserved by RFC 2606 and can never be delivered to.
     *
     * @param  array{action: ErasureAction, replacement?: string|null, why?: string}  $declared
     */
    private function replacement(string $table, string $column, array $declared, string $subjectId): ?string
    {
        if ($table === 'users' && $column === 'email') {
            return 'erased-'.bin2hex($subjectId).'@erased.invalid';
        }

        return $declared['replacement'] ?? null;
    }

    /**
     * Apply the overwrites, plus `tombstoned_at` where the table has one.
     *
     * @param  array{subject: DataSubject, via: string|null, match: 'key'|'email'|'none', columns: array<string, array{action: ErasureAction, replacement?: string|null, why?: string}>, export: list<string>, note: string}  $entry
     * @param  array<string, string|null>  $overwrites
     */
    private function overwrite(
        string $table,
        array $entry,
        string $subjectId,
        ?string $email,
        array $overwrites,
    ): int {
        $query = $this->scoped($table, $entry, $subjectId, $email);

        if ($query === null) {
            return 0;
        }

        $values = $overwrites;

        /*
         * §8.22.5's tombstone marker, where the table carries one. Without it
         * an overwritten label is indistinguishable from a label somebody
         * happened to set to "Erased user", and the difference matters to
         * whoever reads the row next.
         */
        if ($this->hasColumn($table, 'tombstoned_at')) {
            $values['tombstoned_at'] = now()->format('Y-m-d H:i:s.v');
        }

        if ($this->hasColumn($table, 'updated_at')) {
            $values['updated_at'] = now()->format('Y-m-d H:i:s.v');
        }

        return $query->update($values);
    }

    /**
     * A query for the subject's rows in one table, or null where the table has
     * no tie to a nameable subject.
     *
     * @param  array{subject: DataSubject, via: string|null, match: 'key'|'email'|'none', columns: array<string, array{action: ErasureAction, replacement?: string|null, why?: string}>, export: list<string>, note: string}  $entry
     */
    private function scoped(string $table, array $entry, string $subjectId, ?string $email): ?Builder
    {
        $via = $entry['via'];

        if ($via === null || $entry['match'] === 'none') {
            return null;
        }

        if ($entry['match'] === 'email') {
            return $email === null ? null : DB::table($table)->where($via, $email);
        }

        return DB::table($table)->where($via, $subjectId);
    }

    /**
     * Write §8.22.9's tombstone and return its identifier.
     *
     * @param  array<string, array{deleted: int, overwritten: int}>  $tables
     * @param  list<string>  $operatorActions
     * @return string the tombstone's canonical UUID
     */
    private function tombstone(
        DataSubject $subject,
        string $subjectId,
        ?string $actorId,
        ?string $actorRole,
        array $tables,
        array $operatorActions,
        int $deleted,
        int $overwritten,
    ): string {
        $id = Uuid::v7();

        DB::table('erasure_requests')->insert([
            'id' => $id,
            'subject_type' => $subject->value,
            'subject_id' => $subjectId,
            'requested_by' => $actorId,

            /*
             * 🛑 A ROLE, never a name. The tombstone records that an erasure
             * happened, and a tombstone bearing a name would retain the very
             * kind of value it exists to record the removal of.
             */
            'actor_label' => $actorRole,

            'tables_affected' => json_encode($tables, JSON_THROW_ON_ERROR),
            'rows_deleted' => $deleted,
            'values_overwritten' => $overwritten,
            'operator_actions' => json_encode($operatorActions, JSON_THROW_ON_ERROR),

            /*
             * False until the operator says otherwise. §8.22.9's content half
             * is theirs, and an erasure that recorded it as acknowledged
             * because the command printed the procedure would be the product
             * marking the operator's homework.
             */
            'content_procedure_acknowledged' => false,

            'erased_at' => now()->format('Y-m-d H:i:s.v'),
            'created_at' => now()->format('Y-m-d H:i:s.v'),
            'updated_at' => now()->format('Y-m-d H:i:s.v'),
        ]);

        return Uuid::toText($id);
    }

    /**
     * Whether a table has the given column.
     *
     * Read once per table per run. `SHOW COLUMNS ... LIKE ?` takes no bound
     * parameter, and interpolating a column name into one would be a string
     * built from a register entry — so the whole list is read and matched in
     * PHP instead.
     */
    private function hasColumn(string $table, string $column): bool
    {
        if (! array_key_exists($table, $this->columns)) {
            /** @var list<object{Field: string}> $rows */
            $rows = DB::select('SHOW COLUMNS FROM `'.$table.'`');

            $this->columns[$table] = array_map(
                static fn (object $row): string => $row->Field,
                $rows,
            );
        }

        return in_array($column, $this->columns[$table], true);
    }
}
