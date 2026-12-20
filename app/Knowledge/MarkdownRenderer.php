<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Knowledge;

use Dom\Element;
use Dom\Node;
use Dom\Text;

/**
 * §8.24.9's structure-preserving Markdown, from the DOM search extraction
 * already holds.
 *
 * The search text collapses whitespace, so a code block reaches an agent as
 * one line and a table as a run of words. This renders the same nodes again
 * with their structure: headings, paragraphs, lists, GFM tables, links,
 * images by alt text, admonitions as block quotes, and code blocks fenced with
 * their language and their whitespace exactly as published.
 *
 * It renders and nothing else. 🛑 It never fetches, never resolves a link and
 * never reads a file: links are written as the page wrote them, relative ones
 * relative, and resolved where search URLs are, at query time (§8.16.5). The
 * text it is given has already been through {@see InvisibleCodePoints}, so a
 * character this class emits is one a reviewer could see.
 *
 * Deliberately small. It covers what the five supported generators emit and
 * renders anything else as its text, because a converter that knew every
 * element would be a second HTML parser to maintain and a page losing its
 * styling is not a page losing its content.
 */
final class MarkdownRenderer
{
    /** Elements rendered whole as one Markdown block. */
    private const array BLOCKS = ['p', 'pre', 'ul', 'ol', 'table', 'blockquote', 'dl', 'hr', 'img', 'figure', 'details'];

    /**
     * Inline elements: their text stays in the paragraph around them. The
     * extractor's own list, for the same reason it gives there: breaking
     * inside `<em>auth</em>entication` would split one word into two.
     */
    private const array INLINE = [
        'a', 'abbr', 'b', 'bdi', 'bdo', 'cite', 'code', 'data', 'dfn', 'em',
        'i', 'kbd', 'mark', 'q', 'rp', 'rt', 'ruby', 's', 'samp', 'small',
        'span', 'strong', 'sub', 'sup', 'time', 'u', 'var', 'wbr', 'br', 'del', 'ins',
    ];

    /**
     * Line-number gutters, which are text in the DOM and not part of the code.
     * Sphinx and Material write `linenos`, Pygments' inline style `lineno`,
     * Prism `line-numbers-rows`.
     */
    private const array GUTTERS = ['linenos', 'lineno', 'linenodiv', 'line-numbers-rows'];

    /** Classes that name a code block's language, and the generators that write them. */
    private const string LANGUAGE_CLASS = '/(?:^|\s)(?:language|lang|highlight)-([A-Za-z0-9_+#.-]{1,40})(?:\s|$)/';

    /** Languages that mean "no particular language": written as a bare fence. */
    private const array NO_LANGUAGE = ['default', 'none', 'text', 'plain', 'plaintext', 'nohighlight', 'notranslate'];

    /**
     * Elements an enclosing render has already used, such as an admonition's
     * title, and that the walk below it skips. Kept here rather than removed
     * from the DOM: the extractor reads the same tree for search, and a
     * renderer that edited it would make the two disagree.
     *
     * @var list<Element>
     */
    private array $skipped = [];

    /**
     * 🛑 How deep the rendering may recurse before a subtree is written as its
     * plain text. The input is hostile, and a page nested a hundred thousand
     * elements deep would otherwise end the indexing worker on PHP's stack
     * limit. Real documentation nests a few dozen levels at most.
     */
    private const int MAX_DEPTH = 64;

    /** The current recursion depth; see {@see self::MAX_DEPTH}. */
    private int $depth = 0;

    /** Whether an element is inline, so its text joins the paragraph around it. */
    public function isInline(Element $element): bool
    {
        return in_array(strtolower($element->localName), self::INLINE, true);
    }

    /**
     * One element, rendered as the Markdown blocks it holds.
     *
     * @return list<string> blocks without surrounding blank lines; empty when
     *                      the element holds nothing to render
     */
    public function blocksOf(Element $element): array
    {
        if ($this->depth >= self::MAX_DEPTH) {
            return $this->nonEmpty([$this->paragraph($this->text($element->textContent ?? ''))]);
        }

        $this->depth++;

        try {
            return $this->blocksWithin($element);
        } finally {
            $this->depth--;
        }
    }

