<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Addons;

use App\Serving\ReaderPages;
use Illuminate\Support\Facades\Lang;

/**
 * 🛑 §9.5.3: the reader chrome's own strings, in the DOCUMENTATION's language
 * (Phase 43, RM-20 D1-06).
 *
 * resources/js/chrome/docup.js is a static file and cannot read `lang/`, so
 * the strings travel in the `/_/addons` payload, keyed and with `:name`
 * placeholders the runtime fills. Chosen by the version's language through
 * {@see ReaderPages::locale()}, the same resolver the reader pages use, so a
 * French page's chrome and its 404 cannot disagree about which French.
 *
 * Templates, never rendered sentences, for the reason §8.14.3 gives about
 * chrome content: a payload carrying finished prose is one an `api_only`
 * consumer could not re-render, and the runtime inserts every one of these
 * as text, never as markup.
 *
 * The catalogue is DocUp's, never a tenant's: nothing here comes from a
 * branding token, so no project can put words in another's chrome.
 */
final class ChromeStrings
{
    /**
     * The strings for a documentation language, English filling any gap.
     *
     * @return array<string, string>
     */
    public static function for(?string $language): array
    {
        $english = self::catalogue(ReaderPages::FALLBACK);
        $locale = ReaderPages::locale($language);

        if ($locale === ReaderPages::FALLBACK) {
            return $english;
        }

        // A key missing from a translation is English, never absent: the
        // runtime would otherwise render its own built-in default, which is
        // English anyway but would differ from the catalogue it was given.
        return array_replace($english, self::catalogue($locale));
    }

    /**
     * @return array<string, string>
     */
    private static function catalogue(string $locale): array
    {
        $strings = Lang::get('reader.chrome', [], $locale);

        if (! is_array($strings)) {
            return [];
        }

        return array_filter(
            $strings,
            static fn (mixed $value, mixed $key): bool => is_string($key) && is_string($value),
            ARRAY_FILTER_USE_BOTH,
        );
    }
}
