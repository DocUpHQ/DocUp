<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Operations;

use App\Operations\BackupItem;
use App\Operations\BackupKind;
use Tests\TestCase;

/**
 * §15.2's backup set, as a registry rather than a sentence in a document.
 *
 * Every test here walks `BackupItem` instead of naming members, for the reason
 * `UnsafeModesTest` gives: a test that lists the set is a second copy of the
 * set, and it passes while a member added later declares nothing. The one
 * exception is the test asserting the registry holds exactly what §15.2's
 * clause enumerates, which has to spell them out to be that assertion.
 */
final class BackupSetTest extends TestCase
{
    /** 🛑 The set is §15.2's, member for member. */
    public function test_the_registry_holds_the_set_the_clause_enumerates(): void
    {
        $declared = array_map(
            static fn (BackupItem $item): string => $item->value,
            BackupItem::cases(),
        );

        // SPEC 15.2: "MySQL; the artifact tree or object store; APP_KEY and
        // APP_PREVIOUS_KEYS; the audit HMAC key k_audit; the Ed25519 grant
        // keypair; the certificate store; envelope data keys" - then the three
        // it names as derivable, and the edge store this project adds.
        foreach ([
            'database', 'artifacts', 'app_key', 'app_previous_keys', 'audit_key',
            'grant_keypair', 'certificate_store', 'envelope_data_keys',
            'search_index', 'fragment_cache', 'rendered_theme_css',
        ] as $member) {
            $this->assertContains($member, $declared, $member.' is in SPEC 15.2 and not in the registry');
        }
    }

    /**
     * 🛑 Artifacts before the database, which is the whole of §15.2's ordering
     * clause and the one mistake that produces a working restore of a broken
     * installation.
     */
    public function test_artifacts_are_restored_before_the_database(): void
    {
        $artifacts = BackupItem::Artifacts->order();
        $database = BackupItem::Database->order();

        $this->assertNotNull($artifacts);
        $this->assertNotNull($database);
        $this->assertLessThan(
            $database,
            $artifacts,
            'SPEC 15.2: artifacts before the database, because version rows reference build ids',
        );
    }

    /** The order the backup and the restore both walk is actually sorted. */
    public function test_the_restore_order_is_sorted_and_complete(): void
    {
        $order = BackupItem::inRestoreOrder();

        $this->assertCount(count(BackupItem::cases()), $order);

        $previous = -1;

        foreach ($order as $item) {
            $position = $item->order() ?? PHP_INT_MAX;

            $this->assertGreaterThanOrEqual($previous, $position, $item->value.' is out of order');

            $previous = $position;
        }
    }

    /** Every member says what it is, in words an operator can act on. */
    public function test_every_member_describes_itself(): void
    {
        foreach (BackupItem::cases() as $item) {
            $description = $item->describes();

            // Prose, not a restatement of the case name: a member described as
            // 'theme assets' tells an operator deciding what to restore nothing
            // they did not already have. DOCUP_AUDIT_KEY appears in one of these
            // on purpose, so this asserts shape rather than banning underscores.
            $this->assertNotSame('', $description, $item->value.' describes nothing');
            $this->assertStringContainsString(' ', $description, $item->value.' describes itself in one word');
            $this->assertNotSame(
                str_replace('_', ' ', $item->value),
                strtolower($description),
                $item->value.' describes itself as its own name with the underscores taken out',
            );
        }
    }

    /**
     * 🛑 "We did not back it up" is a decision and has to read as one.
     *
     * The same rule `ColumnCoverageTest` applies to a retained personal-data
     * column: an absence with no stated reason is indistinguishable from an
     * oversight, and this set is the one place an oversight is invisible until
     * a restore.
     */
    public function test_every_absence_states_its_reason(): void
    {
        foreach (BackupItem::cases() as $item) {
            if (! in_array($item->kind(), [BackupKind::Derivable, BackupKind::OperatorHeld], true)) {
                continue;
            }

            $reason = $item->reason();

            $this->assertNotNull($reason, $item->value.' is absent from the archive and states no reason');
            $this->assertGreaterThan(40, strlen((string) $reason), $item->value.' states a reason too short to act on');
        }
    }

    /** What is copied, is copied to a declared path; what is not, has none. */
    public function test_only_copied_members_have_a_path(): void
    {
        foreach (BackupItem::cases() as $item) {
            if ($item->kind() === BackupKind::Copied) {
                $this->assertNotNull($item->path(), $item->value.' is copied and has no archive path');

                continue;
            }

            $this->assertNull($item->path(), $item->value.' is not copied and declares an archive path');
        }
    }

    /** The three operator-held members are the three keys, each with its variable. */
    public function test_the_operator_held_members_are_the_three_keys(): void
    {
        $held = BackupItem::ofKind(BackupKind::OperatorHeld);

        $this->assertSame(
            ['APP_KEY', 'APP_PREVIOUS_KEYS', 'DOCUP_AUDIT_KEY'],
            array_map(static fn (BackupItem $item): string => (string) $item->variable(), $held),
        );
    }

    /** A member inside the dump is not also claimed as a file. */
    public function test_nothing_in_the_database_claims_a_path_of_its_own(): void
    {
        foreach (BackupItem::ofKind(BackupKind::InsideTheDatabase) as $item) {
            $this->assertNull($item->path(), $item->value.' is in the dump and also claims a path');
            $this->assertSame(
                BackupItem::Database->order(),
                $item->order(),
                $item->value.' is in the dump and is ordered apart from it',
            );
        }
    }
}
