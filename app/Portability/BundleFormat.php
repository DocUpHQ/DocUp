<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Portability;

/**
 * §8.21.3's bundle layout, declared once and read by both ends.
 *
 * 🛑 **One declaration, two enforcers.** The exporter writes these names and
 * the importer reads them, and this phase has already found three defects of
 * exactly the shape where two sides of one fact were written out twice — a
 * cycle detector that did not know what `normaliseTarget()` knew, a mount
 * nothing created, a `listed` column with three writers. A bundle format is
 * the same risk with a worse failure mode: an exporter and an importer that
 * disagree produce a bundle that reads back *almost* right, and the operator
 * discovers which parts were almost right from their readers.
 *
 * The version is checked, not advisory. §8.21.4 is a procurement claim — "you
 * can leave" — and a claim is only worth something if a bundle written by a
 * later DocUp is refused by an earlier one rather than half-read.
 */
final class BundleFormat
{
    /**
     * 🛑 Bumped only when a reader of an older bundle would be wrong.
     *
     * Adding a key is not a bump: {@see BundleImporter} ignores keys it does
     * not know, so an older DocUp reading a newer bundle loses the new thing
     * and imports the rest. Renaming or re-meaning a key is a bump, because
     * then the older reader is confidently wrong.
     */
    public const string VERSION = '1';

    /** The bundle's own descriptor, and the file that identifies it. */
    public const string DESCRIPTOR = 'bundle.json';

    /** Where the published bytes live, under the bundle root. */
    public const string ARTIFACT_DIR = 'artifacts';

    /**
     * A digest of every other file, so a transferred bundle can be checked.
     *
     * 🛑 Not a signature. §8.22.9's audit export is signed because its
     * threat is "somebody edited the record"; a portability bundle's threat
     * is "the transfer truncated a file", which a digest answers and a
     * signature would answer no better. Claiming more would mean shipping a
     * key with the bundle, which is worse than claiming less.
     */
    public const string DIGESTS = 'MANIFEST.sha256';

    /**
     * The collection files, in the order the importer must read them.
     *
     * Order is a dependency, not a preference: versions need their project,
     * redirects need the project, collection members need both projects. A
     * list rather than a loop over a directory, so an importer never has to
     * guess.
     *
     * @var list<string>
     */
    public const array COLLECTIONS = [
        'projects.json',
        'versions.json',
        'redirects.json',
        'domains.json',
        'collections.json',
    ];
}
