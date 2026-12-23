<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * §9.1 schema rules that are properties of the live schema rather than of the
 * source, so an architecture test scanning files cannot see them.
 *
 * These run against real MySQL by necessity: collation, generated columns and
 * partitioning are server concepts, and a portable assertion about them would
 * be an assertion about nothing.
 */
final class SchemaConformanceTest extends TestCase
{
    private const REQUIRED_COLLATION = 'utf8mb4_0900_ai_ci';

    /**
     * §9.1.6 (as amended, RM-771): hostnames are
     * `VARCHAR(253) CHARACTER SET ascii COLLATE ascii_bin`, because host
     * comparison is byte-exact and case-folding a hostname under a Unicode
     * collation is how two different hosts come to look like one. So are
     * other ASCII values compared byte for byte: protocol values echoed back
     * by another party, digests and key identifiers, and names from a
     * case-sensitive grammar.
     *
     * 🛑 By column, not by collation: allowing `ascii_bin` anywhere let any
     * new column take it, an email or a slug compared with what a person
     * typed among them (RM-771, B63-5). A new column joins a group here, with
     * the reason it is compared byte for byte.
     *
     * @var array<string, list<string>>
     */
    private const ASCII_BIN_COLUMNS = [
        'hostnames' => [
            'certificate_issuance_attempts.host',
            'certificate_issuance_attempts.registered_domain',
            'certificates.active_host',
            'certificates.host',
            'domain_claims.active_apex',
            'domain_claims.apex',
            'domain_events.host',
            'domain_tombstones.host',
            'domains.claimed_host',
            'domains.host',
            'issuance_budgets.registered_domain',
            'repositories.provider_host',
            'repository_credentials.provider_host',
        ],
        'protocol values echoed back by another party, matched exactly' => [
            'binding_test_logins.code_verifier',
            'binding_test_logins.in_response_to',
            'oidc_authorisation_requests.code_verifier',
            'oidc_authorisation_requests.handoff_challenge',
            'reader_handoff_codes.challenge',
            'role_inheritance_requests.state',
            'saml_auth_requests.handoff_challenge',
            'saml_auth_requests.in_response_to',
        ],
        'digests and key identifiers' => [
            'api_references.bundle_sha256',
            'auth_provider_bindings.kek_fingerprint',
            'grant_signing_keys.kek_fingerprint',
            'grant_signing_keys.kid',
        ],
        'names from a case-sensitive grammar' => [
            'api_reference_settings.reference_name',
            'api_reference_settings.scope_key',
            'api_references.name',
            'api_references.openapi_version',
            'component_variables.name',
            'project_version_slug_history.language',
            'provider_group_mappings.binding_scope_type',
            'provider_group_mappings.scope_type',
            'provider_group_mappings.target_value',
            'version_slug_reservations.language',
        ],
    ];

    /**
     * 🛑 Every table on the required collation.
     *
     * The hazard this guards is not sorting accuracy. A comparison between a
     * `utf8mb4_0900_ai_ci` column and a `utf8mb4_unicode_ci` one fails with
     * "Illegal mix of collations", so a schema that is half converted does not
     * behave slightly differently — it throws on the first query spanning the
     * boundary. The framework skeleton's default is `utf8mb4_unicode_ci`,
     * so a table created without thought lands on the wrong side of it.
     */
    public function test_every_table_uses_the_required_collation(): void
    {
        $database = (string) DB::connection()->getDatabaseName();

        /** @var list<object{TABLE_NAME: string, TABLE_COLLATION: string|null}> $rows */
        $rows = DB::select(
            'SELECT TABLE_NAME, TABLE_COLLATION
               FROM information_schema.TABLES
              WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = ?
              ORDER BY TABLE_NAME',
            [$database, 'BASE TABLE'],
        );

        $this->assertNotEmpty($rows, 'no tables found; has the test database been migrated?');

        $wrong = [];

        foreach ($rows as $row) {
            if ($row->TABLE_COLLATION !== self::REQUIRED_COLLATION) {
                $wrong[] = $row->TABLE_NAME.' ('.($row->TABLE_COLLATION ?? 'null').')';
            }
        }

        $this->assertSame(
            [],
            $wrong,
            'these tables are not on '.self::REQUIRED_COLLATION.' (§9.1.6): '.implode(', ', $wrong)
        );
    }

