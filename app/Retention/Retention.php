<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Retention;

/**
 * The figure in force for a §20.3 retention class, and whether it is the
 * figure the operator asked for.
 *
 * 🛑 The sole reader of `config/retention.php`, which is §8.22.8's "one
 * configuration block". Everything that needs a retention period asks this
 * class, and an architecture test forbids a bare day count anywhere else — the
 * two halves of making §8.22.8's claim structural rather than aspirational.
 *
 * Three behaviours, and the second is the one worth reading:
 *
 * 1. {@see figure()} returns the period in force, **clamped** to §20.3's
 *    bounds.
 * 2. {@see clamped()} says whether the clamp moved it. An operator who sets
 *    `DOCUP_AUDIT_RETENTION_DAYS=30` is not refused and is not silently
 *    obeyed: they get 365 and `doctor` and `retention:report` both say so.
 *    🛑 A clamp nobody can see is worse than either alternative, because the
 *    number the operator believes is in force is the number they will quote in
 *    a privacy notice.
 * 3. {@see rows()} is the whole table, for the report.
 *
 * The clamp generalises the one `AnalyticsRetention` shipped in Phase 31,
 * including its narrowing rule: a value that is not numeric at all is NOT cast,
 * because `(int) 'ninety'` is 0 and a clamp would raise that to the minimum — a
 * one-day retention nobody asked for, destroying an installation's data nightly
 * while every report showed the configured figure as honoured.
 */
final class Retention
{
    /**
     * How many §20.3 classes nothing sweeps.
     *
     * 🛑 A committed ceiling that may shrink and must never grow — the idiom
     * `CommandInventory::ABSENT_CEILING` and §8.19.1's `OWED_CEILING` already
     * use, and for the same reason.
     *
     * The alternative was making `retention:report` exit non-zero whenever any
     * class is unswept, which was the first implementation and was wrong: it
     * is permanently red for two classes that were deliberately deferred, and
     * a report that is always red is a report nobody reads. The ceiling keeps
     * the pressure without the noise — the state is printed every run as a
     * finding, and a THIRD unswept class fails the command.
     *
     * The one today, with the reason beside it in `config/retention.php`:
     *
     * - `manifest_revisions` — the count is not the hard part; a revision
     *   referenced by a live preview or an unpromoted candidate must survive,
     *   and §18.26 has not measured whether twenty is affordable. Pruning on a
     *   guess deletes the manifest a rollback needs.
     *
     * ~~`quarantined_objects` — §15's two-phase collection is Phase 36.~~
     * **CLOSED (Phase 36, 2026-12-08).** §8.8.9's collector now runs inside
     * `docup:purge` and expires quarantined objects on the deadline stored at
     * sweep time, so the ceiling drops from 2 to 1. Amended in place per §1.1:
     * a deferral that was honoured is worth as much on the record as one that
     * failed, because the next reader needs to know the ceiling moved for a
     * reason and not because somebody found it inconvenient.
     */
    public const int UNSWEPT_CEILING = 1;

    /**
     * The owner name that means "not this application".
     *
     * 🛑 §8.22.1's maintenance principal, whose credentials are absent from
     * the application container by design. A class it owns is reported as
     * delegated rather than as unswept: this sweep never deletes those rows.
     * `AuditRetention` retires them from `partitions:maintain`, on the
     * maintenance principal's own connection (Phase 38).
     */
    public const string MAINTENANCE_PRINCIPAL = 'maintenance-principal';

