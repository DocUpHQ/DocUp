<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Portability;

/**
 * A slug that arrived from somebody else's API, checked before it is used.
 *
 * 🛑 **The source is not trusted, and a 200 is not a promise about shape.**
 * A Read the Docs project slug reaches three places where its shape matters:
 * a filename inside a capture directory, a URL path built to fetch the next
 * resource, and a DocUp project slug that ends up in served URLs. `..` in any
 * of the three is a different bug, and the cheapest place to stop all three is
 * at the boundary.
 *
 * The permitted set is deliberately narrower than DocUp's own slug rule: this
 * is a *received* value, so it is checked against what Read the Docs actually
 * issues (lowercase alphanumerics, hyphen, underscore, dot) rather than
 * against what DocUp could store.
 */
final readonly class RtdSlug
{
    /** Read the Docs' own slug alphabet, plus a length bound of its own. */
    private const string PATTERN = '/^[a-z0-9]([a-z0-9._-]{0,98}[a-z0-9])?$/';

    /**
     * @throws PortabilityRefused when the value could not be a slug
     */
    public static function assert(mixed $value, string $what = 'project'): string
    {
        if (! is_string($value) || preg_match(self::PATTERN, $value) !== 1) {
            throw PortabilityRefused::of(
                PortabilityRejection::SlugUnsafe,
                $what.' slug is not one Read the Docs could have issued: '
                    .(is_string($value) ? '"'.mb_substr($value, 0, 64).'"' : get_debug_type($value)),
            );
        }

        return $value;
    }

    /** Whether a value is a usable slug, for the cases that skip rather than refuse. */
    public static function looksUsable(mixed $value): bool
    {
        return is_string($value) && preg_match(self::PATTERN, $value) === 1;
    }
}
