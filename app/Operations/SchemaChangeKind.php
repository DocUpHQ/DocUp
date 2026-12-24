<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Operations;

/**
 * What one pending statement does to the schema, in §10.9's vocabulary.
 *
 * §10.9's expand/contract rule divides schema changes by whether a previous
 * release's code can still run against the result. An added column is
 * invisible to code that does not know about it; a dropped column is not.
 *
 * 🛑 {@see Unknown} is treated as a contraction, not as safe. A classifier
 * that defaulted to "probably fine" would pass exactly the statements nobody
 * anticipated, which is the set most likely to contain the one that breaks a
 * rollback. Failing closed costs an occasional ledger entry for a statement
 * that did not need one; failing open costs an installation.
 */
enum SchemaChangeKind: string
{
    /** A new table. Nothing previously existed to break. */
    case Create = 'create';

    /**
     * An addition: a column, an index, a constraint.
     *
     * The "expand" half of expand/contract. Safe for a previous release's code
     * because it cannot reference what it has never heard of — with one
     * exception this does not try to detect: a new `NOT NULL` column with no
     * default breaks an older release's `INSERT`. §10.9's own answer is that
     * migrations are reviewed, and an added column in this project always
     * carries a default or a nullable flag.
     */
    case Expand = 'expand';

    /**
     * A removal or rename of something data lives in.
     *
     * The "contract" half, and the only kind the ledger governs. A previous
     * release's code reads this column; after the statement runs, it cannot.
     */
    case Contract = 'contract';

    /**
     * A reshape that keeps the column but may rebuild the table.
     *
     * `MODIFY`, `CHANGE` without a rename, a dropped index or foreign key.
     * Older code keeps working, so the ledger does not govern it — but on a hot
     * table it is the statement most likely to hold a lock for minutes, which
     * is the other half of what §10.9 is worried about.
     */
    case Rewrite = 'rewrite';

    /**
     * A data statement: `INSERT`, `UPDATE`, `DELETE`.
     *
     * Not governed by the ledger, but on a hot table an `UPDATE` or a
     * `DELETE` locks every row it touches, so it warns there (RM-804, B32-4).
     */
    case Data = 'data';

    /**
     * A statement that only reads: `SELECT`, `SHOW`, `DESCRIBE`, `EXPLAIN`.
     *
     * Migrations read to decide what to do - whether a collation exists,
     * whether a column is already there. Not a change, and unlike
     * {@see Unknown} this is a classification rather than an absence of one:
     * these four verbs provably alter nothing, so treating them as
     * contractions would be noise rather than caution.
     */
    case Read = 'read';

    /**
     * Something this classifier does not recognise.
     *
     * 🛑 Refused: {@see UpgradePlan::refusals()} stops an upgrade holding one
     * until the classifier recognises it. It has no removal target, so a
     * ledger entry could not cover it; it used to be printed as a warning and
     * then applied (RM-804, B32-3). See the class docblock: the unanticipated
     * statement is the one worth stopping.
     */
    case Unknown = 'unknown';

    /**
     * Does §10.9's expand/contract rule govern this kind?
     *
     * True means the statement needs a {@see ContractLedger} entry declaring
     * the release that stopped using the thing it removes.
     */
    public function governed(): bool
    {
        return $this === self::Contract || $this === self::Unknown;
    }

    /**
     * Can this hold a long lock when the table is large?
     *
     * Used only to decide what to warn about on a hot table. A `CREATE TABLE`
     * is instant whatever the schema holds; a `MODIFY COLUMN` is not.
     */
    public function mayBlock(): bool
    {
        return match ($this) {
            self::Contract, self::Rewrite, self::Unknown => true,
            // A data statement is judged by its verb: SchemaChange::mayBlockHotTable().
            self::Create, self::Expand, self::Data, self::Read => false,
        };
    }

    /** One-word label for the plan table. */
    public function label(): string
    {
        return $this->value;
    }
}