    /**
     * The retention in force, clamped to §20.3's bounds.
     *
     * Null means the class has no finite period: `audit_events` with no
     * maximum is not one of those — it has a configured figure — but a failed
     * build's artifacts are, because they go at the terminal state and there is
     * no window to express.
     *
     * @throws \InvalidArgumentException when the class is absent from the block
     */
    public function figure(RetentionClass $class): ?int
    {
        $follows = $this->follows($class);

        if ($follows instanceof RetentionClass) {
            return $this->figure($follows);
        }

        /*
         * 🛑 An unreadable figure falls to §20.3's DOCUMENTED default, never
         * to the minimum and never through a cast.
         *
         * `(int) 'ninety'` is 0, and 0 clamped to a one-day floor is a
         * one-day retention: an operator who typed a word instead of a number
         * would have had everything older than yesterday destroyed each night
         * by a job whose own report said it was working correctly.
         * `AnalyticsRetention` was fixed for exactly that once (§9.4 puts it at
         * level 9 because of it) and the registry inherits the rule rather
         * than re-learning it: the block stores the operator's value
         * UNCAST and the documented default beside it.
         */
        $configured = $this->configured($class) ?? $this->documented($class);

        if ($configured === null) {
            return null;
        }

        $bounds = $this->bounds($class);

        $value = $configured;

        if ($bounds['min'] !== null) {
            $value = max($bounds['min'], $value);
        }

        if ($bounds['max'] !== null) {
            $value = min($bounds['max'], $value);
        }

        return $value;
    }

    /**
     * Days in force, for a class measured in days.
     *
     * A convenience for the many callers that only ever deal in days, and a
     * guard for the four classes that do not: asking for days where the unit is
     * hours or copies is a programming error, not a value to coerce.
     *
     * @throws \InvalidArgumentException when the class is not measured in days,
     *                                   or has no figure at all
     */
    public function days(RetentionClass $class): int
    {
        if ($class->unit() !== RetentionUnit::Days) {
            throw new \InvalidArgumentException(
                $class->value.' is measured in '.$class->unit()->value.', not days',
            );
        }

        $figure = $this->figure($class);

        if ($figure === null) {
            throw new \InvalidArgumentException($class->value.' has no configured retention');
        }

        return $figure;
    }

    /**
     * The figure as configured, before the clamp, or null if it is not a
     * number at all.
     *
     * 🛑 Narrowed rather than cast; see the class docblock for the defect that
     * rule exists to prevent.
     */
    public function configured(RetentionClass $class): ?int
    {
        $raw = $this->entry($class)[$this->key($class)] ?? null;

        return is_numeric($raw) ? (int) $raw : null;
    }

    /**
     * §20.3's documented default for the class, independent of the
     * environment.
     *
     * 🛑 The fallback {@see figure()} uses when the operator's value cannot be
     * read. It is a separate key rather than the second argument to `env()`
     * because `env('VAR', 90)` returns the string the operator wrote when they
     * wrote one, and the only safe place to find out whether that string is a
     * number is here.
     */
    public function documented(RetentionClass $class): ?int
    {
        $raw = $this->entry($class)['default'] ?? null;

        return is_numeric($raw) ? (int) $raw : null;
    }

    /**
     * Whatever the operator put in the block for this class, unexamined.
     *
     * 🛑 Only null distinguishes "nothing configured" from "configured
     * something unreadable", and {@see clamped()} is the one caller that needs
     * to tell them apart. Everything else wants {@see configured()}, which
     * narrows, or {@see figure()}, which is the number in force.
     */
    private function raw(RetentionClass $class): mixed
    {
        return $this->entry($class)[$this->key($class)] ?? null;
    }

    /**
     * Whether the figure in force differs from the figure configured.
     *
     * An unparseable value reports as clamped, which is the truthful answer:
     * what is in force is not what the operator wrote.
     */
    public function clamped(RetentionClass $class): bool
    {
        if ($this->follows($class) instanceof RetentionClass) {
            return false;
        }

        if ($class->unit() === RetentionUnit::Immediate) {
            return false;
        }

        /*
         * 🛑 An operator who configured NOTHING has not been overruled.
         *
         * The distinction is the whole value of this method. "Clamped" is a
         * finding `doctor` surfaces and `retention:report` prints, and it means
         * one specific thing: the figure in force is not the figure the
         * operator wrote. On a default installation the operator wrote nothing
         * and the documented period applies, which is not a finding — reporting
         * it as one would put a permanent warning on every fresh install and
         * teach whoever reads it to ignore the warning that matters.
         *
         * Writing a value that cannot be read IS a finding, and this is the
         * only place the two cases differ: both give `configured() === null`.
         */
        if ($this->raw($class) === null) {
            return false;
        }

        return $this->configured($class) !== $this->figure($class);
    }

