<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Operations;

/**
 * One pending SQL statement, classified against §10.9's expand/contract rule.
 *
 * 🛑 **The input is the SQL a migration would run, never the migration's own
 * source.** `migrate --pretend` is the framework's answer to "what would this
 * do", and reading its statements means the rule is applied to what MySQL
 * receives rather than to what a Blueprint call looks like. The difference is
 * not academic: `down()` in this codebase is full of `dropIfExists`, and a
 * source-level scan would read 49 of 53 migrations as destructive when not one
 * of them removes anything on the way up.
 *
 * The classifier knows Laravel's MySQL grammar because that is what emits these
 * statements. Two outputs of it are easy to get wrong and are called out where
 * they are matched: `dropColumn` emits `drop `col`` with no `column` keyword, and
 * `renameColumn` emits `change `old` `new`` — so `change` is a removal while
 * `modify`, which looks more alarming, is not.
 */
final readonly class SchemaChange
{
    /**
     * @param  string  $migration  the migration file this statement comes from
     * @param  string  $sql  the statement, as it would be sent
     * @param  list<string>  $removes  what it removes, as `table.name` or `table`
     * @param  bool  $instant  whether it asks for `ALGORITHM=INSTANT` (§10.9 prefers it)
     */
    public function __construct(
        public string $migration,
        public string $sql,
        public SchemaChangeKind $kind,
        public ?string $table,
        public array $removes,
        public bool $instant,
        public ?HotTable $hot,
    ) {}

    /**
     * Classify one statement.
     *
     * Order matters: the first rule that matches wins, and the rules are
     * arranged so that the narrow removal cases are tested before the broad
     * `alter table` ones that would otherwise swallow them.
     */
    public static function classify(string $migration, string $sql): self
    {
        $normalised = self::normalise($sql);
        $table = self::tableOf($normalised);
        $instant = str_contains($normalised, 'algorithm=instant');

        [$kind, $removes] = self::kindOf($normalised, $table);

        return new self(
            migration: $migration,
            sql: trim($sql),
            kind: $kind,
            table: $table,
            removes: $removes,
            instant: $instant,
            hot: $table === null ? null : HotTable::holding($table),
        );
    }

    /** Is this change governed by the expand/contract rule? */
    public function governed(): bool
    {
        return $this->kind->governed();
    }

    /**
     * Could this hold a lock long enough to be felt?
     *
     * 🛑 `ALGORITHM=INSTANT` clears it, which is the whole reason §10.9 says to
     * prefer that algorithm. An instant column add on a partitioned table with
     * fifty million rows returns in milliseconds; the same statement without
     * it rebuilds every partition.
     */
    public function mayBlockHotTable(): bool
    {
        // An INSERT locks only the rows it adds; an UPDATE or a DELETE every row it touches (RM-804, B32-4).
        if ($this->kind === SchemaChangeKind::Data) {
            return $this->hot !== null && preg_match('/^\s*(?:update|delete)\b/i', $this->sql) === 1;
        }

        return $this->hot !== null && $this->kind->mayBlock() && ! $this->instant;
    }

    /** Lower-cased, whitespace-collapsed, with the trailing semicolon gone. */
    private static function normalise(string $sql): string
    {
        return trim((string) preg_replace('/\s+/', ' ', strtolower(trim($sql))), "; \t\n\r");
    }

    /** The table a statement acts on, or null when it names none. */
    private static function tableOf(string $normalised): ?string
    {
        foreach ([
            '/^alter table\s+([`"\[]?[\w.]+[`"\]]?)/',
            '/^create (?:temporary )?table (?:if not exists )?([`"\[]?[\w.]+[`"\]]?)/',
            '/^drop table (?:if exists )?([`"\[]?[\w.]+[`"\]]?)/',
            '/^rename table\s+([`"\[]?[\w.]+[`"\]]?)/',
            '/^truncate (?:table )?([`"\[]?[\w.]+[`"\]]?)/',
            '/^(?:insert into|update|delete from)\s+([`"\[]?[\w.]+[`"\]]?)/',
            '/^optimize table\s+([`"\[]?[\w.]+[`"\]]?)/',
            // The table a `create index` names, so one on a hot table is judged as such (RM-804, B32-4).
            '/^create (?:unique |fulltext |spatial )?index\s+\S+\s+on\s+([`"\[]?[\w.]+[`"\]]?)/',
        ] as $pattern) {
            if (preg_match($pattern, $normalised, $found) === 1) {
                return self::bare($found[1]);
            }
        }

        return null;
    }

    /**
     * @return array{SchemaChangeKind, list<string>}
     */
    private static function kindOf(string $normalised, ?string $table): array
    {
        if (preg_match('/^create (?:temporary )?table/', $normalised) === 1) {
            return [SchemaChangeKind::Create, []];
        }

        // A full-text or spatial index takes no concurrent writes while it builds (RM-804, B32-4).
        if (preg_match('/^create (?:fulltext |spatial )index/', $normalised) === 1) {
            return [SchemaChangeKind::Rewrite, []];
        }

        if (preg_match('/^create (?:unique )?index/', $normalised) === 1) {
            return [SchemaChangeKind::Expand, []];
        }

        /*
         * 🛑 `drop table` and `truncate` remove the whole table's data, and
         * `rename table` removes the name a previous release reads. All three
         * are contractions whatever else the release contains.
         */
        if (preg_match('/^drop table (?:if exists )?(.+)$/', $normalised, $found) === 1) {
            $names = array_map(self::bare(...), explode(',', $found[1]));

            return [SchemaChangeKind::Contract, array_values(array_filter($names))];
        }

        if (preg_match('/^truncate/', $normalised) === 1) {
            return [SchemaChangeKind::Contract, $table === null ? [] : [$table]];
        }

        if (preg_match('/^rename table\s+([`"\[]?[\w.]+[`"\]]?)\s+to/', $normalised, $found) === 1) {
            return [SchemaChangeKind::Contract, [self::bare($found[1])]];
        }

        if (preg_match('/^(?:insert into|update|delete from|replace into)/', $normalised) === 1) {
            return [SchemaChangeKind::Data, []];
        }

        /*
         * 🛑 Reads, which migrations do to decide what to do. Classified
         * rather than left Unknown because these verbs provably change nothing,
         * and leaving them unknown would make every precondition check in the
         * project read as a contraction.
         */
        if (preg_match('/^(?:select|show|describe|desc|explain)( |$)/', $normalised) === 1) {
            return [SchemaChangeKind::Read, []];
        }

        if (preg_match('/^optimize table/', $normalised) === 1) {
            return [SchemaChangeKind::Rewrite, []];
        }

        if (preg_match('/^alter table\s+[`"\[]?[\w.]+[`"\]]?\s+(.+)$/', $normalised, $found) === 1) {
            return self::alterClauses($found[1], $table ?? '');
        }

        return [SchemaChangeKind::Unknown, []];
    }

    /**
     * Classify the clause list of an `ALTER TABLE`.
     *
     * A single statement can carry several clauses, and the strictest one
     * decides: `alter table t drop `a`, add `b` int` is a contraction that also
     * happens to expand.
     *
     * @return array{SchemaChangeKind, list<string>}
     */
    private static function alterClauses(string $clauses, string $table): array
    {
        $kind = null;
        $removes = [];

        foreach (self::split($clauses) as $clause) {
            [$clauseKind, $clauseRemoves] = self::alterClause($clause, $table);

            $removes = [...$removes, ...$clauseRemoves];
            $kind = self::strictest($kind, $clauseKind);
        }

        return [$kind ?? SchemaChangeKind::Unknown, $removes];
    }

    /**
     * @return array{SchemaChangeKind, list<string>}
     */
    private static function alterClause(string $clause, string $table): array
    {
        $clause = trim($clause);

        /* Algorithm and lock hints are not changes; they qualify one. */
        if (preg_match('/^(?:algorithm|lock)\s*=/', $clause) === 1) {
            return [SchemaChangeKind::Expand, []];
        }

        /*
         * 🛑 Index, key and constraint removals keep every column, so a previous
         * release still reads its data. They can rebuild the table, which is
         * why they are a rewrite and not an expansion.
         */
        if (preg_match('/^drop\s+(?:index|key|foreign key|primary key|constraint|check)\b/', $clause) === 1) {
            return [SchemaChangeKind::Rewrite, []];
        }

        /* Dropping a partition drops its rows. */
        if (preg_match('/^drop\s+partition\s+(.+)$/', $clause, $found) === 1) {
            return [SchemaChangeKind::Contract, [$table.' partition '.self::bare($found[1])]];
        }

        /*
         * 🛑 A column drop, which Laravel emits WITHOUT the `column` keyword:
         * `alter table `t` drop `c``. Matching only `drop column` would miss every
         * `dropColumn()` in the codebase, which is the one thing this rule
         * exists to catch.
         */
        if (preg_match('/^drop\s+(?:column\s+)?([`"\[]?[\w]+[`"\]]?)$/', $clause, $found) === 1) {
            return [SchemaChangeKind::Contract, [$table.'.'.self::bare($found[1])]];
        }

        /*
         * 🛑 `rename column `old` to `new``, which is what `renameColumn()`
         * emits on MySQL 8.0.3 and later, this project's MySQL. Only the older
         * `change` form below was matched, so a rename was an unrecognised
         * statement and no ledger entry was asked for (RM-804, B32-3).
         */
        if (preg_match('/^rename\s+column\s+([`"\[]?[\w]+[`"\]]?)\s+to\s+([`"\[]?[\w]+[`"\]]?)$/', $clause, $found) === 1) {
            return [SchemaChangeKind::Contract, [$table.'.'.self::bare($found[1])]];
        }

        /*
         * 🛑 `change `old` `new` ...` is `renameColumn()` on MySQL before 8.0.3, so the old name goes away:
         * a contraction. `modify `col` ...` keeps the name and is a rewrite. The
         * dangerous-looking keyword is the safe one.
         */
        if (preg_match('/^change\s+(?:column\s+)?([`"\[]?[\w]+[`"\]]?)\s+([`"\[]?[\w]+[`"\]]?)\b/', $clause, $found) === 1) {
            $from = self::bare($found[1]);
            $to = self::bare($found[2]);

            return $from === $to
                ? [SchemaChangeKind::Rewrite, []]
                : [SchemaChangeKind::Contract, [$table.'.'.$from]];
        }

        if (preg_match('/^(?:modify|alter)\s+(?:column\s+)?/', $clause) === 1) {
            return [SchemaChangeKind::Rewrite, []];
        }

        /* `alter table t rename to u` removes the name `t`. */
        if (preg_match('/^rename\s+(?:to|as)\s+/', $clause) === 1) {
            return [SchemaChangeKind::Contract, [$table]];
        }

        if (preg_match('/^rename\s+(?:index|key)\s+/', $clause) === 1) {
            return [SchemaChangeKind::Rewrite, []];
        }

        /*
         * 🛑 Additions that copy or lock the table: a foreign key (a copy with
         * the checks on), a full-text or spatial index (no concurrent
         * writes), and a stored generated column (a copy). Expansions to the
         * ledger, but each can stall a hot table, and they were silent
         * (RM-804, B32-4).
         */
        if (preg_match('/^add\b.*\b(?:foreign\s+key|fulltext|spatial)\b/', $clause) === 1
            || preg_match('/^add\b.*\bstored\b/', $clause) === 1) {
            return [SchemaChangeKind::Rewrite, []];
        }

        if (preg_match('/^add\b/', $clause) === 1) {
            return [SchemaChangeKind::Expand, []];
        }

        if (preg_match('/^(?:auto_increment|comment)\s*=/', $clause) === 1) {
            return [SchemaChangeKind::Rewrite, []];
        }

        if (preg_match('/^(?:add|reorganize|coalesce)\s+partition\b/', $clause) === 1) {
            return [SchemaChangeKind::Expand, []];
        }

        return [SchemaChangeKind::Unknown, []];
    }

    /**
     * The stricter of two kinds, so one risky clause decides the statement.
     *
     * Unknown outranks Contract: a statement nobody has classified is the one
     * to look at hardest.
     */
    private static function strictest(?SchemaChangeKind $held, SchemaChangeKind $next): SchemaChangeKind
    {
        $rank = [
            SchemaChangeKind::Read->value => 0,
            SchemaChangeKind::Create->value => 0,
            SchemaChangeKind::Data->value => 1,
            SchemaChangeKind::Expand->value => 2,
            SchemaChangeKind::Rewrite->value => 3,
            SchemaChangeKind::Contract->value => 4,
            SchemaChangeKind::Unknown->value => 5,
        ];

        if ($held === null) {
            return $next;
        }

        return $rank[$next->value] > $rank[$held->value] ? $next : $held;
    }

    /**
     * Split a clause list on top-level commas.
     *
     * A naive `explode(',')` cuts `enum('a','b')` and every `decimal(8,2)` in
     * half, and a half-clause classifies as Unknown, which would make the
     * strictest-wins rule above fire on perfectly ordinary column types.
     *
     * @return list<string>
     */
    private static function split(string $clauses): array
    {
        $parts = [];
        $held = '';
        $depth = 0;
        $quote = null;

        foreach (str_split($clauses) as $character) {
            if ($quote !== null) {
                $held .= $character;
                if ($character === $quote) {
                    $quote = null;
                }

                continue;
            }

            match (true) {
                in_array($character, ["'", '"', '`'], true) => $quote = $character,
                $character === '(' => $depth++,
                $character === ')' => $depth--,
                default => null,
            };

            if ($character === ',' && $depth === 0) {
                $parts[] = $held;
                $held = '';

                continue;
            }

            $held .= $character;
        }

        if (trim($held) !== '') {
            $parts[] = $held;
        }

        return array_values(array_filter(array_map('trim', $parts), static fn (string $part): bool => $part !== ''));
    }

    /** Strip identifier quoting and any schema prefix. */
    private static function bare(string $identifier): string
    {
        $bare = trim(trim($identifier), " `\"[]'");

        $dot = strrpos($bare, '.');

        return $dot === false ? $bare : substr($bare, $dot + 1);
    }
}