    /**
     * {@see self::blocksOf()}, below the depth check.
     *
     * @return list<string>
     */
    private function blocksWithin(Element $element): array
    {
        $name = strtolower($element->localName);

        if ($this->isAdmonition($element)) {
            return $this->nonEmpty([$this->admonition($element)]);
        }

        if (in_array($name, self::BLOCKS, true)) {
            return $this->nonEmpty([$this->block($element)]);
        }

        $level = self::headingLevel($element);

        if ($level !== null) {
            return $this->nonEmpty([$this->heading($element, $level)]);
        }

        return $this->blocks($element);
    }

    /**
     * A heading line: one `#` per level, so a section read on its own keeps
     * its place in the page, and the heading's text on one line.
     */
    public function heading(Element $heading, int $level): string
    {
        $text = $this->line($this->inlineChildren($heading));

        return $text === '' ? '' : str_repeat('#', max(1, min(6, $level))).' '.$text;
    }

    /**
     * A text node's data as paragraph text: whitespace collapsed and the
     * zero-width space dropped (see {@see InvisibleCodePoints}).
     */
    public function text(string $data): string
    {
        $data = str_replace(["\u{00A0}", InvisibleCodePoints::ZERO_WIDTH_SPACE], [' ', ''], $data);

        return (string) preg_replace('/[ \t\r\n\f]+/', ' ', $data);
    }

    /**
     * An inline element's Markdown, for the paragraph it sits in.
     */
    public function inline(Node $node): string
    {
        if ($node instanceof Text) {
            return $this->text($node->data);
        }

        if (! $node instanceof Element) {
            return '';
        }

        if ($this->depth >= self::MAX_DEPTH) {
            return $this->text($node->textContent ?? '');
        }

        $this->depth++;

        try {
            return $this->inlineWithin($node);
        } finally {
            $this->depth--;
        }
    }

    /** {@see self::inline()} for an element, below the depth check. */
    private function inlineWithin(Element $node): string
    {
        return match (strtolower($node->localName)) {
            'a' => $this->link($node),
            'code', 'kbd', 'samp' => $this->code($node->textContent ?? ''),
            'pre' => $this->code($this->codeText($node)),
            'strong', 'b' => $this->wrap('**', $this->inlineChildren($node)),
            'em', 'i', 'cite', 'dfn', 'var' => $this->wrap('*', $this->inlineChildren($node)),
            'del', 's' => $this->wrap('~~', $this->inlineChildren($node)),
            'br' => "\n",
            'img' => $this->image($node),
            default => $this->isInline($node)
                ? $this->inlineChildren($node)
                : ' '.$this->inlineChildren($node).' ',
        };
    }

    /**
     * A run of inline Markdown as a paragraph: spaces collapsed, line breaks
     * from `<br>` kept, and a line that would read as Markdown structure
     * escaped so it stays text.
     */
    public function paragraph(string $inline): string
    {
        $lines = [];

        foreach (explode("\n", $inline) as $line) {
            $line = trim((string) preg_replace('/ {2,}/', ' ', $line));

            if ($line !== '') {
                $lines[] = $this->escapeLeading($line);
            }
        }

        return implode("\n", $lines);
    }

    /**
     * The children of a container, as blocks: block children rendered whole,
     * and the text and inline elements between them gathered into paragraphs.
     *
     * @return list<string>
     */
    private function blocks(Node $parent): array
    {
        $out = [];
        $inline = '';

        $flush = function () use (&$out, &$inline): void {
            $paragraph = $this->paragraph($inline);
            $inline = '';

            if ($paragraph !== '') {
                $out[] = $paragraph;
            }
        };

        foreach ($parent->childNodes as $child) {
            if ($child instanceof Text) {
                $inline .= $this->text($child->data);

                continue;
            }

            if (! $child instanceof Element || in_array($child, $this->skipped, true)) {
                continue;
            }

            if ($this->isInline($child)) {
                $inline .= $this->inline($child);

                continue;
            }

            $flush();

            foreach ($this->blocksOf($child) as $block) {
                $out[] = $block;
            }
        }

        $flush();

        return $out;
    }

