<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Operations;

use App\Operations\Exceptions\UnreadableStoredFormat;

/**
 * §15.3's dual-read window, as a declaration a release can be checked against.
 *
 * The rule is "a release that writes a new stored format comes at least two
 * minors after the first release that reads it". 🛑 **The reason is
 * rollback**, as it is for {@see ContractLedger}. An operator undoes an upgrade
 * by running the release they came from, and that release meets every document
 * the newer one wrote. §15.3 lets them have come from two minors back, so the
 * release that learned to read the format has to be that far back as well. A
 * window of one minor would protect only the operators who never skip.
 *
 * So a format changes in three steps and never in one: a release reads both and
 * writes the old; two minors later one writes the new and still reads both; two
 * minors after the old was last written, one may stop reading it.
 *
 * 🛑 **An entry is a statement about releases, which is why it cannot be
 * inferred.** Nothing in the code says which release first read a format.
 * `StoredFormatsTest` fails the build on a format name that is not here.
 *
 * A format has no window in the release that introduces it. The release before
 * has no reader for it, so it does not look: an addition, and not a change.
 */
final class StoredFormats
{
    /**
     * Every format DocUp stores and reads back, by name and then by version.
     *
     * - `read_from`: the first release that reads this version.
     * - `written_from`: the first release that writes it, or null when no
     *   release ever did.
     * - `written_until`: the last release that writes it, or null while it is
     *   the one being written.
     * - `read_until`: the last release that reads it, or null while it is read.
     *
     * A name is the part of `docup.<name>/<version>` between the dot and the
     * slash. The last two carry a bare number in their own column or file, so
     * the test compares them with the constant that writes it.
     *
     * @var array<string, array<int, array{read_from: string, written_from: string|null, written_until: string|null, read_until: string|null}>>
     */
    public const array ENTRIES = [
        'backup' => [1 => self::SINCE_FIRST_RELEASE],
        'cross-references' => [1 => self::SINCE_FIRST_RELEASE],
        'drift' => [1 => self::SINCE_FIRST_RELEASE],
        'dump' => [1 => self::SINCE_FIRST_RELEASE],
        'file-manifest' => [1 => self::SINCE_FIRST_RELEASE],
        'keys' => [1 => self::SINCE_FIRST_RELEASE],
        'nav-fragment' => [1 => self::SINCE_FIRST_RELEASE],
        'provenance' => [1 => self::SINCE_FIRST_RELEASE],
        'version-manifest' => [
            // Written only before 1.0. Installations that ran a development
            // tree still hold it, so it is read.
            1 => ['read_from' => '1.0.0', 'written_from' => null, 'written_until' => null, 'read_until' => null],
            2 => self::SINCE_FIRST_RELEASE,
        ],
        'version-nav' => [1 => self::SINCE_FIRST_RELEASE],
        'xref-map' => [1 => self::SINCE_FIRST_RELEASE],
        'credential-envelope' => [1 => self::SINCE_FIRST_RELEASE],
        'export-bundle' => [1 => self::SINCE_FIRST_RELEASE],
    ];

    /**
     * Format names that are never read back, so no window can apply to them.
     *
     * @var array<string, string> name => why
     */
    public const array NEVER_READ_BACK = [
        'composition' => 'an answer of the serving API, built for each request',
        'content-key' => 'hashed into a build\'s identity: a change means a new build, and the old one still serves',
        'telemetry' => 'sent, and never kept',
    ];

    /**
     * @var array{read_from: string, written_from: string, written_until: null, read_until: null}
     */
    private const array SINCE_FIRST_RELEASE = [
        'read_from' => '1.0.0',
        'written_from' => '1.0.0',
        'written_until' => null,
        'read_until' => null,
    ];

    /**
     * Refuse a stored document whose format this release does not read.
     *
     * 🛑 Refused, and never guessed at. A newer release may have renamed the
     * field that says who may read a component (§8.7.7). Reading what is left
     * gives an answer that looks complete and is not.
     *
     * It throws and does not return an empty document, because the readers keep
     * what they decode for ever (§10.8): an empty answer would outlive the
     * rollback that caused it.
     *
     * A document with no format name at all passes. DocUp never writes one, so
     * it is a damaged row and not a newer one, and each reader already treats
     * a missing field as its strictest value.
     *
     * @param  string  $name  a key of {@see ENTRIES}
     * @param  array<array-key, mixed>  $document  the decoded document
     *
     * @throws UnreadableStoredFormat when the document names any other format
     */
    public static function assertReadable(string $name, array $document): void
    {
        if (! array_key_exists('schema', $document)) {
            return;
        }

        if (! in_array($document['schema'], self::readable($name), true)) {
            throw UnreadableStoredFormat::named($name, $document['schema']);
        }
    }

