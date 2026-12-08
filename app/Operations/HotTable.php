<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Operations;

/**
 * §10.9's hot tables, "named so no migration touches them carelessly".
 *
 * 🛑 This enum is that naming. §10.9 lists six tables in prose; a list in prose
 * is checked by whoever remembers to check it, which on the release where it
 * matters is nobody. {@see UpgradePlan} reads this to decide whether a pending
 * statement is the kind that takes a lock on a table with millions of rows, and
 * `UpgradePlanTest` asserts the six cases here are exactly the six §10.9 names.
 *
 * "Hot" is not the same as "large". It means a table that is written on the
 * serving or build path, so a lock on it stalls requests rather than merely
 * taking a long time. `OPTIMIZE TABLE` on `search_documents` is slow *and*
 * blocking, which is why §10.9 puts it in the maintenance window; an
 * `ALGORITHM=INSTANT` column add on the same table is neither.
 */
enum HotTable: string
{
    /** Written on every authorisation decision — the hottest table in the schema. */
    case AccessDecisions = 'access_decisions';

    /** Written in the same transaction as every state change (§8.22.4). */
    case AuditEvents = 'audit_events';

    /**
     * Written on every publish and read on every search.
     *
     * 🛑 Unpartitionable (ADR 0004), which is why §10.9 singles it out for a
     * scheduled `OPTIMIZE TABLE`: batched deletes plateau at roughly +28%
     * instead of reclaiming, and the rebuild that does reclaim takes a lock.
     */
    case SearchDocuments = 'search_documents';

    /** Written by the reader beacon, so its write rate follows traffic. */
    case PageViews = 'page_views';

    /** Written throughout every build and read by the dashboard. */
    case Builds = 'builds';

    /** One row per step of every build, so the highest row count per build. */
    case BuildSteps = 'build_steps';

    /** The table name, which is this case's value. */
    public function table(): string
    {
        return $this->value;
    }

    /**
     * Is this table RANGE-partitioned?
     *
     * 🛑 Partitioned tables carry no foreign keys, which §10.9 answers with
     * "application-level integrity checks". It matters to an upgrade because
     * DDL on a partitioned table is rewritten per partition: a statement that
     * would be instant elsewhere is not necessarily instant here.
     */
    public function partitioned(): bool
    {
        return match ($this) {
            self::AccessDecisions, self::AuditEvents => true,
            default => false,
        };
    }

    /** Why a lock on this table is felt, in one operator-facing sentence. */
    public function why(): string
    {
        return match ($this) {
            self::AccessDecisions => 'written on every authorisation decision; a lock here stalls every request',
            self::AuditEvents => 'written in the same transaction as every state change, so a lock here blocks writes outright',
            self::SearchDocuments => 'unpartitionable (ADR 0004) and rebuilt to reclaim space, so DDL on it is slow and blocking',
            self::PageViews => 'written by the reader beacon, so its write rate follows documentation traffic',
            self::Builds => 'written throughout every build and read by the dashboard',
            self::BuildSteps => 'one row per build step, so the highest row count per build in the schema',
        };
    }

    /** The hot table of this name, or null when the name is not one. */
    public static function holding(string $table): ?self
    {
        return self::tryFrom(strtolower(trim($table, '`"[] ')));
    }

    /** @return list<string> every hot table name */
    public static function tables(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }
}
