<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Readers;

/**
 * One value a reader's request carries, a parameter, a cookie or a header,
 * as the non-empty string it must be, or nothing.
 *
 * 🛑 §8.12.23: a reader route answers what it cannot use with its one
 * uniform refusal. PHP's query parser turns `?state[]=x` into a list. A
 * `(string)` cast of a list is an "Array to string conversion", which
 * Laravel raises as an `ErrorException` and answers with a 500. That is a
 * different answer, and an error an operator is paged for. So a list reads
 * as nothing, as an absent value does, and the route refuses it as it
 * refuses any other value it cannot use.
 *
 * Empty reads as nothing here, not only through the global
 * `ConvertEmptyStringsToNull` middleware. A cookie or a header never passes
 * through that middleware, and a route keeps its refusal if it is ever
 * called without it.
 */
final class ReaderInput
{
    /**
     * @param  mixed  $value  the value as the request's bag holds it
     * @return non-empty-string|null the value when it is a non-empty string,
     *                               otherwise null
     */
    public static function string(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
