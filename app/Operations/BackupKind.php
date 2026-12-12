<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Operations;

/**
 * How a member of §15.2's backup set is held.
 *
 * The set is "non-obvious and interdependent" in §15.2's own words, and the
 * interdependence is the part that bites: three of its members are inside the
 * database as ciphertext, one more is the key that unwraps them, and three are
 * deliberately absent. An operator who reads "back up MySQL and the artifacts"
 * has backed up two of those three categories and lost every provider secret.
 *
 * So each member declares which of these it is, and `BackupSetTest` asserts the
 * declaration matches what `docup:backup` actually writes. A set declared and
 * not enforced is the shape §20.3 had before Phase 35: a published list nothing
 * read.
 */
enum BackupKind: string
{
    /** Written into the archive by `docup:backup`. */
    case Copied = 'copied';

    /**
     * Required for a working restore and NOT written into the archive.
     *
     * 🛑 Deliberate. An archive holding both the sealed provider secrets and
     * the key that unseals them is one object whose theft is total compromise,
     * and backups are the copy that leaves the building. `docup:backup` records
     * a *fingerprint* of each so a restore can prove the key it has is the key
     * that sealed the data, without the archive ever carrying the key.
     */
    case OperatorHeld = 'operator_held';

    /**
     * Inside the database dump, as ciphertext, unreadable without `APP_KEY`.
     *
     * Listed because §15.2 lists it: an operator cannot see from a dump that
     * the grant keypair and every certificate key are in there, and cannot see
     * that `APP_KEY` is what makes them readable.
     */
    case InsideTheDatabase = 'inside_the_database';

    /**
     * Derivable or re-issuable, and therefore absent on purpose.
     *
     * §15.2 names three; the edge's own ACME store is a fourth, because a
     * restore to a different hostname has to re-issue anyway.
     */
    case Derivable = 'derivable';

    /** Where the item is, in the words `docup:backup` prints. */
    public function label(): string
    {
        return match ($this) {
            self::Copied => 'in the archive',
            self::OperatorHeld => 'operator-held, fingerprinted only',
            self::InsideTheDatabase => 'in the database dump, as ciphertext',
            self::Derivable => 'not backed up, by design',
        };
    }
}
