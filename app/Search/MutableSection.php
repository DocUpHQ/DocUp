<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Search;

use App\Knowledge\MarkdownRenderer;
use App\Knowledge\RemovedCodePoints;

/**
 * A section under construction, inside {@see SectionExtractor}'s walk.
 *
 * 🛑 Mutable, and that is the point: §9.2 budgets the indexer's peak memory,
 * and the alternative — a readonly {@see Section} rebuilt on every text node —
 * allocates one object and one concatenated string per text node in the
 * document. On a Sphinx API reference that is tens of thousands of allocations
 * per page for a value thrown away immediately.
 *
 * So the text accumulates in an array and is joined once, and the immutable
 * {@see Section} is minted at the end by {@see self::toSection()}. Nothing
 * outside this namespace sees one of these.
 *
 * @internal to {@see SectionExtractor}
 */
final class MutableSection
{
    /** @var list<string> */
    private array $chunks = [];

    /**
     * How many characters have been appended.
     *
     * 🛑 Tracked rather than measured, so the cap is enforced **while**
     * appending. Measuring `implode()`'s length per append is quadratic, and a
     * `singlehtml` build is exactly the input that finds out.
     */
    private int $length = 0;

    /**
     * §8.24.9's Markdown blocks, in document order.
     *
     * @var list<string>
     */
    private array $blocks = [];

    /** Inline Markdown not yet closed into a paragraph. */
    private string $inline = '';

    /**
     * @param  string|null  $anchor  the heading's own `id`, or null for the page-level
     *                               section before the first heading
     * @param  string  $title  the section's own heading text
     * @param  string  $headingPath  the ancestor headings, outermost first (§8.16.3)
     * @param  int  $position  document order within the page
     * @param  string  $headingMarkdown  the heading's Markdown line, which
     *                                   opens the section's knowledge text;
     *                                   empty for the page-level section
     * @param  RemovedCodePoints  $removed  what §8.24.9 removed from this
     *                                      section's text, as the walk finds it
     */
    public function __construct(
        private readonly ?string $anchor,
        private readonly string $title,
        private readonly string $headingPath,
        private readonly int $position,
        string $headingMarkdown = '',
        public readonly RemovedCodePoints $removed = new RemovedCodePoints,
    ) {
        if ($headingMarkdown !== '') {
            $this->blocks[] = $headingMarkdown;
        }
    }

    /** Add a text node's data, stopping at the cap. */
    public function append(string $text): void
    {
        if ($this->length >= SectionExtractor::MAX_CONTENT_CHARS) {
            return;
        }

        $this->chunks[] = $text;
        $this->length += strlen($text);
    }

    /** Add inline Markdown to the paragraph being gathered. */
    public function appendInline(string $markdown): void
    {
        $this->inline .= $markdown;
    }

    /**
     * Add whole Markdown blocks, closing the paragraph before them.
     *
     * @param  list<string>  $blocks
     */
    public function appendBlocks(array $blocks): void
    {
        $this->closeParagraph();

        foreach ($blocks as $block) {
            if ($block !== '') {
                $this->blocks[] = $block;
            }
        }
    }

    /**
     * Close the paragraph being gathered: the walk calls this when it leaves
     * a block element, so text either side of a `<div>` boundary stays in two
     * paragraphs, as the page shows it.
     */
    public function closeParagraph(MarkdownRenderer $renderer = new MarkdownRenderer): void
    {
        if ($this->inline === '') {
            return;
        }

        $paragraph = $renderer->paragraph($this->inline);
        $this->inline = '';

        if ($paragraph !== '') {
            $this->blocks[] = $paragraph;
        }
    }

    /**
     * Mint the immutable section, or null when there is nothing worth storing.
     *
     * The whitespace collapse happens **here**, once, over the joined string —
     * not per chunk, because a chunk boundary falls in the middle of a run of
     * whitespace as often as not and collapsing each side separately leaves the
     * run behind.
     */
    public function toSection(string $path, string $pageTitle, int $rank): ?Section
    {
        $content = implode('', $this->chunks);
        $content = str_replace(["\u{00A0}", "\u{200B}", "\u{FEFF}"], ' ', $content);
        $content = trim((string) preg_replace('/\s+/u', ' ', $content));
        $content = mb_substr($content, 0, SectionExtractor::MAX_CONTENT_CHARS);

        $this->closeParagraph();

        $section = new Section(
            path: $path,
            anchor: $this->anchor,
            title: $this->title,
            headingPath: $this->headingPath,
            pageTitle: $pageTitle,
            content: $content,
            rank: SearchRanking::clamp($rank),
            position: $this->position,
            markdown: implode("\n\n", $this->blocks),
            removedCodePoints: $this->removed->removed,
            flaggedCodePoints: $this->removed->flagged,
        );

        return $section->isEmpty() ? null : $section;
    }
}
