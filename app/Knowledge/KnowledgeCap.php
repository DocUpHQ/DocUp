<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Knowledge;

use App\Search\Section;

/**
 * §8.24.9's cap: "A page's Markdown is capped at 256 KiB and truncated with a
 * marker that links to the page."
 *
 * Applied once a page's sections are known, because the cap is per page and a
 * page is many sections. The section the cap falls in is cut, at a line where
 * it can be, and every later section carries only the marker. Sections are
 * never dropped: knowledge and search sections stay one to one, and a search
 * hit on a section past the cap still leads an agent to the page.
 *
 * The search text is untouched; it has its own cap, per section.
 */
final class KnowledgeCap
{
    /** The most Markdown kept for one page, in bytes. */
    public const int MAX_PAGE_BYTES = 256 * 1024;

    /**
     * Cap one page's sections.
     *
     * @param  list<Section>  $sections  one page's, in document order
     * @param  string  $path  the page, build-relative, for the marker's link
     * @return list<Section>
     */
    public static function apply(array $sections, string $path): array
    {
        $used = 0;
        $capped = [];
        $truncated = false;

        foreach ($sections as $section) {
            if ($truncated) {
                $capped[] = $section->withMarkdown(self::marker($path));

                continue;
            }

            $bytes = strlen($section->markdown);
            $separator = $capped === [] ? 0 : 2;

            if ($used + $separator + $bytes <= self::MAX_PAGE_BYTES) {
                $used += $separator + $bytes;
                $capped[] = $section;

                continue;
            }

            $truncated = true;
            $room = max(0, self::MAX_PAGE_BYTES - $used - $separator);
            $capped[] = $section->withMarkdown(self::cut($section->markdown, $room)."\n\n".self::marker($path));
        }

        return $capped;
    }

    /**
     * The marker that replaces what the cap cut: a note and a link to the
     * page, relative, as every link in knowledge text is (§8.16.5).
     */
    public static function marker(string $path): string
    {
        return '> **Truncated.** This page is longer than an agent is given in one piece. '
            .'The rest is on [the page]('.basename($path).').';
    }

    /**
     * The longest prefix within the room, ended at a line boundary where one
     * is near, never inside a UTF-8 sequence, and with a code fence it opened
     * closed again so the marker after it is read as text.
     */
    private static function cut(string $markdown, int $room): string
    {
        $kept = mb_strcut($markdown, 0, $room, 'UTF-8');
        $newline = strrpos($kept, "\n");

        if ($newline !== false && $newline > (int) ($room * 0.75)) {
            $kept = substr($kept, 0, $newline);
        }

        $open = null;

        foreach (explode("\n", $kept) as $line) {
            if (preg_match('/^(`{3,}|~{3,})/', $line, $fence) === 1) {
                if ($open === null) {
                    $open = $fence[1];
                } elseif (str_starts_with($line, $open) && trim(substr($line, strlen($open))) === '') {
                    $open = null;
                }
            }
        }

        return $open === null ? rtrim($kept) : rtrim($kept)."\n".$open;
    }
}
