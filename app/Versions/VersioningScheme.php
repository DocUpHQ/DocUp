<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Versions;

use App\Models\DomainMount;
use App\Models\Project;
use App\Serving\SnapshotMount;

/**
 * §8.6.9's three URL versioning schemes, as one declaration.
 *
 * > "The system MUST support three URL versioning schemes: `lang_and_version`
 * > (`/{lang}/{version}/{file}`), `multi_version` (`/{version}/{file}`) and
 * > `single_version` (`/{file}`)."
 *
 * 🛑 **In `App\Versions` although the column is on `projects`.** The scheme is
 * stored as `projects.versioning_scheme` because it is one answer per project,
 * but what it decides is how many **version** segments §7.3's grammar consumes,
 * and §8.6.9 — the requirement — is in the versions section. Filing it under
 * the table it happens to be stored in would separate it from the thing it is
 * about; `PresetsTest` already carries the argument for this namespace.
 *
 * ## 🛑 Why this enum exists, and what it does NOT do
 *
 * Six files in `app/` compare the scheme as a **raw string literal** —
 * `Resolver`, `PreviewHosts`, `CrossReferenceController`, `DocumentController`
 * and two flyouts — reading it out of the routing snapshot, where it is a
 * `string` by the time they see it. The write path needs a typed way to *set* the
 * column, because `docup:import:rtd` maps Read the Docs' three versioning
 * schemes onto these three.
 *
 * Adding an enum that only the write path uses would create a second
 * representation of one fact, which is the exact shape this build keeps
 * finding defects in. Rewriting the six readers to take an enum would change
 * `SnapshotProject`'s accessor on the hot path, in a level-9 namespace, for a
 * change that is about importing.
 *
 * So this enum is the **declaration**, and
 * `ArchitectureTest::test_every_versioning_scheme_literal_is_a_declared_one`
 * is the second reader of it: every scheme-shaped string literal anywhere in
 * `app/` must be one of these three values. A comparison against
 * `'single-version'` or `'multi_versions'` never matches and never errors —
 * it just quietly routes every request down the wrong branch — and a typo is
 * the whole failure mode a string comparison has. The test catches it
 * mechanically without touching the readers.
 */
enum VersioningScheme: string
{
    /** `/{lang}/{version}/{file}` — the default, and the only one with translations. */
    case LangAndVersion = 'lang_and_version';

    /** `/{version}/{file}` — versions, one language, no language segment. */
    case MultiVersion = 'multi_version';

    /** `/{file}` — one version served at the mount root. */
    case SingleVersion = 'single_version';

    /**
     * The scheme a stored string names, falling back to the column's default.
     *
     * 🛑 The fallback is `lang_and_version` because that is the migration's
     * default and therefore what an unset column means. A null or unknown
     * value here is a row written before this enum existed or by a hand-edited
     * database, and resolving it to the two-segment grammar is the reading that
     * matches what the resolver already does with the same row.
     */
    public static function of(?string $value): self
    {
        return self::tryFrom((string) $value) ?? self::LangAndVersion;
    }

    /**
     * The scheme in force where a project is mounted: the mount's override,
     * which wins, or the project's own (§10.5).
     *
     * {@see SnapshotMount::versioningScheme()} is the same answer
     * for a reader's request, which has a snapshot and no rows.
     *
     * @param  DomainMount|null  $mount  null for a project that is mounted nowhere
     */
    public static function inForce(?Project $project, ?DomainMount $mount): self
    {
        $override = $mount?->getAttribute('versioning_scheme_override');
        $scheme = is_string($override) && $override !== '' ? $override : $project?->getAttribute('versioning_scheme');

        return self::of(is_string($scheme) ? $scheme : null);
    }

    /**
     * Every declared value, for the architecture test and for validation.
     *
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }

    /**
     * How many segments of §7.3's grammar this scheme consumes.
     *
     * Written as an exhaustive `match` rather than a lookup, so adding a
     * fourth scheme is a compile-time error here instead of a silent zero.
     */
    public function pathSegments(): int
    {
        return match ($this) {
            self::LangAndVersion => 2,
            self::MultiVersion => 1,
            self::SingleVersion => 0,
        };
    }
}