    /** One element from {@see self::BLOCKS}. */
    private function block(Element $element): string
    {
        return match (strtolower($element->localName)) {
            'p' => $this->paragraph($this->inlineChildren($element)),
            'pre' => $this->codeBlock($element),
            'ul', 'ol' => $this->listBlock($element),
            'table' => $this->table($element),
            'blockquote' => $this->quote($this->blocks($element)),
            'dl' => $this->definitions($element),
            'hr' => '---',
            'img' => $this->image($element),
            'details' => $this->details($element),
            default => implode("\n\n", $this->blocks($element)),
        };
    }

    /**
     * A fenced code block, its whitespace exactly as published.
     *
     * The fence is one backtick longer than the longest run inside the code,
     * so code that itself contains a fence (a Markdown tutorial does) cannot
     * close it early.
     */
    private function codeBlock(Element $pre): string
    {
        $code = $this->codeText($pre);

        // The HTML parser already drops one newline straight after `<pre>`;
        // a generator's trailing newline is not part of the code either.
        $code = rtrim($code, "\n");

        if (trim($code) === '') {
            return '';
        }

        $fence = str_repeat('`', max(3, $this->longestRun($code, '`') + 1));

        return $fence.$this->language($pre)."\n".$code."\n".$fence;
    }

    /**
     * A code element's text: text nodes as they are, `<br>` as a newline
     * (Docusaurus ends each line with one), and line-number gutters left out.
     */
    private function codeText(Node $node): string
    {
        $text = '';

        /** @var list<Node> $stack iterative, for the reason {@see self::MAX_DEPTH} gives */
        $stack = [];

        for ($child = $node->lastChild; $child !== null; $child = $child->previousSibling) {
            $stack[] = $child;
        }

        while ($stack !== []) {
            $child = array_pop($stack);

            if ($child instanceof Text) {
                $text .= str_replace(InvisibleCodePoints::ZERO_WIDTH_SPACE, '', $child->data);

                continue;
            }

            if (! $child instanceof Element || $this->isGutter($child)) {
                continue;
            }

            if (strtolower($child->localName) === 'br') {
                $text .= "\n";

                continue;
            }

            for ($grandchild = $child->lastChild; $grandchild !== null; $grandchild = $grandchild->previousSibling) {
                $stack[] = $grandchild;
            }
        }

        return $text;
    }

    /**
     * The language a code block declares, from the class the five generators
     * put on the `pre`, its `code`, or the wrapper around it (Sphinx writes
     * `highlight-python` two levels up), or Antora's `data-lang`.
     */
    private function language(Element $pre): string
    {
        $candidates = [$pre, $pre->querySelector('code'), $pre->parentElement, $pre->parentElement?->parentElement];

        foreach ($candidates as $candidate) {
            if (! $candidate instanceof Element) {
                continue;
            }

            $declared = trim($candidate->getAttribute('data-lang') ?? '');

            if ($declared === '' && preg_match(self::LANGUAGE_CLASS, ' '.($candidate->getAttribute('class') ?? '').' ', $match) === 1) {
                $declared = $match[1];
            }

            if ($declared !== '' && preg_match('/^[A-Za-z0-9_+#.-]{1,40}$/', $declared) === 1) {
                return in_array(strtolower($declared), self::NO_LANGUAGE, true) ? '' : strtolower($declared);
            }
        }

        return '';
    }

    /** An ordered or unordered list, nested lists indented under their item. */
    private function listBlock(Element $list): string
    {
        $ordered = strtolower($list->localName) === 'ol';
        $number = max(0, (int) ($list->getAttribute('start') ?? '1'));
        $items = [];

        foreach ($this->elementsOf($list) as $item) {
            if (strtolower($item->localName) !== 'li') {
                continue;
            }

            $marker = $ordered ? ($number++).'. ' : '- ';
            $blocks = $this->blocks($item);

            if ($blocks === []) {
                continue;
            }

            /*
             * A "tight" item — a line of text, perhaps with a nested list — is
             * joined by a single newline, as an author would write it; an item
             * holding two or more paragraphs or code blocks keeps the blank
             * lines between them.
             */
            $paragraphs = 0;

            foreach ($this->elementsOf($item) as $child) {
                if (in_array(strtolower($child->localName), ['p', 'pre', 'blockquote', 'table', 'dl'], true)) {
                    $paragraphs++;
                }
            }

            $body = implode($paragraphs >= 2 ? "\n\n" : "\n", $blocks);

            $items[] = $marker.$this->indent($body, strlen($marker));
        }

        return implode("\n", $items);
    }

