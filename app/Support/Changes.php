<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Support;

/**
 * Typed reads of a validated change map.
 *
 * A PATCH handler hands a service `array<string, mixed>`, and the service
 * then writes those values into columns. `(string) ($changes['x'] ?? $row->x)`
 * is the obvious spelling and it is why Larastan level 9 forbids casting
 * `mixed`: the cast cannot fail, so an array where a string was expected
 * becomes the text `Array`, and an object with `__toString` becomes whatever
 * that method decided. In §8.6.8's automation rules the destination is a
 * `ref_pattern` the matcher runs and an `action` that can delete a version,
 * so the cast is a security boundary rather than a convenience.
 *
 * 🛑 **A value of the wrong type leaves the stored one alone.** By the time a
 * change map reaches a service it has been through the request validator, so
 * a wrong type here is drift between the validator's rules and this reader —
 * a programming error, not user input. Coercing a guess into the column would
 * hide that drift; leaving the row alone surfaces it, because every one of
 * these endpoints answers with the stored row and a test that asserts the new
 * value fails the moment a change stops applying.
 */
final class Changes
{
    /**
     * @param  array<string, mixed>  $changes
     */
    public static function string(array $changes, string $key, string $current): string
    {
        $value = $changes[$key] ?? null;

        return is_string($value) ? $value : $current;
    }

    /**
     * A field whose absence and whose emptiness are different: `null` clears
     * it, a missing key keeps it.
     *
     * @param  array<string, mixed>  $changes
     */
    public static function nullableString(array $changes, string $key, ?string $current): ?string
    {
        if (! array_key_exists($key, $changes)) {
            return $current;
        }

        $value = $changes[$key];

        if ($value === null) {
            return null;
        }

        return is_string($value) ? $value : $current;
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    public static function int(array $changes, string $key, int $current): int
    {
        $value = $changes[$key] ?? null;

        if (is_int($value)) {
            return $value;
        }

        // JSON sent as form data arrives as strings, which the `integer`
        // validation rule accepts, so refusing them would make the documented
        // request bodies behave differently depending on the content type.
        if (is_string($value) && preg_match('/^-?\d+$/', $value) === 1) {
            return (int) $value;
        }

        return $current;
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    public static function bool(array $changes, string $key, bool $current): bool
    {
        $value = $changes[$key] ?? null;

        if (is_bool($value)) {
            return $value;
        }

        // The six forms Laravel's `boolean` rule accepts; `filter_var` is
        // used rather than `(bool)` because `(bool) '0'` is correct by
        // accident and `(bool) 'false'` is wrong by the same mechanism.
        if (is_string($value) || is_int($value)) {
            $parsed = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

            if ($parsed !== null) {
                return $parsed;
            }
        }

        return $current;
    }

    /**
     * @param  array<string, mixed>  $changes
     * @param  list<string>|null  $current
     * @return list<string>|null
     */
    public static function stringList(array $changes, string $key, ?array $current): ?array
    {
        if (! array_key_exists($key, $changes)) {
            return $current;
        }

        $value = $changes[$key];

        if ($value === null) {
            return null;
        }

        if (! is_array($value)) {
            return $current;
        }

        $strings = [];

        foreach ($value as $item) {
            // One non-string member discards the whole list rather than
            // silently shortening it: a path glob array that lost an entry
            // between the request and the column is a filter that matches
            // more than the operator wrote.
            if (! is_string($item)) {
                return $current;
            }

            $strings[] = $item;
        }

        return $strings;
    }
}
