<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Portability;

/**
 * Every way an import or an export can be refused, as a stable identifier.
 *
 * The same shape as `CollectionRejection` and for the same reasons: the set is
 * enumerable so a completeness test can assert each one has a sentence, and
 * the identifier is a contract an operator's migration script can match on
 * where the message is prose that gets reworded (§8.1.11).
 *
 * 🛑 A migration is the one operation an operator runs **once**, against data
 * they do not control, with a deadline. "It failed" is not a usable answer;
 * "it failed on this identifier, for this project" is.
 */
enum PortabilityRejection: string
{
    /**
     * 🛑 The source answered, and not with what this importer reads.
     *
     * Separate from a transport failure on purpose: a 200 carrying a body
     * with no `slug` means Read the Docs changed its API or the operator
     * pointed this at something else, and both need a human. A transport
     * failure means try again.
     */
    case SourceMalformed = 'source_malformed';

    /** The source could not be reached, or answered with an error. */
    case SourceUnreachable = 'source_unreachable';

    /**
     * The source answered, and will not show this to whoever is asking.
     *
     * Apart from {@see self::SourceUnreachable}, because trying again changes
     * nothing: it takes a token, or a different one.
     */
    case SourceDenied = 'source_denied';

    /**
     * 🛑 A slug from the source would not be safe as a path segment.
     *
     * Checked because a captured archive is addressed by slug on disk and
     * because a project slug becomes part of a URL. The source is somebody
     * else's API and a 200 is not a promise about shape, so `../../etc` is a
     * value this code has to be able to receive.
     */
    case SlugUnsafe = 'slug_unsafe';

    /** The capture directory does not hold what the importer was asked to read. */
    case CaptureIncomplete = 'capture_incomplete';

    /**
     * 🛑 The bundle is not one this version can read.
     *
     * §8.21.3's bundle carries a format version, and an unknown one is
     * refused rather than best-guessed: a partially understood import leaves
     * a tenant with some of a project in it.
     */
    case BundleUnsupported = 'bundle_unsupported';

    /** The bundle is structurally damaged, or its manifest disagrees with its files. */
    case BundleMalformed = 'bundle_malformed';

    /**
     * 🛑 An identifier in the bundle is already taken and the operator asked
     * for `preserve` (§8.21.3).
     *
     * The default is to re-key, which cannot collide. `preserve` is the flag
     * that can, and it exists for a restore into an empty installation — so
     * the collision is reported rather than resolved, because resolving it
     * either way silently loses one of the two rows.
     */
    case IdentifierCollision = 'identifier_collision';

    /** The export has nowhere to write, or the path is not a directory. */
    case DestinationUnusable = 'destination_unusable';

    /** `portability.<reason>`, as §8.5.15 spells an identifier. */
    public function identifier(): string
    {
        return 'portability.'.$this->value;
    }

    /** @return list<string> */
    public static function identifiers(): array
    {
        return array_map(static fn (self $case): string => $case->identifier(), self::cases());
    }
}