    /**
     * A GFM table. The first row is the header, as GFM requires one. Merged
     * cells are flattened — a `colspan` becomes empty cells after its own —
     * and a note says so, since the table no longer says what the page did.
     */
    private function table(Element $table): string
    {
        /*
         * Sphinx and Material draw a code block with line numbers as a
         * two-cell table: gutter, then code. That is a code block, not data.
         */
        if ($table->querySelector('pre') !== null) {
            $code = [];

            foreach ($table->querySelectorAll('pre') as $pre) {
                if (! $this->insideGutter($pre, $table)) {
                    $code[] = $this->codeBlock($pre);
                }
            }

            return implode("\n\n", $this->nonEmpty($code));
        }

        $rows = [];
        $merged = false;
        $width = 0;

        foreach ($table->querySelectorAll('tr') as $row) {
            if ($row->closest('table') !== $table) {
                continue;
            }

            $cells = [];

            foreach ($this->elementsOf($row) as $cell) {
                $name = strtolower($cell->localName);

                if ($name !== 'td' && $name !== 'th') {
                    continue;
                }

                $text = str_replace(['|', "\n"], ['\|', ' '], $this->line(implode(' ', $this->blocks($cell))));
                $cells[] = $text;

                $span = (int) ($cell->getAttribute('colspan') ?? '1');

                for ($extra = 1; $extra < min($span, 64); $extra++) {
                    $cells[] = '';
                }

                if ($span > 1 || (int) ($cell->getAttribute('rowspan') ?? '1') > 1) {
                    $merged = true;
                }
            }

            if ($cells !== []) {
                $rows[] = $cells;
                $width = max($width, count($cells));
            }
        }

        if ($rows === []) {
            return '';
        }

        $line = static fn (array $cells): string => '| '.implode(' | ', array_pad($cells, $width, '')).' |';
        $out = [$line($rows[0]), '|'.str_repeat(' --- |', $width)];

        foreach (array_slice($rows, 1) as $cells) {
            $out[] = $line($cells);
        }

        $markdown = implode("\n", $out);

        return $merged ? $markdown."\n\n*Merged cells in this table were flattened.*" : $markdown;
    }

    /**
     * An admonition — Sphinx's and Material's `.admonition`, Docusaurus'
     * `.theme-admonition`, Antora's `.admonitionblock` — as a block quote led
     * by its title, which is how the generators' own Markdown writes one.
     */
    private function admonition(Element $element): string
    {
        $title = '';
        $titleElement = $element->querySelector('.admonition-title, summary, [class*="admonitionHeading"], .title');

        if ($titleElement instanceof Element) {
            $title = $this->line($this->inlineChildren($titleElement));
        }

        if ($title === '') {
            $icon = $element->querySelector('.icon [title]');
            $title = $icon instanceof Element ? trim($icon->getAttribute('title') ?? '') : '';
        }

        /*
         * Antora draws an admonition as a one-row table, icon then content;
         * the content cell is the admonition's body, and the icon is not.
         */
        $body = $element->querySelector('td.content') ?? $element;

        $this->skipped[] = $titleElement ?? $element;
        $blocks = $this->blocks($body);
        array_pop($this->skipped);

        if ($title !== '') {
            array_unshift($blocks, '**'.$title.'**');
        }

        return $this->quote($blocks);
    }

    /** A `<details>`: its summary in bold, then its content. */
    private function details(Element $details): string
    {
        $summary = null;

        foreach ($this->elementsOf($details) as $child) {
            if (strtolower($child->localName) === 'summary') {
                $summary = $child;

                break;
            }
        }

        $title = $summary instanceof Element ? $this->line($this->inlineChildren($summary)) : '';

        $this->skipped[] = $summary ?? $details;
        $blocks = $this->blocks($details);
        array_pop($this->skipped);

        if ($title !== '') {
            array_unshift($blocks, '**'.$title.'**');
        }

        return implode("\n\n", $blocks);
    }

