<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Support;

use App\Analytics\DailySalt;
use App\Auth\OrganisationContext;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * 🛑 **InnoDB FULLTEXT cannot see rows inserted in an uncommitted
 * transaction**, so a §8.16 test cannot use `DatabaseTransactions`.
 *
 * Measured on MySQL 8.4, and it cost an hour: the documents were in
 * `search_documents`, the scope rows were right, the authorised scope held one
 * fact, the parsed query held one term — and `MATCH … AGAINST` returned
 * **nothing**. InnoDB maintains a FULLTEXT index through auxiliary tables that
 * are written at **commit**, so inside the wrapping transaction every row is
 * invisible to a match while being perfectly visible to a `SELECT`.
 *
 * That is not a quirk of the test harness. It is why this trait exists rather
 * than a `DatabaseTransactions` with a workaround: there is no workaround. A
 * search test has to commit.
 *
 * ## What that costs, and how it is paid
 *
 * Every other feature test in this project rolls back. These do not, so they
 * clean up explicitly — and the cleanup is deliberately **by organisation**,
 * because §8.2.1's cascades do most of the work: deleting an organisation
 * removes its projects, versions, manifests, mounts, domains and
 * `search_mount_scopes` rows with it.
 *
 * 🛑 The three search tables are swept separately, because §8.16.11 declines
 * foreign keys on `search_documents` "because the retention sweep must not
 * cascade" — so nothing removes them when their organisation goes, by design.
 * `search_build_index` is the same. That is the requirement working as
 * specified, and the price of it is these four lines.
 *
 * Added to §14.3's trap list, beside the two other InnoDB FULLTEXT findings
 * ADR 0004 records: the `FTS_DOC_ID` insert failure and the one-index-per-ALTER
 * limit.
 */
trait CommitsSearchDocuments
{
    /** @var list<SearchFixture> */
    private array $searchFixtures = [];

    /**
     * 🛑 Organisations created by a test **outside** a fixture.
     *
     * The hole was found by leaving six of them behind:
     * `SearchApiTest` mints a token in a second organisation to prove §8.2.2's
     * "404, never 403", and that organisation is not a {@see SearchFixture},
     * so nothing swept it. Because these tests commit, the rows survived the
     * run — and `RoleAssignmentConstraintsTest`, which asserts over the *whole*
     * `role_assignments` table, then failed against somebody else's data.
     *
     * The failure is worth describing because of how it reads: a test that
     * never touched search fails, in a different directory, for a reason that
     * is not in its own file.
     *
     * @var list<string>
     */
    private array $searchOrganisations = [];

    /**
     * 🛑 Users created after the first fixture, committed like everything
     * else here. Left behind, they accumulated run after run (530 of them
     * when this was found, RM-361) until a factory's random address met one
     * and an unrelated test failed on the unique index.
     *
     * @var list<string>|null raw 16-byte ids; null until the listener is registered
     */
    private ?array $committedUsers = null;

    /** A tracked fixture; {@see self::cleanUpCommittedSearchData()} removes its rows. */
    protected function searchFixture(string $label): SearchFixture
    {
        if ($this->committedUsers === null) {
            $this->committedUsers = [];
            User::created(function (User $user): void {
                $this->committedUsers[] = $user->id;
            });
        }

        $fixture = new SearchFixture(app(OrganisationContext::class), $label);

        $this->searchFixtures[] = $fixture;

        return $fixture;
    }

    /**
     * A tracked second project in `$of`'s organisation, mounted on its host.
     *
     * 🛑 What §8.16.10's "cross-project search within a collection" is built
     * from. Two calls to {@see self::searchFixture()} give two projects that
     * can never see each other — different organisation, different host — so a
     * federation test written that way asserts nothing.
     */
    protected function searchSibling(SearchFixture $of, string $label): SearchFixture
    {
        $fixture = $of->sibling($label);

        $this->searchFixtures[] = $fixture;

        return $fixture;
    }

    /**
     * Track an organisation a test created without a {@see SearchFixture}.
     *
     * Call it in the same expression that creates one, so the tracking cannot
     * drift from the creation — see {@see self::$searchOrganisations} for what
     * drifting apart cost.
     */
    protected function trackSearchOrganisation(string $id): string
    {
        $this->searchOrganisations[] = $id;

        return $id;
    }

