<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Retention;

/**
 * What a §20.3 retention figure counts.
 *
 * Exists so `retention:report` can render twenty-six classes in one table without
 * flattening four of them into a lie. See {@see RetentionClass::unit()} for
 * which class is which and why the distinction is load-bearing.
 */
enum RetentionUnit: string
{
    case Days = 'days';
    case Hours = 'hours';

    case Minutes = 'minutes';
    case Copies = 'copies';
    case Revisions = 'revisions';
    case Immediate = 'immediate';

    /** How the figure reads in a report, for one value. */
    public function describe(?int $value): string
    {
        return match ($this) {
            self::Immediate => 'immediately, at the terminal state',
            self::Days => $value === null ? 'unbounded' : $value.' '.($value === 1 ? 'day' : 'days'),
            self::Hours => $value === null ? 'unbounded' : $value.' '.($value === 1 ? 'hour' : 'hours'),
            self::Minutes => $value === null ? 'unbounded' : $value.' '.($value === 1 ? 'minute' : 'minutes'),
            self::Copies => $value === null ? 'unbounded' : $value.' retained per version',
            self::Revisions => $value === null ? 'unbounded' : 'last '.$value.' revisions',
        };
    }
}
