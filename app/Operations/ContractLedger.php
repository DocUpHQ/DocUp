<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Operations;

/**
 * §10.9's expand/contract rule, as a declaration a release can be checked against.
 *
 * The rule is "no destructive migration in the same release as the code that
 * stops using the column". 🛑 **The reason is rollback.** Migrations here are
 * forward-only (§15.3), so an operator who needs to undo an upgrade does it by
 * re-pulling the previous image — and that image's code runs against the new
 * schema. If the release that stopped reading a column also dropped it, the
 * previous image crashes on boot and the only way back is §15.2's restore,
 * which costs every write since the backup. Expand/contract makes the rollback
 * path keep working for two minors, which is §8.1.11's deprecation window
 * applied to the schema instead of to the public contracts.
 *
 * 🛑 **An entry is a statement about code, which is why it cannot be inferred.**
 * Nothing in a migration says when the application stopped reading a column;
 * only the person removing it knows, and they know it at the moment they are
 * least inclined to write it down. So the entry is required before the
 * contraction may ship, and `UpgradePlanTest` fails the build without it.
 *
 * The ledger is deliberately EMPTY at 1.0. Nothing has been removed yet, because
 * nothing has shipped yet, and that is exactly when this is cheap to put in
 * place: the first destructive migration in the project's life meets a rule
 * that already exists rather than one invented to excuse it.
 */
final class ContractLedger
{
    /**
     * 🛑 How many minors a column must stay after the code stops reading it.
     *
     * §8.1.11's two-minor deprecation policy, applied to the schema. Equal to
     * {@see ReleaseLine::MAXIMUM_MINOR_SKIP} and asserted equal: the longest
     * jump an operator may take must not be able to cross a whole cycle.
     */
    public const int DEPRECATION_MINORS = 2;

    /**
     * Every removal this project has declared.
     *
     * Keyed by what is removed: `table.column`, or `table` for a whole table.
     *
     * - `deprecated_in` — the release whose code stopped reading it.
     * - `removed_in` — the release whose migration drops it. At least
     *   {@see DEPRECATION_MINORS} minors after `deprecated_in`.
     * - `why` — for whoever reads this in two years wondering what it protected.
     *
     * @var array<string, array{deprecated_in: string, removed_in: string, why: string}>
     */
    public const array ENTRIES = [];

    /**
     * The entry for a removal target, or null when none is declared.
     *
     * Read through a typed local because {@see ENTRIES} is deliberately empty
     * at 1.0, and static analysis narrows an empty `const array` to `array{}` -
     * which would make every lookup here provably null and the whole rule
     * provably dead. The declaration is the committed thing; this is how it is
     * read until the first removal fills it in.
     *
     * @return array{deprecated_in: string, removed_in: string, why: string}|null
     */
    public static function entry(string $target): ?array
    {
        /** @var array<string, array{deprecated_in: string, removed_in: string, why: string}> $entries */
        $entries = self::ENTRIES;

        return $entries[strtolower($target)] ?? null;
    }

    /**
     * Why this release may not remove `$target`, or null when it may.
     *
     * Returns the sentence rather than a boolean for the same reason
     * {@see ReleaseLine::refusalFrom()} does: every refusal is a thing somebody
     * has to fix, and the fix depends on which of the three it is.
     */
    public static function refusalFor(string $target, ReleaseLine $release): ?string
    {
        return self::assess($target, self::entry($target), $release);
    }

    /**
     * The rule itself, over an entry supplied rather than looked up.
     *
     * Separate from {@see refusalFor()} so the window rule can be exercised
     * against entries that do not exist. {@see ENTRIES} is a `const` on purpose
     * - a committed declaration that a test could reach in and change is not a
     * declaration - and a rule that can only be tested through real entries is
     * a rule that goes untested until the first removal, which is the release
     * where being wrong costs the most.
     *
     * @param  array{deprecated_in: string, removed_in: string, why: string}|null  $entry
     */
    public static function assess(string $target, ?array $entry, ReleaseLine $release): ?string
    {
        if ($entry === null) {
            return $target.' is removed by this release but is not declared in '
                .self::class.'::ENTRIES. '
                .'§10.9 forbids removing it in the same release whose code stopped using it: '
                .'declare the release that stopped, and remove it '.self::DEPRECATION_MINORS
                .' minors later.';
        }

        $deprecated = ReleaseLine::tryParse($entry['deprecated_in']);
        $removed = ReleaseLine::tryParse($entry['removed_in']);

        if ($deprecated === null || $removed === null) {
            return $target.' has a ledger entry whose versions are not semver triples.';
        }

        if (! $removed->equals($release)) {
            return $target.' is declared as removed in '.$removed.' but this release is '.$release.'.';
        }

        if (! $removed->sameMajor($deprecated)) {
            return null;
        }

        $window = $removed->minorsAfter($deprecated);

        if ($window < self::DEPRECATION_MINORS) {
            return $target.' was deprecated in '.$deprecated.' and is removed in '.$removed
                .', a window of '.$window.' minor'.($window === 1 ? '' : 's').'. '
                .'§10.9 requires at least '.self::DEPRECATION_MINORS
                .', so re-pulling the previous image still works.';
        }

        return null;
    }

    /**
     * Problems with the ledger itself, independent of any upgrade.
     *
     * Run by `UpgradePlanTest` so a malformed entry fails the build at the
     * commit that writes it, rather than on the release that acts on it.
     *
     * @return list<string>
     */
    public static function audit(): array
    {
        $problems = [];

        /** @var array<string, array{deprecated_in: string, removed_in: string, why: string}> $entries */
        $entries = self::ENTRIES;

        foreach ($entries as $target => $entry) {
            if ($target !== strtolower($target)) {
                $problems[] = $target.': keys are lower-cased, because lookups are';
            }

            $deprecated = ReleaseLine::tryParse($entry['deprecated_in']);
            $removed = ReleaseLine::tryParse($entry['removed_in']);

            if ($deprecated === null) {
                $problems[] = $target.': deprecated_in is not a semver triple';
            }

            if ($removed === null) {
                $problems[] = $target.': removed_in is not a semver triple';
            }

            if (trim($entry['why']) === '') {
                $problems[] = $target.': why is empty, and an undeclared reason gets deleted by whoever reads it next';
            }

            if ($deprecated === null || $removed === null) {
                continue;
            }

            if (! $removed->isAfter($deprecated)) {
                $problems[] = $target.': removed_in ('.$removed.') is not after deprecated_in ('.$deprecated.')';

                continue;
            }

            if ($removed->sameMajor($deprecated) && $removed->minorsAfter($deprecated) < self::DEPRECATION_MINORS) {
                $problems[] = $target.': the window between '.$deprecated.' and '.$removed.' is shorter than '
                    .self::DEPRECATION_MINORS.' minors';
            }
        }

        return $problems;
    }
}