    /**
     * Remove everything the tracked fixtures wrote.
     *
     * Called from `tearDown()`, which PHPUnit runs even when a test fails — so
     * a failing search test does not leave its documents behind for the next
     * one to find.
     */
    protected function cleanUpCommittedSearchData(): void
    {
        $context = app(OrganisationContext::class);

        foreach ($this->searchFixtures as $fixture) {
            $fixture->cleanUp();
        }

        $organisations = [
            ...array_map(
                static fn (SearchFixture $fixture): string => $fixture->organisation->id,
                $this->searchFixtures,
            ),
            ...$this->searchOrganisations,
        ];

        $this->searchFixtures = [];
        $this->searchOrganisations = [];

        /*
         * 🛑 And the day's analytics salt, which these tests can mint without
         * touching analytics: a refusal keys `access_decisions.ip_hash` with
         * §8.17.3's daily salt (§8.22.1, D2-08), and a search test's refused
         * scopes are refusals. Committed, the row would outlive the test, and
         * `RetentionTest` seeds today's salt with a plain insert that the
         * unique `day` would then refuse — in another directory, for a reason
         * not in its own file. Nothing else commits a salt; every other suite
         * rolls back. The memo goes with the row, for the reason
         * `DailySalt::flushMemo()` gives.
         */
        DB::table('analytics_salts')->delete();
        DailySalt::flushMemo();

        // No foreign key restricts a user's deletion: their roles go with them, and the audit chain names none by key.
        DB::table('users')->whereIn('id', $this->committedUsers ?? [])->delete();
        $this->committedUsers = null;

        if ($organisations === []) {
            return;
        }

        $context->spanAllOrganisations();

        /*
         * 🛑 `DB::table()` and not Eloquent. §8.2.1's global scope would need a
         * declared tenant per organisation, and a `delete()` through the model
         * would then be three queries per fixture where this is one — in
         * teardown, where an exception is reported against the next test rather
         * than this one.
         */
        DB::table('search_documents')->delete();
        // §8.24.9's knowledge sections: committed beside their search
        // documents, with no foreign key for the same reason, so they go too.
        DB::table('knowledge_sections')->delete();
        DB::table('search_build_index')->delete();
        DB::table('organisations')->whereIn('id', $organisations)->delete();

        /*
         * §20.3's decision log carries no foreign key to an organisation — it
         * is day-partitioned and §10.7 says partitioned InnoDB cannot carry
         * one — so its rows are swept by organisation rather than left to
         * accumulate across a suite run.
         */
        DB::table('access_decisions')->whereIn('organisation_id', $organisations)->delete();

        /*
         * 🛑 `audit_events` is **truncated**, not deleted from, and the
         * distinction is §8.22.1's.
         *
         * These tests commit, so the audit rows the real `Publisher` and
         * `Invalidation` write during them survive the test — and
         * `AuditExportTest` legitimately expects the table to hold only its
         * own event, because §8.22's export is installation-wide unless
         * `--organisation` narrows it. Left behind, 169 of these rows made
         * that test fail.
         *
         * `DELETE` is not an option: §8.22.1 makes the table append-only
         * with a trigger, and the trigger answers for itself —
         * `SQLSTATE[42000] … 1142 DELETE denied: audit_events is append-only;
         * purge by DROP PARTITION (SPEC 20.3)`, raised as MySQL's own
         * permission error. The first version of this trait tried it and every
         * search test failed, **but only once the triggers existed**, which is
         * CI's state and was not this container's.
         *
         * `TRUNCATE` is DDL: it does not fire a row trigger, it is what
         * §20.3 means by purging a partitioned table wholesale, and it acts
         * on a **disposable test schema** rather than on an installation's
         * trail. Nothing is lost: every other suite rolls back, so the only
         * rows here are the ones these tests just made.
         *
         * 🛑 It is deliberately NOT a helper anything else can reach. An
         * application path that truncated this table would be the one thing
         * §8.22.1 exists to prevent, and `SearchArchitectureTest` asserts no
         * code under `app/` mentions it.
         */
        DB::statement('TRUNCATE TABLE `audit_events`');
        DB::statement('TRUNCATE TABLE `audit_anchors`');
        DB::statement('TRUNCATE TABLE `audit_chain_heads`');

        $context->forget();
    }
}