    /**
     * A definition list: each term in bold, each definition after a `: `,
     * the definition-list syntax several Markdown dialects share. Sphinx
     * writes every documented function as one, so this is common.
     */
    private function definitions(Element $list): string
    {
        $out = [];

        foreach ($this->elementsOf($list) as $child) {
            $name = strtolower($child->localName);

            if ($name === 'dt') {
                $term = $this->line($this->inlineChildren($child));

                if ($term !== '') {
                    $out[] = '**'.$term.'**';
                }
            } elseif ($name === 'dd') {
                $body = implode("\n\n", $this->blocks($child));

                if ($body !== '') {
                    $out[] = ': '.$this->indent($body, 2);
                }
            } elseif ($name === 'div') {
                // HTML allows each term and definition wrapped in a `div`.
                $inner = $this->definitions($child);

                if ($inner !== '') {
                    $out[] = $inner;
                }
            }
        }

        return implode("\n\n", $out);
    }

    /**
     * Blocks as a block quote.
     *
     * @param  list<string>  $blocks
     */
    private function quote(array $blocks): string
    {
        if ($blocks === []) {
            return '';
        }

        $lines = [];

        foreach (explode("\n", implode("\n\n", $blocks)) as $line) {
            $lines[] = $line === '' ? '>' : '> '.$line;
        }

        return implode("\n", $lines);
    }

    /**
     * A link, written as the page wrote it.
     *
     * 🛑 Only a relative reference, a fragment, `http`, `https` or `mailto`
     * is kept as a link; anything else (`javascript:`, `data:`, `vbscript:`)
     * keeps its text and loses its target. An agent may follow a link it
     * reads, and a target the page could only have meant for a browser's
     * script engine is not one to hand it.
     */
    private function link(Element $anchor): string
    {
        $label = trim($this->inlineChildren($anchor));
        $href = trim($anchor->getAttribute('href') ?? '');

        if ($label === '') {
            return '';
        }

        if ($href === '' || ! $this->safeTarget($href)) {
            return $label;
        }

        return '['.$label.']('.$this->destination($href).')';
    }

    /** An image as its alt text and its source: `![alt](src)`. */
    private function image(Element $image): string
    {
        $alt = $this->line(str_replace(['[', ']'], ['\[', '\]'], $image->getAttribute('alt') ?? ''));
        $src = trim($image->getAttribute('src') ?? '');

        if ($src === '' || ! $this->safeTarget($src) || str_starts_with(strtolower($src), 'data:')) {
            return $alt === '' ? '' : $alt;
        }

        return '!['.$alt.']('.$this->destination($src).')';
    }

    /** Inline code, fenced by enough backticks to hold any it contains. */
    private function code(string $content): string
    {
        $content = trim((string) preg_replace('/\s+/', ' ', str_replace(InvisibleCodePoints::ZERO_WIDTH_SPACE, '', $content)));

        if ($content === '') {
            return '';
        }

        $fence = str_repeat('`', $this->longestRun($content, '`') + 1);
        $pad = str_starts_with($content, '`') || str_ends_with($content, '`') ? ' ' : '';

        return $fence.$pad.$content.$pad.$fence;
    }

    /** Emphasis markers around text, its surrounding spaces left outside them. */
    private function wrap(string $marker, string $inner): string
    {
        $trimmed = trim($inner);

        if ($trimmed === '') {
            return $inner;
        }

        $lead = $inner !== ltrim($inner) ? ' ' : '';
        $tail = $inner !== rtrim($inner) ? ' ' : '';

        return $lead.$marker.$trimmed.$marker.$tail;
    }

    /** The inline Markdown of an element's children, concatenated. */
    private function inlineChildren(Node $node): string
    {
        $out = '';

        foreach ($node->childNodes as $child) {
            if (! in_array($child, $this->skipped, true)) {
                $out .= $this->inline($child);
            }
        }

        return $out;
    }

