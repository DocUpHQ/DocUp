<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\DataProtection;

use App\Auth\Providers\ReaderCredentials;
use App\Models\DocsSession;

/**
 * 🛑 Every column classified `personal`, and what export and erasure do to it.
 *
 * §8.22.7: "Every column MUST carry a data-classification annotation; CI MUST
 * fail when an unclassified column is introduced; and `dsar:export` and
 * `erase` MUST be verified complete against that classification by an
 * automated column-coverage test. This is what makes erasure coverage
 * *provable* rather than asserted."
 *
 * The register — `data_class_annotations` plus `docup:classify --check` — is
 * the schema half of that clause. This file is
 * the other half: the register says a column holds personal data, and this
 * says what happens to it. `ColumnCoverageTest` joins the two and fails when a
 * column appears in one and not the other.
 *
 * That gate is the whole point, and it is worth being precise about what it
 * catches. Not a wrong decision — a decision nobody made. Adding
 * `users.phone_number` with a `personal` annotation and forgetting the export
 * is not a bug anybody would notice: the export still runs, still succeeds,
 * and still omits a column. §8.22.7 exists because that omission is invisible
 * from the outside and arrives through ordinary, careful work.
 *
 * ## The shape
 *
 * One entry per table, because the subject tie is a property of the table and
 * repeating it per column is how the two come apart. Each entry gives:
 *
 * - `subject` — whose data this is ({@see DataSubject}).
 * - `via` — the column that ties a row to that subject, or `null` where the
 *   table is the subject (`users`) or has no tie at all.
 * - `also` — another kind of subject the same table holds rows of, and the
 *   column that ties a row to one. A person connects an AI agent as a DocUp
 *   user or as a reader identity (§8.24.8), and it is one table either way.
 * - `match` — `key` when `via` holds the subject's primary key, `email` when
 *   it holds their address. An address tie is weaker and is marked so: an
 *   invitation is addressed to an email, not to an account.
 * - `columns` — the personal columns, each with its {@see ErasureAction}, the
 *   replacement where it is overwritten, and `why` when the action is anything
 *   other than deleting the row. 🛑 A `Retain` or an `OperatorAction` with no
 *   stated reason fails the coverage test: "we kept it" is a decision and
 *   needs to read as one.
 * - `export` — extra columns included in the DSAR bundle for context. Not
 *   personal data themselves, but a bundle listing three sessions with no
 *   timestamps answers nothing.
 *
 * ## What is NOT here, and why
 *
 * Columns classified `pseudonymous` are not in this file. §8.22.5's whole
 * design is that an opaque identifier is not a label: a `user_id`, a
 * `subject_hash`, a `visitor_hash` names a row, and the row it names is what
 * holds the personal data. Erasing the thing named is what makes the identifier
 * meaningless, and chasing every foreign key would both break the audit chain
 * and delete other people's records — a `role_assignments.subject_id` is also a
 * row about the organisation's access policy.
 *
 * ## Two keys are constants rather than strings
 *
 * 🛑 `DocsSession::TABLE` and `ReaderCredentials::TABLE`, because §8.12.2's
 * and §12.4's sole-reader architecture tests forbid those two table names
 * outside the namespaces that own them — "a second reader of the provider
 * tables is a second place a secret can escape". §8.22.7 requires erasure to
 * reach their personal columns anyway, so the two requirements would collide
 * if this file named the tables itself. It does not: the name keeps one source.
 * The sole-reader tests now see a `TABLE` constant too (RM-735), so this file
 * is listed in both, with the reason: it names columns for erasure to clear,
 * and reads neither a secret nor a session's liveness.
 *
 * `page_views.visitor_hash`, `page_feedback.visitor_hash` and
 * `search_queries.visitor_hash` are classified `not_applicable` for erasure,
 * and §8.22.9 says why in as many words: "Analytics visitor hashes make reader
 * erasure impossible **by design** — that is the point, and it is why the salt
 * must be destroyed." `AnalyticsRetention` destroys the salt daily.
 */
