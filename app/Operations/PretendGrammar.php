<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Operations;

use Illuminate\Database\Query\Grammars\MySqlGrammar;

/**
 * A query grammar that does not inline bindings, so a pretend run survives
 * this schema.
 *
 * 🛑 **`migrate --pretend` does not work on DocUp, and this is why.** When a
 * connection is pretending, `Connection::logQuery()` rewrites the statement
 * with its bindings substituted in, purely so the output is readable. The
 * substitution escapes every binding, and `Connection::escape()` refuses a
 * string that is not valid UTF-8:
 *
 * > Strings with invalid UTF-8 byte sequences cannot be escaped.
 *
 * Every primary key in this schema is a `BINARY(16)` UUIDv7 held as raw bytes
 * (ADR 0006), so the first migration that inserts a row — which is every
 * migration calling `DataClassification::annotate()`, and that is nearly all of
 * them — throws. Demonstrated in Phase 36 against the real framework:
 * `php artisan migrate --pretend` aborts on `classify_phase_01_columns`.
 *
 * So §10.9's "`migrate --pretend` plus a pre-upgrade size estimator" cannot be
 * taken literally on this project, and `CommandInventory` recorded a mechanism
 * that does not run. Overriding the substitution is the narrowest possible fix:
 * the statements are still the framework's own, collected through the
 * framework's own `pretend()`, and the only thing declined is a cosmetic
 * rewrite of output nothing reads. {@see UpgradePlan} classifies the SQL by
 * shape and never looks at a binding's value.
 *
 * 🛑 It is MySQL-specific because the schema is (§11.1 pins MySQL 8.4), and
 * {@see UpgradePlan} installs it only when the connection's grammar is already
 * a MySQL one, so a different driver degrades to the framework's behaviour
 * rather than to a wrong one.
 */
final class PretendGrammar extends MySqlGrammar
{
    /**
     * Return the statement unchanged.
     *
     * @param  string  $sql
     * @param  array<array-key, mixed>  $bindings
     */
    public function substituteBindingsIntoRawSql($sql, $bindings): string
    {
        return $sql;
    }
}