    /**
     * §20.3's bounds for the class. Null means "none".
     *
     * @return array{min: int|null, max: int|null}
     */
    public function bounds(RetentionClass $class): array
    {
        $entry = $this->entry($class);

        $min = $entry['min'] ?? null;
        $max = $entry['max'] ?? null;

        return [
            'min' => is_numeric($min) ? (int) $min : null,
            'max' => is_numeric($max) ? (int) $max : null,
        ];
    }

    /** The one environment variable that governs the class, where there is one. */
    public function variable(RetentionClass $class): ?string
    {
        $variable = $this->entry($class)['variable'] ?? null;

        return is_string($variable) && $variable !== '' ? $variable : null;
    }

    /**
     * The tables the one purge job sweeps for this class.
     *
     * Empty is a real answer and not a gap in this file: application logs are
     * files, quarantined objects are object storage, and a failed build's
     * artifacts are gone before any sweep could find them.
     *
     * @return list<string>
     */
    public function tables(RetentionClass $class): array
    {
        $tables = $this->entry($class)['tables'] ?? [];

        if (! is_array($tables)) {
            return [];
        }

        $names = [];

        foreach ($tables as $table) {
            if (is_string($table) && $table !== '') {
                $names[] = $table;
            }
        }

        return $names;
    }

    /** §20.3's note for the class — the reason, kept beside the number. */
    public function note(RetentionClass $class): string
    {
        $note = $this->entry($class)['note'] ?? '';

        return is_string($note) ? $note : '';
    }

    /**
     * 🛑 Whether §8.22.1's separate maintenance principal owns the sweep.
     *
     * True for the two audit classes, and the reason is a privilege boundary
     * rather than a preference: the application's database user holds INSERT
     * and SELECT on `audit_events` and nothing else, so a purge issued by the
     * application would be refused by the append-only trigger — and a purge
     * job that reported success while the delete was refused would be the
     * worst of the three outcomes.
     *
     * Read from the owner rather than from a flag of its own, so the two
     * cannot disagree: whoever the block names as owner is who sweeps it, and
     * a class that `follows` another is swept by that class's owner.
     */
    public function isDelegated(RetentionClass $class): bool
    {
        return $this->owner($class) === self::MAINTENANCE_PRINCIPAL;
    }

    /**
     * Who sweeps this class, as one name.
     *
     * 🛑 This is the half of §8.22.8's "one purge job" that makes the claim
     * checkable. The clause is about the retention TABLE being swept by one
     * accountable job, not about an installation having one command — and the
     * failure it guards against is two jobs deleting the same rows with two
     * different numbers, which is "mutually inconsistent" in the most
     * expensive way.
     *
     * So every class names exactly one owner, and the names are of three
     * kinds:
     *
     * - a command (`docup:purge`, `docup:analytics-retention`) — a scheduled
     *   job that sweeps it;
     * - a principal or a class (`maintenance-principal`, an inline reaper) —
     *   something other than a scheduled job, named so it is not mistaken for
     *   a gap;
     * - **null** — nothing sweeps it, stated rather than implied, with the
     *   reason in the comment beside it.
     *
     * A null owner is the honest answer for two classes today and it is
     * reported as a finding by `retention:report`, because §20.3 claiming a
     * period that nothing enforces is precisely the quietly-false compliance
     * claim §8.22.8 exists to prevent. A class with no `owner` key at all is a
     * different thing — a programming error — and {@see owner()} cannot tell
     * them apart, so {@see ownerIsDeclared()} is what the test asks.
     */
    public function owner(RetentionClass $class): ?string
    {
        $owner = $this->entry($class)['owner'] ?? null;

        return is_string($owner) && $owner !== '' ? $owner : null;
    }