final class PersonalDataRegister
{
    /**
     * The tables holding `personal` columns, with what happens to each.
     *
     * @var array<string, array{
     *     subject: DataSubject,
     *     via: string|null,
     *     match: 'key'|'email'|'none',
     *     columns: array<string, array{action: ErasureAction, replacement?: string|null, why?: string}>,
     *     export: list<string>,
     *     note: string,
     *     also?: array<string, string>,
     * }>
     */
    public const array TABLES = [
        'users' => [
            'subject' => DataSubject::User,
            'via' => 'id',
            'match' => 'key',
            'columns' => [
                /*
                 * 🛑 Overwritten, not nulled, and not deleted with the row.
                 *
                 * The `users` row survives erasure deliberately. Every audit
                 * event, every `role_assignments` row and every
                 * `version_pointer_events.actor_id` refers to this key, and
                 * §8.22.5's model is that those references are opaque
                 * identifiers pointing at a row that no longer holds a name.
                 * Deleting the row would either break those references or
                 * require rewriting history, and rewriting history is the one
                 * thing the audit chain exists to prevent.
                 */
                'name' => [
                    'action' => ErasureAction::Overwrite,
                    'replacement' => 'Erased user',
                    'why' => '🛑 §8.22.5: the row stays as the opaque identifier every audit event '
                        .'refers to; the label is what goes.',
                ],
                /*
                 * 🛑 A per-user value, because `users.email` is UNIQUE.
                 *
                 * One constant would make the second erasure fail on a
                 * duplicate key — and it would fail at the end, after the
                 * first erasure had already committed. `.invalid` is reserved
                 * by RFC 2606 precisely so that it can never be delivered to.
                 */
                'email' => [
                    'action' => ErasureAction::Overwrite,
                    'replacement' => null,
                    'why' => 'UNIQUE, so the replacement is per-row; `.invalid` is RFC 2606-reserved and '
                        .'undeliverable.',
                ],
                'display_timezone' => [
                    'action' => ErasureAction::Overwrite,
                    'replacement' => null,
                    'why' => 'Nullable, so erasure restores the organisation default rather than inventing one.',
                ],
            ],
            'export' => ['id', 'email_verified_at', 'two_factor_confirmed_at', 'created_at', 'updated_at'],
            'note' => 'The account itself.',
        ],

        'actor_labels' => [
            'subject' => DataSubject::User,
            'via' => 'actor_id',
            'match' => 'key',
            'columns' => [
                /*
                 * 🛑 This table is why erasure and `audit:verify` can both
                 * pass.
                 *
                 * §8.22.5 calls it "the single most important data-model
                 * consequence of the erasure promise", and names the trap:
                 * "denormalising a name into the chained payload makes
                 * 'erasure removes all personal data' and 'the chain still
                 * verifies' mutually exclusive. It is a Phase-00 immutable,
                 * not a late discovery."
                 *
                 * So the audit log hashes `actor_id` and the UI reads the
                 * label from here. Overwriting it changes what a reader sees
                 * and changes nothing the chain covers.
                 */
                'label' => [
                    'action' => ErasureAction::Overwrite,
                    'replacement' => 'Erased user',
                    'why' => '🛑 §8.22.5: the mutable label beside the immutable chain, which is what '
                        .'makes erasure possible without rewriting history. `tombstoned_at` records that it '
                        .'happened.',
                ],
            ],
            'export' => ['actor_id', 'tombstoned_at', 'updated_at'],
            'note' => 'The display label the audit log deliberately does not hash.',
        ],

        'invitations' => [
            'subject' => DataSubject::User,
            'via' => 'email',
            'match' => 'email',
            'columns' => [
                'email' => ['action' => ErasureAction::DeleteRow],
            ],
            'export' => ['organisation_id', 'role', 'expires_at', 'accepted_at', 'revoked_at', 'created_at'],
            'note' => 'Addressed to an email rather than to an account, so the tie is the address.',
        ],

        'password_reset_tokens' => [
            'subject' => DataSubject::User,
            'via' => 'email',
            'match' => 'email',
            'columns' => [
                'email' => ['action' => ErasureAction::DeleteRow],
            ],
            'export' => ['created_at'],
            'note' => 'A pending reset is not something to retain past the account.',
        ],

        'notification_subscriptions' => [
            'subject' => DataSubject::User,
            'via' => 'user_id',
            'match' => 'key',
            'columns' => [
                'user_id' => ['action' => ErasureAction::DeleteRow],
            ],
            'export' => ['organisation_id', 'project_id', 'event', 'channel', 'created_at'],
            'note' => 'A preference exists because the person does.',
        ],

        'notification_digest_items' => [
            'subject' => DataSubject::User,
            'via' => 'user_id',
            'match' => 'key',
            'columns' => [
                'user_id' => ['action' => ErasureAction::DeleteRow],
            ],
            'export' => ['organisation_id', 'project_id', 'created_at'],
            'note' => 'Mail queued for somebody who no longer exists is mail that must not be sent.',
        ],

        'notification_suppressions' => [
            'subject' => DataSubject::User,
            'via' => 'address',
            'match' => 'email',
            'columns' => [
                /*
                 * 🛑 Deleted with the account, and the reasoning is written
                 * down because the opposite choice is also defensible.
                 *
                 * A suppression is the record of "do not mail me". Keeping it
                 * after erasure would mean keeping an address specifically to
                 * recognise it later, which is holding personal data in order
                 * to honour a request about personal data. Deleting it is
                 * sound here because the account goes with it: there is no
                 * subscription left to send against, and a person who returns
                 * arrives through a fresh invitation they accepted.
                 *
                 * The cost is stated rather than hidden: a suppression for an
                 * address with NO account — a reader who unsubscribed — is
                 * not reachable by a user erasure at all, which is §8.22.9's
                 * boundary and is documented with it.
                 */
                'address' => [
                    'action' => ErasureAction::DeleteRow,
                    'why' => 'Keeping it would mean retaining an address in order to honour a request about '
                        .'that address; the account goes with it, so nothing remains to send against.',
                ],
            ],
            'export' => ['organisation_id', 'reason', 'event', 'expires_at', 'created_at'],
            'note' => 'The unsubscribe record.',
        ],

        'sessions' => [
            'subject' => DataSubject::User,
            'via' => 'user_id',
            'match' => 'key',
            'columns' => [
                'ip_address' => ['action' => ErasureAction::DeleteRow],
                'user_agent' => ['action' => ErasureAction::DeleteRow],
                'payload' => ['action' => ErasureAction::DeleteRow],
            ],
            'export' => ['last_activity'],
            'note' => 'Erasure signs the person out everywhere, which is the correct side effect.',
        ],

        DocsSession::TABLE => [
            'subject' => DataSubject::User,
            'via' => 'user_id',
            /*
             * 🛑 And a reader's own: a session from a sign-in provider names
             * the reader identity, not a user. The reader's export left these
             * out and their erasure left last_seen_at in place (RM-803,
             * B07-13).
             */
            'also' => [DataSubject::ReaderIdentity->value => 'reader_identity_id'],
            'match' => 'key',
            'columns' => [
                'last_seen_at' => ['action' => ErasureAction::DeleteRow],
            ],
            'export' => ['organisation_id', 'project_id', 'created_at', 'revoked_at'],
            'note' => 'A reader session, established from a dashboard account or from a sign-in provider (§8.12.10).',
        ],

        'break_glass_grants' => [
            'subject' => DataSubject::User,
            'via' => 'user_id',
            'match' => 'key',
            'columns' => [
                /*
                 * 🛑 The grant row survives. It is a security record: somebody
                 * took emergency access to an organisation's documentation,
                 * and that is the kind of thing an incident review needs
                 * eighteen months later.
                 *
                 * `user_id` is retained as §8.22.5's opaque identifier — it
                 * names a `users` row that holds no name after erasure. The
                 * `reason` is free text somebody typed under pressure and may
                 * well name a person, so it is overwritten.
                 */
                'user_id' => [
                    'action' => ErasureAction::Retain,
                    'why' => '🛑 A security record an incident review needs. §8.22.5’s opaque identifier: '
                        .'it names a row that no longer holds a name.',
                ],
                'reason' => [
                    'action' => ErasureAction::Overwrite,
                    'replacement' => '[erased]',
                    'why' => 'Free text typed under pressure, which may name somebody other than the actor.',
                ],
            ],
            'export' => ['organisation_id', 'project_id', 'opened_at', 'expires_at', 'closed_at'],
            'note' => 'Emergency access (§8.12.24), retained as a security record.',
        ],

        ReaderCredentials::TABLE => [
            'subject' => DataSubject::User,
            'via' => 'created_by',
            'match' => 'key',
            'columns' => [
                /*
                 * The credential belongs to the project, not to whoever made
                 * it, so the row stays and only the trace of the person goes.
                 * Deleting it would revoke a shared link for every reader
                 * using it because the admin who created it left.
                 */
                'last_used_at' => [
                    'action' => ErasureAction::Overwrite,
                    'replacement' => null,
                    'why' => 'The credential belongs to the project; deleting it would revoke a live shared '
                        .'link because the person who created it was erased.',
                ],
            ],
            'export' => ['organisation_id', 'project_id', 'kind', 'label', 'created_at'],
            'note' => 'A shared link or password the person created (§8.12.3).',
        ],

        'reader_identities' => [
            'subject' => DataSubject::ReaderIdentity,
            'via' => 'id',
            'match' => 'key',
            'columns' => [
                /*
                 * 🛑 A different subject, and therefore a different command.
                 *
                 * A reader has no `users` row: they are an identity from
                 * somebody else's identity provider, keyed by `subject_hash`.
                 * `docup:erase <user>` cannot reach them, and pretending it
                 * could would be the most expensive kind of wrong answer. So
                 * the subject is the identity and `docup:erase --reader` is
                 * how it is erased.
                 */
                'display_label' => [
                    'action' => ErasureAction::Overwrite,
                    'replacement' => null,
                    'why' => 'A label from the operator’s identity provider. Nullable, so erasure leaves the '
                        .'identity usable — the reader may still be entitled to read.',
                ],
                'last_seen_at' => [
                    'action' => ErasureAction::Overwrite,
                    'replacement' => null,
                    'why' => 'The last trace of when this person read something.',
                ],
                /*
                 * C-15. Sealed with `APP_KEY`, so an export carries it sealed:
                 * the DN is the reader's own entry in the operator's directory,
                 * which the operator can give them in readable form.
                 */
                'sealed_directory_dn' => [
                    'action' => ErasureAction::Overwrite,
                    'replacement' => null,
                    'why' => 'Where this person is in the operator’s directory, kept only to re-read their entry '
                        .'between sign-ins: whether it is still there, and their groups. Erased, the re-read stops '
                        .'and their directory groups lapse until they next sign in.',
                ],
            ],
            'export' => ['organisation_id', 'binding_id', 'created_at', 'deprovisioned_at'],
            'note' => '🛑 A reader, not a dashboard account — erased with `--reader`, never by a user erasure.',
        ],

        'oauth_grants' => [
            'subject' => DataSubject::ReaderIdentity,
            'via' => 'reader_identity_id',
            'also' => [DataSubject::User->value => 'user_id'],
            'match' => 'key',
            'columns' => [
                /*
                 * §8.24.10's grant to an AI agent. Deleted, not overwritten: a
                 * reader who is erased should not leave an agent able to read
                 * as them, and the grant's tokens go with it by cascade. The
                 * audit chain keeps that the grant existed (§8.24.14).
                 */
                'last_used_at' => ['action' => ErasureAction::DeleteRow],
            ],
            'export' => ['organisation_id', 'client', 'resource', 'scope', 'expires_at', 'revoked_at', 'created_at'],
            'note' => 'An AI agent the reader connected (§8.24.13).',
        ],

        'agent_usage_hourly' => [
            'subject' => DataSubject::ReaderIdentity,
            'via' => 'principal_id',
            'also' => [DataSubject::User->value => 'principal_id'],
            'match' => 'key',
            'columns' => [
                /*
                 * §8.24.14's rollup of what this person's agents did. Deleted
                 * rather than made anonymous: a row for one hour, one project
                 * and one application can say who it was without its id.
                 */
                'hour' => ['action' => ErasureAction::DeleteRow],
            ],
            'export' => ['organisation_id', 'client', 'project_id', 'tool', 'calls', 'results', 'bytes', 'refusals'],
            'note' => 'How much the AI agents acting for this person read, by the hour (§8.24.14). Never what they searched for.',
        ],

        'acme_accounts' => [
            'subject' => DataSubject::Installation,
            'via' => null,
            'match' => 'none',
            'columns' => [
                /*
                 * 🛑 Reported, not erased, and this is §8.22.9's "documented
                 * procedure" rather than a gap.
                 *
                 * The address was given to a certificate authority, which
                 * holds its own copy and sends expiry warnings to it. Nulling
                 * it here erases nothing at the CA and removes the only record
                 * of which address the installation registered. So the command
                 * reports it with the procedure: deregister or update the
                 * account at the CA, then clear it here.
                 */
                'contact' => [
                    'action' => ErasureAction::OperatorAction,
                    'why' => '🛑 Held by the certificate authority as well. Clearing it locally erases '
                        .'nothing there and loses the record of what was registered: update the ACME account '
                        .'at the CA first (§8.10.17), then clear it.',
                ],
            ],
            'export' => [],
            'note' => 'An operator contact given to a certificate authority — installation-level, not a user’s.',
        ],

        'security_events' => [
            'subject' => DataSubject::Installation,
            'via' => null,
            'match' => 'none',
            'columns' => [
                /*
                 * 🛑 An address with no person attached. A security event is
                 * written for a request DocUp refused before anybody was
                 * identified, so no user or reader erasure can name its rows,
                 * and guessing a person from an address would be worse than
                 * the record. §20.3's seven-day purge (thirty at most) is its
                 * erasure latency, and the procedure for a sooner request
                 * names the address directly.
                 */
                'ip_address' => [
                    'action' => ErasureAction::OperatorAction,
                    'why' => '🛑 Tied to no person a request can name: the event was refused before anyone was '
                        .'identified. docup:purge removes it after the security_events retention (§20.3, seven '
                        .'days by default); to erase sooner, delete the rows carrying that address.',
                ],
            ],
            'export' => [],
            'note' => 'The raw source address of a named security event (§8.22.2); the only place a raw IP is kept.',
        ],
    ];

