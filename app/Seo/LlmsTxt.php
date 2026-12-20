<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Seo;

/**
 * 🛑 §8.11.7's AI-agent surfaces.
 *
 * > "AI-agent surfaces MUST be: `llms.txt` and `llms-full.txt` generated at
 * > publish from the navigation tree and section index, plus `.md` siblings
 * > **that a generator already emitted**. Serve-time HTML→Markdown
 * > conversion MUST NOT be implemented (§4.2)."
 *
 * **The emphasis is the whole requirement.** The obvious way to serve
 * Markdown to an agent is to convert HTML on the way out, and §4.2 puts
 * that permanently out of scope — not deferred, out. The reasons are worth
 * restating where somebody might add it "just for `.md`":
 *
 *  - it is a parser and a serialiser on the serving path, which is where
 *    §4.3 says documentation bytes never traverse PHP;
 *  - it produces a *different document* from the one the author wrote, so
 *    an agent quoting it quotes DocUp's reconstruction;
 *  - it is unbounded work driven by an attacker-chosen URL, on a path
 *    §9.3.5 already lists as a DDoS target.
 *
 * So the `.md` siblings served are the ones **a generator emitted** and
 * nothing else, and these two files are built at publish from the
 * navigation tree the manifest already carries.
 *
 * §8.11.7 as amended for P50 adds Markdown made **at ingest**, from the same
 * extraction as search (§8.24.9), which `llms-full.txt` carries as page bodies
 * and `/_/md/` serves page by page. Still nothing is converted per request.
 *
 * 🛑 `llms.txt` lists; `llms-full.txt` includes. The split is the point of
 * the convention: an agent with a small budget reads the index and fetches
 * what it needs, and one with a large budget reads everything in one
 * request rather than crawling.
 */
final readonly class LlmsTxt
{
    /**
     * §8.24.16: "`llms-full.txt` includes each page's Markdown, up to 10 MiB
     * per domain mount, then a note pointing to the per-page Markdown."
     */
    public const int MAX_FULL_BYTES = 10 * 1024 * 1024;

    /**
     * A section of the navigation tree, flattened to one level of heading
     * plus its links.
     *
     * A link goes to the page's Markdown where there is any — the generator's
     * own `.md` sibling, which wins, or §8.24.16's `/_/md/` — and to the page
     * otherwise: the convention is that an agent reading this file fetches
     * Markdown, not HTML.
     *
     * @param  list<array{title: string, url: string, description?: string, markdown?: string}>  $links
     */
    public static function section(string $heading, array $links): string
    {
        $out = '## '.$heading."\n\n";

        foreach ($links as $link) {
            $out .= '- ['.self::text($link['title']).']('.($link['markdown'] ?? $link['url']).')';

            if (isset($link['description']) && $link['description'] !== '') {
                $out .= ': '.self::text($link['description']);
            }

            $out .= "\n";
        }

        return $out;
    }

    /**
     * The index.
     *
     * @param  list<array{heading: string, links: list<array{title: string, url: string, description?: string, markdown?: string}>}>  $sections
     */
    public static function index(string $title, ?string $summary, array $sections): string
    {
        $out = '# '.self::text($title)."\n";

        if ($summary !== null && $summary !== '') {
            $out .= "\n> ".self::text($summary)."\n";
        }

        foreach ($sections as $section) {
            $out .= "\n".self::section($section['heading'], $section['links']);
        }

        return $out;
    }

    /**
     * The full text: the index, then each page's Markdown in navigation order.
     *
     * 🛑 The bodies are §8.24.9's knowledge Markdown, made at ingest from the
     * same extraction as search and read from the database, never converted
     * here and never read from the build (§8.24.6). A page with none is listed
     * and not included.
     *
     * Each page once, however many headings of it the navigation links to.
     * 🛑 Past {@see self::MAX_FULL_BYTES}, no further body is included, and a
     * note says where the rest is: a file that grew without bound would be
     * one request an agent could not complete, and one a crawler could use to
     * make this origin send gigabytes.
     *
     * @param  list<array{heading: string, links: list<array{title: string, url: string, description?: string, markdown?: string}>}>  $sections
     * @param  array<string, string>  $bodies  page URL (no fragment) → the page's Markdown
     */
    public static function full(string $title, ?string $summary, array $sections, array $bodies): string
    {
        $out = self::index($title, $summary, $sections);
        $included = [];
        $used = strlen($out);
        $omitted = false;

        foreach ($sections as $section) {
            foreach ($section['links'] as $link) {
                $page = explode('#', $link['url'], 2)[0];
                $body = $bodies[$page] ?? null;

                if ($body === null || isset($included[$page])) {
                    continue;
                }

                $entry = "\n\n---\n\n".'# '.self::text($link['title'])."\n\n"
                    .'<!-- source: '.$page." -->\n\n"
                    .rtrim($body)."\n";

                if ($used + strlen($entry) > self::MAX_FULL_BYTES) {
                    $omitted = true;

                    continue;
                }

                $included[$page] = true;
                $used += strlen($entry);
                $out .= $entry;
            }
        }

        if ($omitted) {
            $out .= "\n\n---\n\nSome pages are not included above, to keep this file under 10 MiB. "
                ."Each page's Markdown is at the address its entry in the list at the top links to.\n";
        }

        return $out;
    }

    /**
     * 🛑 Markdown control characters in a title are escaped, and a newline
     * ends the entry.
     *
     * A title is author-supplied, it lands inside a `[…]`, and an
     * unescaped `]` would end the link text early — turning the rest of a
     * title into document structure an agent then reads as instructions.
     * This is the same class of problem as HTML injection and the same
     * answer: escape at the boundary where the meaning changes.
     */
    private static function text(string $value): string
    {
        $value = str_replace(["\r\n", "\r", "\n"], ' ', $value);
        $value = preg_replace('/\s+/u', ' ', $value) ?? $value;

        return trim(str_replace(['[', ']', '(', ')'], ['\[', '\]', '\(', '\)'], $value));
    }
}
