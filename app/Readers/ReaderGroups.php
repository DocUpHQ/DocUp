<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Readers;

use App\Support\Uuid;

/**
 * The reader groups an identity holds, each for one organisation (RM-817,
 * §8.13.7, §12.3).
 *
 * 🛑 §12.3 makes `members` "a reader whose identity maps to a role assignment
 * or group **on this organisation**". A reader group used to be stored as a
 * bare name, and any name at all made the reader `members`. That held while
 * every binding belonged to one organisation. An installation-wide binding
 * (LDAP, mTLS and header trust are installation-only, §8.12.17) serves every
 * organisation, so one organisation's mapping made the reader a `members`
 * reader of all of them.
 *
 * So each group is stored as `<organisation id in hex>:<group>`, the
 * organisation being the one the mapping was written for, and `members` counts only the
 * groups for the project's own organisation. A bare name, stored before this
 * change, counts for none: it fails closed, and the reader's next sign-in or
 * directory check writes it again qualified.
 *
 * The id is written with `bin2hex()`, not {@see Uuid::toText()}:
 * Psalm joins that helper's return across every caller, and a reader's
 * organisation reaching it carried request input into the artifact store's
 * keys in the taint analysis (RM-817).
 */
final class ReaderGroups
{
    /**
     * One group, for one organisation.
     *
     * @param  string  $organisationId  raw 16 bytes
     * @param  string  $group  the reader group's name
     */
    public static function qualify(string $organisationId, string $group): string
    {
        return bin2hex($organisationId).':'.$group;
    }

    /**
     * Whether a stored list holds any group for an organisation.
     *
     * @param  string|null  $stored  the `reader_groups` column: a JSON list
     * @param  string  $organisationId  raw 16 bytes
     */
    public static function holdsFor(?string $stored, string $organisationId): bool
    {
        $prefix = bin2hex($organisationId).':';

        foreach (self::decode($stored) as $group) {
            if (str_starts_with($group, $prefix) && strlen($group) > strlen($prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The group names a stored list holds for an organisation, for display.
     *
     * @param  string|null  $stored  the `reader_groups` column: a JSON list
     * @param  string  $organisationId  raw 16 bytes
     * @return list<string>
     */
    public static function namesFor(?string $stored, string $organisationId): array
    {
        $prefix = bin2hex($organisationId).':';
        $names = [];

        foreach (self::decode($stored) as $group) {
            if (str_starts_with($group, $prefix) && strlen($group) > strlen($prefix)) {
                $names[] = substr($group, strlen($prefix));
            }
        }

        return $names;
    }

    /**
     * A list stored before RM-817, as bare names, qualified with the
     * organisation of the binding that wrote it. Already-qualified entries
     * are left as they are.
     *
     * @param  string|null  $stored  the `reader_groups` column: a JSON list
     * @param  string  $organisationId  raw 16 bytes
     * @return string the column's new value, a sorted JSON list
     */
    public static function requalify(?string $stored, string $organisationId): string
    {
        $groups = [];

        foreach (self::decode($stored) as $group) {
            $groups[] = preg_match('/^[0-9a-f]{32}:./', $group) === 1 ? $group : self::qualify($organisationId, $group);
        }

        $groups = array_values(array_unique($groups));
        sort($groups);

        return (string) json_encode($groups);
    }

    /**
     * @return list<string>
     */
    private static function decode(?string $stored): array
    {
        $decoded = is_string($stored) && $stored !== '' ? json_decode($stored, true) : null;

        return is_array($decoded) ? array_values(array_filter($decoded, static fn (mixed $group): bool => is_string($group) && $group !== '')) : [];
    }
}