    /**
     * Every personal column, as `table.column`.
     *
     * @return list<string>
     */
    public static function columns(): array
    {
        $columns = [];

        foreach (self::TABLES as $table => $entry) {
            foreach (array_keys($entry['columns']) as $column) {
                $columns[] = $table.'.'.$column;
            }
        }

        sort($columns);

        return $columns;
    }

    /**
     * The tables whose rows belong to the given subject.
     *
     * @return list<string>
     */
    public static function tablesFor(DataSubject $subject): array
    {
        $tables = [];

        foreach (self::TABLES as $table => $entry) {
            if ($entry['subject'] === $subject || isset($entry['also'][$subject->value])) {
                $tables[] = $table;
            }
        }

        return $tables;
    }

    /**
     * One table's declaration, as one kind of subject is tied to it.
     *
     * @param  DataSubject|null  $as  the subject asking; null for the declaration's own
     * @return array{
     *     subject: DataSubject,
     *     via: string|null,
     *     match: 'key'|'email'|'none',
     *     columns: array<string, array{action: ErasureAction, replacement?: string|null, why?: string}>,
     *     export: list<string>,
     *     note: string,
     * }
     *
     * @throws \InvalidArgumentException when the table is not declared
     */
    public static function table(string $table, ?DataSubject $as = null): array
    {
        if (! array_key_exists($table, self::TABLES)) {
            throw new \InvalidArgumentException($table.' holds no declared personal data');
        }

        $entry = self::TABLES[$table];
        $also = $entry['also'] ?? [];
        unset($entry['also']);

        if ($as !== null && $entry['subject'] !== $as && isset($also[$as->value])) {
            return ['subject' => $as, 'via' => $also[$as->value]] + $entry;
        }

        return $entry;
    }
}
