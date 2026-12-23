<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Versions;

/**
 * Every way a version operation can be refused, as a stable identifier.
 *
 * The same shape as `ConfigRejection` and for the same reasons: the set is
 * enumerable so a completeness test can assert each one has a sentence, and
 * the identifier is a contract an operator's tooling can match on where the
 * message is prose that gets reworded.
 */
enum VersionRejection: string
{
    /**
     * 🛑 §8.6.6's slug function, applied to an operator's input and REFUSED
     * rather than applied silently.
     *
     * An operator who typed `Release 2.0` and got `release-2.0` without
     * being told has a slug they did not choose in URLs they will quote;
     * one who is told can decide. The automatic path derives its own slug
     * and never reaches this.
     */
    case SlugNotNormalised = 'slug_not_normalised';

    /** 🛑 §8.6.6: a slug may not be a reserved segment or a language code. */
    case SlugReserved = 'slug_reserved';

    /** `project_versions_slug_unique` would refuse it; this says so first. */
    case SlugTaken = 'slug_taken';

    /**
     * 🛑 §12.3 (RM-432): an access rule names versions by slug, so taking a
     * slug a rule already names is taking its access. That is for somebody who
     * may change who can read, which is a separate permission.
     */
    case SlugNamedByRule = 'slug_named_by_rule';

    /**
     * 🛑 §8.6.12: two versions of one project in one language cannot be
     * translations of each other — that is what a *version* is. Allowing
     * it would make the language switcher ambiguous.
     */
    case DuplicateLanguageInGroup = 'duplicate_language_in_group';

    /**
     * 🛑 §8.20.1: a `preview` version is created by the pull-request machinery
     * and by nothing else.
     *
     * The column carries `preview`, and §8.19.1's version
     * endpoint could ask for one by name. A
     * hand-created preview version would be an *ephemeral* row nothing is going
     * to tear down — `PreviewVersions` expires previews when the pull request
     * closes (§8.20.4) and it works from `version_previews`, which this path
     * would not write. So the row would live for ever, be omitted from every
     * non-preview host by `RoutingSnapshotLoader`, and serve nowhere: a version
     * that exists, cannot be reached, and cannot be cleaned up.
     */
    case KindNotCreatable = 'kind_not_creatable';

    /**
     * 🛑 §8.6.14's pointer names a version **of this project**.
     *
     * Checked because `DefaultVersionPointer::set()` takes both and nothing
     * in the types relates them: a caller holding the right version of the
     * wrong project writes a `default_version_id` the routing snapshot will
     * never find, and §8.9.7's empty-path redirect then 404s with the column
     * populated — a fault that looks like a resolver bug.
     */
    case NotInProject = 'not_in_project';

    /**
     * 🛑 §8.6.14's pointer may only name an **active** version.
     *
     * Not a style rule: `DefaultVersionPointer::currentTarget()` treats an
     * inactive target as dead, so the next `reconcile()` moves the pointer
     * off it. Accepting the write would make the operator's setting disappear
     * at an unrelated moment later.
     */
    case DefaultMustBeActive = 'default_must_be_active';

    /**
     * 🛑 §8.8.10's versions-per-project quota is full.
     *
     * A refusal of its own rather than `contract.quota_exceeded`, which is
     * the ingest's code and fails a build: nothing is being ingested when a
     * version is created by hand, and the caller's remedy is to retire a
     * version, not to shrink an archive.
     */
    case QuotaExceeded = 'quota_exceeded';

    /** `version.<reason>`, as §8.5.15 spells an identifier. */
    public function identifier(): string
    {
        return 'version.'.$this->value;
    }

    /** @return list<string> */
    public static function identifiers(): array
    {
        return array_map(static fn (self $case): string => $case->identifier(), self::cases());
    }
}