    /**
     * And every string column, which the table default does not guarantee:
     * `ALTER TABLE … COLLATE =` changes what new columns inherit and leaves
     * existing ones alone, so a table can report the right collation while its
     * columns disagree.
     */
    public function test_every_string_column_uses_the_required_collation(): void
    {
        $database = (string) DB::connection()->getDatabaseName();

        /** @var list<object{TABLE_NAME: string, COLUMN_NAME: string, COLLATION_NAME: string}> $rows */
        $rows = DB::select(
            'SELECT TABLE_NAME, COLUMN_NAME, COLLATION_NAME
               FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = ?
                AND COLLATION_NAME IS NOT NULL
                AND COLLATION_NAME <> ?
              ORDER BY TABLE_NAME, COLUMN_NAME',
            [$database, self::REQUIRED_COLLATION],
        );

        $wrong = [];

        $allowed = array_merge(...array_values(self::ASCII_BIN_COLUMNS));
        $seen = [];

        foreach ($rows as $row) {
            if ($row->COLLATION_NAME === 'ascii_bin' && in_array($row->TABLE_NAME.'.'.$row->COLUMN_NAME, $allowed, true)) {
                $seen[] = $row->TABLE_NAME.'.'.$row->COLUMN_NAME;

                continue;
            }

            $wrong[] = $row->TABLE_NAME.'.'.$row->COLUMN_NAME.' ('.$row->COLLATION_NAME.')';
        }

        $this->assertSame(
            [],
            $wrong,
            'these columns are not on '.self::REQUIRED_COLLATION.' (§9.1.6): '.implode(', ', $wrong)
        );

        // And no entry outlives its column, so the list stays the schema's.
        $this->assertSame([], array_values(array_diff($allowed, $seen)), 'allowed as ascii_bin, but not an ascii_bin column');
    }

