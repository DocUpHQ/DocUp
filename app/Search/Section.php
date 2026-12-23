<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Search;

/**
 * One search document, as §8.16.3 defines it: "One search document per HTML
 * **section** (heading anchor)".
 *
 * 🛑 **Build-relative, with no URL anywhere in it.** §8.16.5: documents are
 * "keyed to `build_id` and a path **relative to the build**, never to an
 * absolute URL, with result URLs computed at query time from the manifest's
 * mount table". So this object carries `path` and `anchor` and has no idea
 * which project, which version or which host will serve it — which is exactly
 * what lets one extraction serve every project that mounts the build.
 *
 * The temptation is to put the URL here while the extractor still has the
 * mount in hand. Taking it would make a reused build's documents wrong for
 * every project but the first, and wrong invisibly: the hit would be real, the
 * title correct and the link somebody else's.
 */
final readonly class Section
{
    /**
     * The widths of the columns a section is kept in, in characters, under both
     * engines. {@see self::fitted()} is what holds a section to them.
     */
    public const int MAX_PATH = 512;

    public const int MAX_ANCHOR = 190;

    public const int MAX_TITLE = 512;

    public const int MAX_HEADING_PATH = 1_024;

    /**
     * @param  string  $path  relative to the build's `html/` root, e.g.
     *                        `guide/index.html`
     * @param  string|null  $anchor  the heading's own `id`, or null for the
     *                               page-level section before the first heading
     * @param  string  $title  the section's own heading text
     * @param  string  $headingPath  §8.16.3's "nested title": the ancestor
     *                               headings, outermost first, joined with
     *                               {@see self::HEADING_SEPARATOR}
     * @param  string  $pageTitle  the page's own `<h1>` or `<title>`
     * @param  string  $content  the section's visible text, navigation and
     *                           anchor links already stripped
     * @param  int  $rank  §8.16.3's −10…+10, clamped by
     *                     {@see SearchRanking::clamp()}
     * @param  int  $position  document order within the page
     * @param  string  $markdown  §8.24.9's knowledge rendering of the same
     *                            section: structure kept, code exact. Search
     *                            engines never read it; `knowledge_sections`
     *                            stores it
     * @param  int  $removedCodePoints  invisible code points §8.24.9 removed
     *                                  from this section's text
     * @param  int  $flaggedCodePoints  of those, the ones that flag the page:
     *                                  tag characters, bidirectional controls
     *                                  and variation-selector runs
     */
    public function __construct(
        public string $path,
        public ?string $anchor,
        public string $title,
        public string $headingPath,
        public string $pageTitle,
        public string $content,
        public int $rank = 0,
        public int $position = 0,
        public string $markdown = '',
        public int $removedCodePoints = 0,
        public int $flaggedCodePoints = 0,
    ) {}

    /**
     * The same section with other Markdown: §8.24.9's page cap truncates a
     * section's knowledge rendering and leaves its search text alone.
     */
    public function withMarkdown(string $markdown): self
    {
        return new self(
            path: $this->path,
            anchor: $this->anchor,
            title: $this->title,
            headingPath: $this->headingPath,
            pageTitle: $this->pageTitle,
            content: $this->content,
            rank: $this->rank,
            position: $this->position,
            markdown: $markdown,
            removedCodePoints: $this->removedCodePoints,
            flaggedCodePoints: $this->flaggedCodePoints,
        );
    }

    /**
     * The same section, counting removals made elsewhere on its page: a page
     * title's, when the empty section that counted them is dropped.
     */
    public function withAddedRemovals(int $removed, int $flagged): self
    {
        return new self(
            path: $this->path,
            anchor: $this->anchor,
            title: $this->title,
            headingPath: $this->headingPath,
            pageTitle: $this->pageTitle,
            content: $this->content,
            rank: $this->rank,
            position: $this->position,
            markdown: $this->markdown,
            removedCodePoints: $this->removedCodePoints + $removed,
            flaggedCodePoints: $this->flaggedCodePoints + $flagged,
        );
    }

    /**
     * This section with a later one of the same page and anchor joined on:
     * its heading and text appended, its removals counted (RM-646, §8.16.3).
     */
    public function joinedWith(self $later): self
    {
        return new self(
            path: $this->path,
            anchor: $this->anchor,
            title: $this->title,
            headingPath: $this->headingPath,
            pageTitle: $this->pageTitle,
            content: trim($this->content.' '.$later->title.' '.$later->content),
            rank: $this->rank,
            position: $this->position,
            markdown: trim($this->markdown."\n\n".$later->markdown),
            removedCodePoints: $this->removedCodePoints + $later->removedCodePoints,
            flaggedCodePoints: $this->flaggedCodePoints + $later->flaggedCodePoints,
        );
    }

    /**
     * This section as it can be stored, or null for one that cannot be.
     *
     * 🛑 Every writer goes through here. MySQL refuses a value longer than its
     * column, and text that is not UTF-8, with an error that used to end the
     * pass for every later project of the installation (RM-467). Text is cut. A
     * path is not, because a shorter one is another page.
     */
    public function fitted(): ?self
    {
        if (mb_strlen($this->path) > self::MAX_PATH || ! mb_check_encoding($this->path, 'UTF-8')) {
            return null;
        }

        return new self(
            path: $this->path,
            anchor: $this->anchor === null ? null : mb_substr(mb_scrub($this->anchor), 0, self::MAX_ANCHOR),
            title: mb_substr(mb_scrub($this->title), 0, self::MAX_TITLE),
            headingPath: mb_substr(mb_scrub($this->headingPath), 0, self::MAX_HEADING_PATH),
            pageTitle: mb_substr(mb_scrub($this->pageTitle), 0, self::MAX_TITLE),
            content: mb_scrub($this->content),
            rank: $this->rank,
            position: $this->position,
            markdown: mb_scrub($this->markdown),
            removedCodePoints: $this->removedCodePoints,
            flaggedCodePoints: $this->flaggedCodePoints,
        );
    }

    /** §8.16.3's nested-title separator, in the stored value and in the UI. */
    public const string HEADING_SEPARATOR = ' › ';

    /**
     * Whether this section is worth storing at all.
     *
     * A heading with no text under it is a real thing in generated
     * documentation — a parent heading whose children carry all the prose — and
     * storing it adds a result that matches the term and shows the reader
     * nothing. It is kept when the **title** carries the information, which is
     * the case a bare parent heading is, and dropped only when both are empty.
     */
    public function isEmpty(): bool
    {
        return trim($this->title) === '' && trim($this->content) === '';
    }
}