    /**
     * The identifiers of one format that this release reads.
     *
     * @param  string  $name  a key of {@see ENTRIES}
     * @return list<string> such as `docup.version-manifest/2`
     */
    public static function readable(string $name): array
    {
        $identifiers = [];

        foreach (self::entries()[$name] ?? [] as $version => $entry) {
            if ($entry['read_until'] === null) {
                $identifiers[] = 'docup.'.$name.'/'.$version;
            }
        }

        return $identifiers;
    }

    /**
     * The one version of a format that this release writes, or null.
     *
     * @param  string  $name  a key of {@see ENTRIES}
     */
    public static function written(string $name): ?int
    {
        foreach (self::entries()[$name] ?? [] as $version => $entry) {
            if ($entry['written_from'] !== null && $entry['written_until'] === null) {
                return $version;
            }
        }

        return null;
    }

    /**
     * Problems with the register itself.
     *
     * @return list<string>
     */
    public static function audit(): array
    {
        $problems = [];

        foreach (self::entries() as $name => $versions) {
            array_push($problems, ...self::assess($name, $versions));
        }

        return $problems;
    }

    /**
     * The rule itself, over entries supplied rather than looked up.
     *
     * Separate from {@see audit()} for the reason {@see ContractLedger::assess()}
     * is: no format has changed yet, and a rule tested only through real
     * entries goes untested until the release where being wrong costs most.
     *
     * @param  string  $name  the format's name
     * @param  array<int, array{read_from: string, written_from: string|null, written_until: string|null, read_until: string|null}>  $versions
     * @return list<string> one sentence for each thing to fix
     */
    public static function assess(string $name, array $versions): array
    {
        $problems = [];
        $writing = 0;
        $introduced = $versions[array_key_first($versions) ?? 0]['read_from'] ?? null;

        foreach ($versions as $version => $entry) {
            $identifier = $name.'/'.$version;
            $releases = array_map(
                static fn (?string $release): ?ReleaseLine => $release === null ? null : ReleaseLine::tryParse($release),
                $entry,
            );

            foreach ($entry as $field => $release) {
                if ($release !== null && $releases[$field] === null) {
                    $problems[] = $identifier.': '.$field.' is not a semver triple';

                    continue 2;
                }
            }

            $writing += $entry['written_from'] !== null && $entry['written_until'] === null ? 1 : 0;

            // The release that introduces a format has nothing older to go back
            // to that reads any of it, so a version that arrived with it is exempt.
            if ($entry['read_from'] !== $introduced && self::tooSoon($releases['read_from'], $releases['written_from'])) {
                $problems[] = $identifier.' is written from '.$releases['written_from'].' and first read in '
                    .$releases['read_from'].'. §15.3 requires '.ReleaseLine::MAXIMUM_MINOR_SKIP
                    .' minors between them, so the release an operator goes back to can read it.';
            }

            if ($releases['read_until'] !== null && $entry['written_from'] !== null
                && ($releases['written_until'] === null || self::tooSoon($releases['written_until'], $releases['read_until']))) {
                $problems[] = $identifier.' stops being read in '.$releases['read_until'].', but '
                    .($releases['written_until'] === null ? 'it is still written' : 'it was written until '.$releases['written_until'])
                    .'. §15.3 requires '.ReleaseLine::MAXIMUM_MINOR_SKIP.' minors between them.';
            }
        }

        if ($writing !== 1) {
            $problems[] = $name.' has '.$writing.' versions being written, and a release writes exactly one';
        }

        return $problems;
    }

    /** Whether `$later` is less than the supported skip after `$earlier`. */
    private static function tooSoon(?ReleaseLine $earlier, ?ReleaseLine $later): bool
    {
        if ($earlier === null || $later === null) {
            return false;
        }

        if (! $later->sameMajor($earlier)) {
            return ! $later->isAfter($earlier);
        }

        return $later->minorsAfter($earlier) < ReleaseLine::MAXIMUM_MINOR_SKIP;
    }

    /**
     * {@see ENTRIES} through a typed return, so static analysis does not narrow
     * the dates that are all null at 1.0 and call the rule dead.
     *
     * @return array<string, array<int, array{read_from: string, written_from: string|null, written_until: string|null, read_until: string|null}>>
     */
    private static function entries(): array
    {
        return self::ENTRIES;
    }
}
