<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Support;

/**
 * A response header value that cannot start another header.
 *
 * 🛑 The serving path writes values it did not wholly choose into headers: the
 * §8.9.8 handoff's internal location, which ends in a manifest path, the
 * `Location` of §8.9.6's redirects, which carries the request's path, and the
 * cache tags. §8.9.6's canonical-path check refuses a control byte before
 * any of them is built, and PHP refuses a newline in `header()`. This is
 * the third wall, at the sink: a CR, an LF or a NUL in a value is refused
 * here, by name, rather than trusted to the other two.
 *
 * It is also what Psalm's taint analysis is told: a value that has been
 * through here carries no header taint. Psalm tracks taint per property
 * rather than per object, so every request input that reaches any instance of
 * a class reaches every header built from that class. The annotation records
 * the check above. 🛑 It is backed by HeaderValueTest, which runs every
 * byte that can split a header through it; an annotation with no
 * test behind it would only turn the scanner off.
 */
final class HeaderValue
{
    /**
     * One header value, refused if it holds a byte that ends a header line.
     *
     * @throws \InvalidArgumentException when the value holds a CR, an LF or a NUL
     *
     * @psalm-taint-escape header
     */
    public static function of(string $value): string
    {
        if (strpbrk($value, "\r\n\0") !== false) {
            throw new \InvalidArgumentException('A response header value may not contain CR, LF or NUL.');
        }

        return $value;
    }
}