    /**
     * §9.1.1 applies to foreign keys as well as primary keys, and a mismatched
     * key width is the kind of thing that works until the table grows: MySQL
     * will not use an index when it has to convert the value, so the join
     * degrades to a scan rather than failing.
     */
    public function test_every_id_column_is_binary_16(): void
    {
        $database = (string) DB::connection()->getDatabaseName();

        /** @var list<object{TABLE_NAME: string, COLUMN_NAME: string, DATA_TYPE: string, CHARACTER_MAXIMUM_LENGTH: int|null}> $rows */
        $rows = DB::select(
            "SELECT TABLE_NAME, COLUMN_NAME, DATA_TYPE, CHARACTER_MAXIMUM_LENGTH
               FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = ?
                AND (COLUMN_NAME = 'id' OR COLUMN_NAME LIKE '%\\_id')
              ORDER BY TABLE_NAME, COLUMN_NAME",
            [$database],
        );

        $this->assertNotEmpty($rows);

        // Framework-owned tables keep their own key shapes: §9.1.3 allowlists
        // the queue tables' AUTO_INCREMENT by name for the same reason, and
        // Laravel's queue driver reads those integer keys directly.
        $frameworkTables = ['jobs', 'job_batches', 'failed_jobs', 'migrations', 'sessions'];

        /*
         * 🛑 Columns that end in `_id` and are **not DocUp identifiers**.
         *
         * §9.1.1 governs "every primary and foreign key" — the keys DocUp
         * issues, where UUIDv7's time ordering is the index-locality property
         * the whole decision rests on (ADR 0006). A column holding a *foreign
         * system's* identifier is data, not a key: ADR 0009 verified that the
         * five providers of §8.3.1 issue an `int64` or a braced UUIDv4, so
         * `BINARY(16)` is not merely inconvenient here but impossible, and the
         * locality argument does not apply to a value we did not mint.
         *
         * Exempted by exact `table.column`, never by pattern, so adding one is
         * a visible act with a reviewer. The matching rule is deliberately
         * crude and this list is deliberately short: if it ever grows past a
         * handful, the question to ask is whether the naming convention is
         * wrong rather than whether the test is.
         */
        $foreignIdentifierColumns = [
            'repositories.provider_repo_id',    // §18.27 / ADR 0009: the provider's own id
            'build_requests.delivery_id',       // §8.5.4: the provider's own webhook delivery id
            // The same column for the same reason, one table along:
            // §8.19.3's replay ledger is keyed on whatever the
            // provider calls its delivery, and the five of §8.3.1 do not
            // agree — GitHub sends a UUIDv4 string, Bitbucket a braced one,
            // Gitea an opaque token. Storing it as BINARY(16) would mean
            // parsing a foreign system's identifier before we are allowed
            // to remember we have seen it, and failing to parse would mean
            // failing to detect a replay.
            'incoming_webhook_deliveries.delivery_id',
        ];

        /*
         * 🛑 §8.16.11's named exception, and the only one §9.1.3 allows.
         *
         * > "The FULLTEXT search table carries the **single allowlisted
         * > `AUTO_INCREMENT`** in the schema: an ordinary surrogate `id`,
         * > alongside a `uuid BINARY(16)` business key."
         *
         * So `search_documents.id` is a BIGINT by requirement, and the
         * §9.1.1 business key is `uuid` beside it — which this test's own
         * `%_id` pattern does not match, so the key that IS BINARY(16) is
         * invisible here and the one that is not is the one it sees.
         *
         * Exempted by exact `table.column` like the list above, never by
         * pattern, so adding one stays a visible act. ADR 0004 is why the
         * exception exists at all: InnoDB wants a monotonically increasing
         * integer for a FULLTEXT index and declaring `FTS_DOC_ID` breaks
         * bulk inserts, so the surrogate is the one thing DocUp may declare.
         */
        $fulltextSurrogate = ['search_documents.id'];

        /*
         * 🛑 §15.1's correlation identifier, which is not an identifier of a
         * ROW and must not become one.
         *
         * `build_requests.request_id` holds `bin2hex(random_bytes(16))` as the
         * 32 hex characters the log stream carries. The whole value of the
         * column is that an operator can paste it from a log line into a `WHERE`
         * clause and back, so it is stored in the form it is read in. Storing it
         * as BINARY(16) would mean every lookup went through `UNHEX()` and every
         * answer through `HEX()`, and the first person to forget would get an
         * empty result rather than an error.
         *
         * It is also deliberately NOT a key: nothing references it, it has no
         * uniqueness constraint, and a collision costs one confusing search
         * rather than a broken row. §9.1.4's rule about tokens does not reach it
         * either — it is not a security token, it authorises nothing, and it is
         * printed in full to anybody who can read a build log by design.
         *
         * Exempted by exact `table.column`, like every list above, so a second
         * `%_id` column that is not BINARY(16) is still a visible act.
         *
         * `security_events.request_id` is the same value for the same reason
         * (C-10): it joins a named attack's raw address to the log
         * lines of the request that made it, and is pasted, not computed. So
         * is `access_decisions.request_id` (D2-08): §8.22.3's "a support
         * question maps to a log row" is a reader quoting the `X-Request-Id`
         * of a refusal, and an operator pasting it into a `WHERE`.
         */
        $correlationIdentifiers = [
            'access_decisions.request_id',
            'build_requests.request_id',
            'security_events.request_id',
        ];

        $wrong = [];

        foreach ($rows as $row) {
            if (in_array($row->TABLE_NAME, $frameworkTables, true)) {
                continue;
            }

            if (in_array($row->TABLE_NAME.'.'.$row->COLUMN_NAME, $foreignIdentifierColumns, true)) {
                continue;
            }

            if (in_array($row->TABLE_NAME.'.'.$row->COLUMN_NAME, $fulltextSurrogate, true)) {
                continue;
            }

            if (in_array($row->TABLE_NAME.'.'.$row->COLUMN_NAME, $correlationIdentifiers, true)) {
                continue;
            }

            if ($row->DATA_TYPE !== 'binary' || $row->CHARACTER_MAXIMUM_LENGTH !== 16) {
                $wrong[] = sprintf(
                    '%s.%s (%s%s)',
                    $row->TABLE_NAME,
                    $row->COLUMN_NAME,
                    $row->DATA_TYPE,
                    $row->CHARACTER_MAXIMUM_LENGTH === null ? '' : '('.$row->CHARACTER_MAXIMUM_LENGTH.')',
                );
            }
        }

        $this->assertSame(
            [],
            $wrong,
            'these identifier columns are not BINARY(16) (§9.1.1): '.implode(', ', $wrong)
        );
    }
}
