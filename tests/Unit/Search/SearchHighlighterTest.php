<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Unit\Search;

use App\Http\Controllers\Serving\SearchController;
use App\Search\QueryParser;
use App\Search\SearchHighlighter;
use App\Search\SearchResult;
use App\Search\SearchUrls;
use App\Search\SectionExtractor;
use PHPUnit\Framework\TestCase;

/**
 * 🛑 §17's Phase 30 "result highlighting", and the one property that makes it
 * safe to ship.
 *
 * The highlighter emits `{text, mark}` **segments**, never offsets and never
 * markup, and both of those are decisions with a reason:
 *
 * - **Not offsets**, because PHP counts code points and JavaScript counts
 *   UTF-16 code units. An offset of 12 into a string containing an emoji means
 *   two different positions in the two languages, so a correct server and a
 *   correct client would disagree — and only for readers whose language has
 *   characters outside the BMP.
 * - **Not markup**, because a pre-escaped HTML string in a field called
 *   `excerpt` moves an escaping obligation into something that looks like text.
 *   Every consumer then has to know not to escape it again, and the one that
 *   forgets is an XSS.
 *
 * So the governing assertion in this file, made several ways, is that
 * concatenating the segments reproduces the source text **exactly**. If that
 * holds, nothing was inserted, nothing was dropped, and the marks are the only
 * information added.
 */
final class SearchHighlighterTest extends TestCase
{
    private SearchHighlighter $highlighter;

