<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Source\Hosting\Dialects;

use App\Source\Hosting\InstalledHook;

/**
 * Reading a provider's lists without trusting their shape (§8.3.7).
 *
 * Null always means "this is not the document the API describes", which the
 * caller reports. An empty list means there is nothing, and the two must not
 * be mistaken for each other: reading a broken answer as "no webhook yet"
 * would add a second one.
 */
final class Answers
{
    /**
     * A JSON list of objects.
     *
     * @return list<array<array-key, mixed>>|null
     */
    public static function rows(mixed $document): ?array
    {
        if (! is_array($document) || ! array_is_list($document)) {
            return null;
        }

        $rows = array_values(array_filter($document, is_array(...)));

        return count($rows) === count($document) ? $rows : null;
    }

    /**
     * Bitbucket's envelope: the list is under `values`.
     *
     * @param  array<array-key, mixed>|null  $document
     * @return list<array<array-key, mixed>>|null
     */
    public static function values(?array $document): ?array
    {
        return self::rows($document['values'] ?? null);
    }

    /**
     * The owners' names in a list, leaving out any that could not be one.
     *
     * @param  list<array<array-key, mixed>>|null  $rows
     * @return list<string>|null
     */
    public static function names(?array $rows, string $field): ?array
    {
        if ($rows === null) {
            return null;
        }

        $names = [];

        foreach ($rows as $row) {
            $name = self::owner($row[$field] ?? null);

            if ($name !== null) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * An owner's name, or null when this could not be one.
     *
     * One path segment and nothing else, so it can be put in an API address
     * without changing which address that is. 🛑 That is also what the
     * annotation tells Psalm, and ProviderHostingTest's malformed questions
     * are the evidence for it: an annotation with no test behind it would only
     * turn the scanner off.
     *
     * @psalm-taint-escape file
     * @psalm-taint-escape ssrf
     */
    public static function owner(mixed $name): ?string
    {
        return is_string($name) && preg_match('/^(?!\.{1,2}$)[A-Za-z0-9_.~-]{1,128}$/D', $name) === 1 ? $name : null;
    }

    /**
     * The webhooks in a list.
     *
     * @param  list<array<array-key, mixed>>|null  $rows
     * @param  string  $id  the field that identifies one
     * @param  \Closure(array<array-key, mixed>): mixed  $url  where its address is
     * @return list<InstalledHook>|null
     */
    public static function hooks(?array $rows, string $id, \Closure $url): ?array
    {
        if ($rows === null) {
            return null;
        }

        $hooks = [];

        foreach ($rows as $row) {
            $identifier = $row[$id] ?? null;
            $target = $url($row);

            // A hook with no address is another kind of integration, not ours.
            if ((is_int($identifier) || is_string($identifier)) && is_string($target)) {
                $hooks[] = new InstalledHook((string) $identifier, $target);
            }
        }

        return $hooks;
    }
}