    /**
     * Whether the class declares an owner at all, null included.
     *
     * 🛑 The distinction {@see owner()} cannot express: "nothing sweeps this,
     * and here is why" is a decision, and "nobody wrote an owner down" is an
     * omission. An architecture test asserts every case declares one, so the
     * omission fails the build and the decision does not.
     */
    public function ownerIsDeclared(RetentionClass $class): bool
    {
        return array_key_exists('owner', $this->entry($class));
    }

    /**
     * The classes that §20.3 gives a period and nothing sweeps.
     *
     * @return list<RetentionClass>
     */
    public function unsweptClasses(): array
    {
        $unswept = [];

        foreach (RetentionClass::cases() as $class) {
            if ($this->owner($class) === null) {
                $unswept[] = $class;
            }
        }

        return $unswept;
    }

    /**
     * The class whose figure this one follows, where it follows one.
     *
     * `audit_anchors` is the only case today: an anchor outlives nothing it
     * anchors, so a separate figure would be a way to end up with anchors
     * shorter than the chain they prove.
     */
    public function follows(RetentionClass $class): ?RetentionClass
    {
        $follows = $this->entry($class)['follows'] ?? null;

        return is_string($follows) ? RetentionClass::tryFrom($follows) : null;
    }

    /**
     * The whole table, in §20.3's order, for `retention:report`.
     *
     * @return list<array{
     *     class: string,
     *     unit: string,
     *     in_force: int|null,
     *     configured: int|null,
     *     clamped: bool,
     *     min: int|null,
     *     max: int|null,
     *     variable: string|null,
     *     tables: list<string>,
     *     disableable: bool,
     *     delegated: bool,
     *     follows: string|null,
     *     owner: string|null,
     *     note: string,
     *     describes: string,
     * }>
     */
    public function rows(): array
    {
        $rows = [];

        foreach (RetentionClass::cases() as $class) {
            $bounds = $this->bounds($class);
            $follows = $this->follows($class);

            $rows[] = [
                'class' => $class->value,
                'unit' => $class->unit()->value,
                'in_force' => $this->figure($class),
                'configured' => $this->configured($class),
                'clamped' => $this->clamped($class),
                'min' => $bounds['min'],
                'max' => $bounds['max'],
                'variable' => $this->variable($class),
                'tables' => $this->tables($class),
                'disableable' => $class->isOperatorDisableable(),
                'delegated' => $this->isDelegated($class),
                'follows' => $follows instanceof RetentionClass ? $follows->value : null,
                'owner' => $this->owner($class),
                'note' => $this->note($class),
                'describes' => $class->unit()->describe($this->figure($class)),
            ];
        }

        return $rows;
    }

    /**
     * Every class whose configured figure the bounds had to move.
     *
     * @return list<RetentionClass>
     */
    public function clampedClasses(): array
    {
        $clamped = [];

        foreach (RetentionClass::cases() as $class) {
            if ($this->clamped($class)) {
                $clamped[] = $class;
            }
        }

        return $clamped;
    }

    /** Which configuration key holds the figure, by unit. */
    private function key(RetentionClass $class): string
    {
        return match ($class->unit()) {
            RetentionUnit::Days => 'days',
            RetentionUnit::Hours => 'hours',
            RetentionUnit::Copies => 'copies',
            RetentionUnit::Revisions => 'revisions',
            RetentionUnit::Immediate => 'immediate',
        };
    }

    /**
     * The class's entry in the one block.
     *
     * 🛑 A missing entry throws rather than defaulting. A default here would be
     * a retention period nobody wrote down, which is the exact failure §8.22.8
     * names — and it would be invisible, because the report would show the
     * invented figure as though the block held it.
     *
     * @return array<string, mixed>
     *
     * @throws \InvalidArgumentException
     */
    private function entry(RetentionClass $class): array
    {
        $entry = config('retention.classes.'.$class->value);

        if (! is_array($entry)) {
            throw new \InvalidArgumentException(
                'retention class '.$class->value.' is absent from config/retention.php (§8.22.8)',
            );
        }

        /** @var array<string, mixed> $entry */
        return $entry;
    }
}