    private QueryParser $parser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->highlighter = new SearchHighlighter;
        $this->parser = new QueryParser;
    }

    /**
     * 🛑 The segments spell the excerpt, and the excerpt is derived from them.
     *
     * {@see SearchUrls} computes the plain `excerpt` field with
     * {@see SearchResult::textOf()} rather than independently, so these two can
     * never disagree about what the excerpt says. This asserts the property
     * that makes that derivation sound.
     */
    public function test_the_segments_spell_the_excerpt(): void
    {
        $content = 'The resolver matches a host and then a path, in that order.';

        $segments = $this->highlighter->excerpt($content, $this->parser->parse('resolver'));

        $this->assertSame($content, SearchResult::textOf($segments));
        $this->assertSame(['resolver'], $this->marked($segments));
    }

    /**
     * 🛑 Nothing is inserted into the text, however hostile the text is.
     *
     * The content here is a stored document's own bytes — §8.5 treats built
     * documentation as attacker-controlled — and it arrives at the highlighter
     * as plain text. The assertion is that it leaves as the same plain text,
     * split: no entity encoding, no `<mark>`, no stripping. Escaping is the
     * JSON encoder's job (`JSON_HEX_TAG` in
     * {@see SearchController}) and doing it twice
     * is how `&amp;lt;` reaches a reader's screen.
     */
    public function test_no_markup_is_emitted_and_nothing_is_escaped(): void
    {
        $content = 'Call <script>alert("x")</script> to break the needle & run.';

        $segments = $this->highlighter->excerpt($content, $this->parser->parse('needle'));

        $this->assertSame($content, SearchResult::textOf($segments));

        foreach ($segments as $segment) {
            $this->assertStringNotContainsString('<mark', $segment['text']);
            $this->assertStringNotContainsString('&amp;', $segment['text']);
            $this->assertStringNotContainsString('&lt;', $segment['text']);
        }

        $this->assertSame(['needle'], $this->marked($segments));
    }

    /** A match is found whatever case the reader typed. */
    public function test_a_term_is_marked_case_insensitively(): void
    {
        $segments = $this->highlighter->excerpt(
            'The Resolver is not the RESOLVER you are looking for.',
            $this->parser->parse('resolver'),
        );

        /*
         * 🛑 Both occurrences, and in the **document's** casing rather than the
         * query's. A highlighter that echoed the query's spelling would rewrite
         * the document into the reader's typing, which is a small lie that
         * accumulates: the excerpt would stop being quotable.
         */
        $this->assertSame(['Resolver', 'RESOLVER'], $this->marked($segments));
    }

    /**
     * 🛑 A phrase is marked as one unit.
     *
     * §8.16.12's syntax makes `"two words"` a phrase, and {@see QueryParser}
     * hands it over whole. Marking the two words separately would show the
     * reader two matches where the engine found one.
     */
    public function test_a_phrase_is_marked_as_one_run(): void
    {
        $segments = $this->highlighter->excerpt(
            'Use the routing snapshot, not a routing query.',
            $this->parser->parse('"routing snapshot"'),
        );

        $this->assertSame(['routing snapshot'], $this->marked($segments));
    }

    /**
     * 🛑 Overlapping tokens are marked once, longest first.
     *
     * `search searching` produces two terms, one a prefix of the other. Marking
     * both would nest or duplicate a range, and the segment list has no way to
     * express a nested mark — so the longer token wins and the shorter one is
     * dropped where it overlaps. The ordering in
     * {@see SearchHighlighter::rangesIn()} is what makes that deterministic
     * rather than dependent on the order the reader typed.
     */
    public function test_overlapping_tokens_are_marked_once(): void
    {
        $segments = $this->highlighter->excerpt(
            'While searching the index.',
            $this->parser->parse('search searching'),
        );

        $this->assertSame(['searching'], $this->marked($segments));
        $this->assertSame('While searching the index.', SearchResult::textOf($segments));
    }

    /**
     * 🛑 A multibyte match is marked on code-point boundaries.
     *
     * The whole reason for segments rather than offsets, asserted on text that
     * would expose the mistake: if the window or the mark were computed in
     * bytes, the marked segment would be mojibake and the reproduction
     * assertion would fail.
     */
    public function test_a_multibyte_match_is_marked_on_code_point_boundaries(): void
    {
        $content = '日本語のドキュメントは検索できます。絵文字も 🔍 だいじょうぶ。';

        $segments = $this->highlighter->excerpt($content, $this->parser->parse('検索'));

        $this->assertSame($content, SearchResult::textOf($segments));
        $this->assertSame(['検索'], $this->marked($segments));
    }

    /**
     * 🛑 A query that matches nothing still produces a readable excerpt.
     *
     * §8.16.12's degradation rule, applied to the display layer: the engine
     * matched this document on something — a stem, a different field, a phrase
     * the extractor normalised — so "no mark" is an ordinary outcome and not an
     * error. An empty excerpt would turn a correct result into one that looks
     * broken.
     */
    public function test_a_query_that_matches_nothing_still_yields_an_excerpt(): void
    {
        $content = 'A paragraph with nothing in common with the query at all.';

        $segments = $this->highlighter->excerpt($content, $this->parser->parse('elephant'));

        $this->assertSame($content, SearchResult::textOf($segments));
        $this->assertSame([], $this->marked($segments));
    }

    /**
     * 🛑 Whitespace is collapsed before the window is measured.
     *
     * A real generated document is indented, so {@see SectionExtractor}
     * stores runs of newlines and spaces. Without collapsing, a
     * 200-character window is mostly indentation — and the failure mode is
     * nastier than it looks: the offsets are *correct* while appearing wrong,
     * so the bug reads as a highlighting fault rather than a whitespace one.
     */
    public function test_whitespace_is_collapsed_before_the_window_is_measured(): void
    {
        $content = "  The\n\n   needle   is\tburied\n\nin indentation.  ";

        $segments = $this->highlighter->excerpt($content, $this->parser->parse('needle'));

        $this->assertSame(
            'The needle is buried in indentation.',
            SearchResult::textOf($segments),
        );
        $this->assertSame(['needle'], $this->marked($segments));
    }

    /**
     * 🛑 The window is bounded and it contains the match.
     *
     * Both halves matter. A bounded window that does not contain the match is
     * the obvious bug — a reader is shown the start of a page and told it
     * matched. An unbounded window that does contain it is the subtle one: the
     * response grows with the document, and a result set of ten long sections
     * is a payload nobody budgeted for.
     */
    public function test_the_window_is_bounded_and_contains_the_match(): void
    {
        $content = str_repeat('filler words here. ', 80).'the needle appears late. '
            .str_repeat('more filler after it. ', 80);

        $segments = $this->highlighter->excerpt($content, $this->parser->parse('needle'));

        $text = SearchResult::textOf($segments);

        $this->assertSame(['needle'], $this->marked($segments));

        /*
         * Two ellipsis characters are added — one at each end — and they are
         * text rather than a flag, so they count towards the length a consumer
         * renders. The bound is the window plus those two.
         */
        $this->assertLessThanOrEqual(
            SearchHighlighter::EXCERPT_LENGTH + 2,
            mb_strlen($text),
            'the excerpt is bounded: '.mb_strlen($text).' characters',
        );

        $this->assertStringStartsWith('…', $text, 'a truncated excerpt says so at both ends');
        $this->assertStringEndsWith('…', $text);
    }

    /**
     * 🛑 The number of marks is capped.
     *
     * A reader who searches for `the` on a long section would otherwise get
     * several hundred segments for one result, which costs more to transfer
     * than the text does and renders as a solid block of highlight. The cap is
     * {@see SearchHighlighter::MAX_MARKS}; the excerpt window keeps it far
     * below that in practice, and this asserts the bound rather than the
     * practice.
     */
    /**
     * 🛑 Every word in the excerpt is marked, however often another occurs
     * later. The longest word was marked first across the whole section and
     * spent every mark outside the excerpt, so `redis` in it went unmarked
     * (RM-796, B28-16).
     */
    public function test_each_word_in_the_excerpt_is_marked_however_often_another_occurs_later(): void
    {
        $content = 'Set redis configuration here. '.str_repeat('Then the configuration again. ', 60);
        $segments = $this->highlighter->excerpt($content, $this->parser->parse('redis configuration'));

        $marked = array_map(static fn (array $segment): string => mb_strtolower($segment['text']), array_values(array_filter($segments, static fn (array $segment): bool => $segment['mark'])));

        $this->assertContains('redis', $marked, 'a word in the excerpt went unmarked');
        $this->assertContains('configuration', $marked);
    }

    public function test_the_number_of_marks_is_capped(): void
    {
        $segments = $this->highlighter->excerpt(
            str_repeat('needle ', 400),
            $this->parser->parse('needle'),
        );

        $this->assertLessThanOrEqual(SearchHighlighter::MAX_MARKS, count($this->marked($segments)));
        $this->assertNotSame([], $this->marked($segments));

        /*
         * The cap itself, through title(), which has no window: a 200-
         * character excerpt holds at most 29 matches, below the cap, so the
         * excerpt alone passed with MAX_MARKS deleted (RM-768, B68-9).
         */
        $title = $this->highlighter->title(trim(str_repeat('needle ', 100)), $this->parser->parse('needle'));

        $this->assertCount(SearchHighlighter::MAX_MARKS, $this->marked($title), 'a title with 100 matches is marked exactly MAX_MARKS times');
    }

    /**
     * 🛑 A title is marked but never windowed and never elided.
     *
     * A title is short by construction and it is the result's own identity, so
     * truncating it to fit a 200-character window would be a loss with no
     * saving. The absence of an ellipsis is the assertion that `title()` and
     * `excerpt()` have genuinely different jobs rather than one calling the
     * other.
     */
    public function test_a_title_is_marked_without_being_windowed(): void
    {
        $title = 'Configuring the needle, at length, in a title that is deliberately rather long '
            .'so that any window applied to it would have to cut it short somewhere.';

        $segments = $this->highlighter->title($title, $this->parser->parse('needle'));

        $this->assertSame($title, SearchResult::textOf($segments));
        $this->assertSame(['needle'], $this->marked($segments));
        $this->assertStringNotContainsString('…', SearchResult::textOf($segments));
    }

    /** Empty input is no segments, not a segment of nothing. */
    public function test_empty_text_yields_no_segments(): void
    {
        $query = $this->parser->parse('needle');

        $this->assertSame([], $this->highlighter->excerpt('', $query));
        $this->assertSame([], $this->highlighter->excerpt("   \n  ", $query));
        $this->assertSame([], $this->highlighter->title('', $query));
    }

    /**
     * 🛑 A scope filter is not a term, so it is not highlighted.
     *
     * `project:docs needle` carries one searchable token. Highlighting `docs`
     * would mark a word the reader did not ask to find — and worse, it would
     * mark it in every result from a project whose slug happened to appear in
     * the prose.
     */
    public function test_a_scope_filter_is_not_highlighted(): void
    {
        $segments = $this->highlighter->excerpt(
            'The docs project contains the needle somewhere.',
            $this->parser->parse('project:docs needle'),
        );

        $this->assertSame(['needle'], $this->marked($segments));
    }

    /**
     * The text of every marked segment, in order.
     *
     * @param  list<array{text: string, mark: bool}>  $segments
     * @return list<string>
     */
    private function marked(array $segments): array
    {
        return array_values(array_map(
            static fn (array $segment): string => $segment['text'],
            array_filter($segments, static fn (array $segment): bool => $segment['mark']),
        ));
    }
}