    /** Text on one line: line breaks become spaces, runs of spaces one. */
    private function line(string $text): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $text));
    }

    /**
     * A backslash before a line's first character where it would otherwise
     * start a heading, quote, list item or fence — the paragraph's text is
     * the page's text, not structure the page did not have.
     */
    private function escapeLeading(string $line): string
    {
        if (preg_match('/^(?:#{1,6}(?:\s|$)|>|[-+*](?:\s|$)|\d{1,9}[.)](?:\s|$)|`{3}|~{3}|={3,}\s*$|-{3,}\s*$)/', $line) === 1) {
            return '\\'.$line;
        }

        return $line;
    }

    /** Every line after the first indented, for a list item or a definition. */
    private function indent(string $text, int $width): string
    {
        return str_replace("\n", "\n".str_repeat(' ', $width), $text);
    }

    /** A link destination, in angle brackets where a space or bracket would end it early. */
    private function destination(string $target): string
    {
        return preg_match('/[\s()<>]/', $target) === 1 ? '<'.str_replace(['<', '>'], ['%3C', '%3E'], $target).'>' : $target;
    }

    /** Whether a link target is one {@see self::link()} keeps. */
    private function safeTarget(string $target): bool
    {
        if (preg_match('/^([A-Za-z][A-Za-z0-9+.-]*):/', $target, $scheme) !== 1) {
            return true;
        }

        return in_array(strtolower($scheme[1]), ['http', 'https', 'mailto'], true);
    }

    /** Whether an element is one of the admonition containers the generators emit. */
    private function isAdmonition(Element $element): bool
    {
        $name = strtolower($element->localName);

        if ($name !== 'div' && $name !== 'aside' && $name !== 'details') {
            return false;
        }

        foreach (preg_split('/\s+/', $element->getAttribute('class') ?? '') ?: [] as $class) {
            if ($class === 'admonition' || $class === 'theme-admonition' || $class === 'admonitionblock') {
                return true;
            }
        }

        return false;
    }

    /** Whether an element is a line-number gutter. */
    private function isGutter(Element $element): bool
    {
        foreach (preg_split('/\s+/', $element->getAttribute('class') ?? '') ?: [] as $class) {
            if (in_array($class, self::GUTTERS, true) || str_starts_with($class, 'codeLineNumber')) {
                return true;
            }
        }

        return false;
    }

    /** Whether a node sits inside a gutter, below the given ancestor. */
    private function insideGutter(Element $node, Element $until): bool
    {
        for ($at = $node; $at instanceof Element && $at !== $until; $at = $at->parentElement) {
            if ($this->isGutter($at)) {
                return true;
            }
        }

        return false;
    }

    /**
     * An element's child elements, in order.
     *
     * 🛑 Not `Dom\Element::$children`: PHP 8.4, DocUp's floor (§11.1), has
     * no such property on the new DOM's elements, and 8.5 does — so code
     * written against it passes on a developer's machine and fails in CI.
     *
     * @return list<Element>
     */
    private function elementsOf(Node $node): array
    {
        $elements = [];

        foreach ($node->childNodes as $child) {
            if ($child instanceof Element) {
                $elements[] = $child;
            }
        }

        return $elements;
    }

    /** The longest run of one character in a string. */
    private function longestRun(string $text, string $character): int
    {
        preg_match_all('/'.preg_quote($character, '/').'+/', $text, $runs);

        return max([0, ...array_map('strlen', $runs[0])]);
    }

    /**
     * Drop empty blocks.
     *
     * @param  list<string>  $blocks
     * @return list<string>
     */
    private function nonEmpty(array $blocks): array
    {
        return array_values(array_filter($blocks, static fn (string $block): bool => $block !== ''));
    }

    /** `h1`…`h6`, or null. */
    public static function headingLevel(Element $element): ?int
    {
        $name = strtolower($element->localName);

        if (strlen($name) !== 2 || $name[0] !== 'h') {
            return null;
        }

        $level = (int) $name[1];

        return $level >= 1 && $level <= 6 ? $level : null;
    }
}
