<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\DataProtection;

/**
 * What erasure does to a personal-data column.
 *
 * 🛑 Four outcomes, because "delete it" is only honest for one of them and a
 * register with one outcome would be a register that lies about three.
 */
enum ErasureAction: string
{
    /**
     * The row goes.
     *
     * For rows that exist only because the person does: a notification
     * subscription, a session, an unaccepted invitation. Nothing else refers
     * to them and nothing is owed about them.
     */
    case DeleteRow = 'delete_row';

    /**
     * The value is overwritten with a tombstone.
     *
     * 🛑 §8.22.5's mechanism, and the reason `actor_labels` exists as a
     * separate mutable table: the audit chain hashes opaque identifiers only,
     * so the label can be overwritten without breaking the chain. Overwriting
     * rather than nulling where the column is `NOT NULL`, and where a reader
     * of the row should see that somebody was erased rather than that the data
     * was never there.
     */
    case Overwrite = 'overwrite';

    /**
     * The value stays, because it is an opaque identifier.
     *
     * 🛑 §8.22.5: "the audit chain MUST hash only opaque identifiers — actor
     * id, subject reference, reason code, rule id." A `user_id` on a security
     * record is such an identifier: it names a row that no longer holds a name,
     * an address or a label. Retaining it is what keeps "erasure removes all
     * personal data" and "the chain still verifies" from being mutually
     * exclusive, and every retention here states its reason.
     */
    case Retain = 'retain';

    /**
     * Erasure needs the operator, and the command says so.
     *
     * §8.22.9 requires the boundary to be stated honestly rather than
     * implemented optimistically. A value a third party also holds, or one the
     * installation needs to keep working, is reported as a finding with the
     * procedure beside it — not destroyed, and not quietly skipped.
     */
    case OperatorAction = 'operator_action';
}
