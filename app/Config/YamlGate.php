<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Config;

/**
 * §8.4.9's hard caps, applied to the **bytes** before any parser runs.
 *
 * > "The system MUST parse configuration **outside any sandbox** under hard
 * > caps: ≤256 KiB, nesting depth ≤32, YAML aliases disabled, single
 * > document, validated against a published JSON Schema."
 *
 * 🛑 **The ordering is the whole defence, exactly as §8.9.6's is.** Every
 * check here is answered from a scan of the input with no structure built, so
 * a 200 MB file is refused in the time it takes to read its length. Move any
 * of this after the parse and the cap becomes a description of what the
 * parser already survived.
 *
 * 🛑 **Aliases are the parser's to refuse** (RM-594, RM-595), with
 * `Yaml::PARSE_EXCEPTION_ON_ALIAS`, which throws at the first alias before
 * expanding it. This scan used to refuse them by reading lines, and a line
 * cannot say whether it continues a wrapped scalar or begins a node: it let
 * an alias bomb through after a block scalar it misplaced, and refused a
 * command continued on the next line with `&& make html`. What stays here is
 * what must be decided before the parser allocates: size, depth and the
 * number of documents.
 */
final class YamlGate
{
    /**
     * Refuse the document, or return it unchanged.
     *
     * @throws ConfigRefused
     */
    public static function admit(string $yaml): string
    {
        return self::admitWithin($yaml, ConfigRejection::MAX_BYTES, ConfigRejection::MAX_DEPTH);
    }

    /**
     * {@see self::admit()} with other ceilings.
     *
     * 🛑 §8.23.2 holds an OpenAPI document to this same scan, "as §8.4.9 does
     * for configuration", with its own limits: 16 MiB and depth 128 rather
     * than 256 KiB and 32. One scanner, so a fix to its reading of YAML
     * reaches both. The refusals are still {@see ConfigRefused}; the OpenAPI
     * ingest translates them into its own stable identifiers.
     *
     * @param  int  $maxBytes  the most bytes the document may hold
     * @param  int  $maxDepth  the deepest the document may nest
     *
     * @throws ConfigRefused
     */
    public static function admitWithin(string $yaml, int $maxBytes, int $maxDepth): string
    {
        // 1. Size. First because it is the only check whose cost does not
        //    depend on the size of the input.
        if (strlen($yaml) > $maxBytes) {
            throw ConfigRefused::of(
                ConfigRejection::TooLarge,
                strlen($yaml).' bytes, limit '.$maxBytes,
            );
        }

        // 2. One linear pass for document separators and depth. Aliases are
        //    refused by the parser (RM-594).
        self::scan($yaml, $maxDepth);

        return $yaml;
    }

    /**
     * The single pass.
     *
     * @throws ConfigRefused
     */
    private static function scan(string $yaml, int $maxDepth): void
    {
        // Only the three line breaks YAML has (RM-595): `\R` also split on a byte inside a multi-byte letter.
        $lines = preg_split('/\r\n|\n|\r/', $yaml);

        if ($lines === false) {
            throw ConfigRefused::of(ConfigRejection::Unparseable, 'the file is not valid text');
        }

        $documents = 0;
        $indents = [];          // the monotonic stack of block indent levels
        $deepest = 0;
        $blockScalarIndent = null;   // inside a `|` or `>` literal, and at what indent

        foreach ($lines as $number => $line) {
            $content = ltrim($line, " \t");
            $indent = strlen($line) - strlen($content);

            /*
             * A literal or folded block scalar's body is TEXT, not structure.
             * Counting its indentation as nesting would refuse a legitimate
             * file whose `build.jobs` holds a shell script with deeply
             * indented conditionals — which is a real shape, not a contrived
             * one, and failing it would be the kind of false refusal that
             * makes people patch the check out.
             */
            if ($blockScalarIndent !== null) {
                if ($content === '' || $indent > $blockScalarIndent) {
                    continue;
                }

                $blockScalarIndent = null;
            }

            if ($content === '' || str_starts_with($content, '#')) {
                continue;
            }

            /*
             * §8.4.9: "single document".
             *
             * 🛑 A leading `---` is idiomatic and allowed; what is refused is
             * a separator that opens a document after something has already
             * been in one. Counting separators alone would accept
             * `a: 1` / `---` / `b: 2` — two documents with one separator,
             * which is exactly the case that matters, because the second
             * document's keys would never be seen by anything.
             */
            if ($content === '---' || str_starts_with($content, '--- ')) {
                $documents++;

                if ($documents > 1 || $indents !== []) {
                    throw ConfigRefused::of(
                        ConfigRejection::MultipleDocuments,
                        'line '.($number + 1),
                    );
                }

                continue;
            }

            while ($indents !== [] && $indent <= end($indents)) {
                array_pop($indents);
            }

            $indents[] = $indent;

            $inspection = self::inspectLine($content);

            $deepest = max($deepest, count($indents) + $inspection['flow'] + $inspection['inline']);

            if ($deepest > $maxDepth) {
                throw ConfigRefused::of(
                    ConfigRejection::TooDeep,
                    'depth '.$deepest.' at line '.($number + 1).', limit '.$maxDepth,
                );
            }

            if ($inspection['block_scalar']) {
                $blockScalarIndent = $indent;
            }
        }
    }

    /**
     * One line, outside any block scalar.
     *
     * Returns the deepest flow nesting reached on the line, how many inline
     * sequence indicators precede the first real node (`- - - x` is three
     * levels on one line), and whether the line opens a block scalar.
     *
     * @return array{flow: int, inline: int, block_scalar: bool}
     */
    private static function inspectLine(string $content): array
    {
        $length = strlen($content);
        $flow = 0;
        $maxFlow = 0;
        $inline = 0;
        $countingInline = true;
        $blockScalar = false;

        for ($i = 0; $i < $length; $i++) {
            $char = $content[$i];

            if ($char === ' ' || $char === "\t") {
                continue;
            }

            if ($char === '#' && ($i === 0 || $content[$i - 1] === ' ' || $content[$i - 1] === "\t")) {
                break;      // a comment: nothing after it is structure
            }

            if ($char === "'" || $char === '"') {
                $i = self::skipQuoted($content, $i, $char);
                $countingInline = false;

                continue;
            }

            /*
             * 🛑 Aliases are the parser's to refuse, not this scan's (RM-594,
             * RM-595): it is told to with Yaml::PARSE_EXCEPTION_ON_ALIAS. A
             * line scan cannot know whether a line continues a wrapped scalar
             * or begins a node: it let an alias bomb through after a block
             * scalar it misplaced, and refused `&& make html` continuing a
             * command as an anchor. Size, depth and document count stay here,
             * where they are decided before the parser allocates anything.
             */

            if ($char === '[' || $char === '{') {
                $flow++;
                $maxFlow = max($maxFlow, $flow);
                $countingInline = false;

                continue;
            }

            if ($char === ']' || $char === '}') {
                $flow = max(0, $flow - 1);

                continue;
            }

            if ($char === ',' && $flow > 0) {

                continue;
            }

            if ($char === '-' && $flow === 0 && (($content[$i + 1] ?? ' ') === ' ')) {
                // A block sequence indicator. Several on one line are several
                // levels of nesting, which is the one way a single line can
                // deepen the block structure.
                if ($countingInline) {
                    $inline++;
                }

                continue;
            }

            if ($char === ':' && (($content[$i + 1] ?? ' ') === ' ' || $i === $length - 1)) {
                $countingInline = false;

                continue;
            }

            if (($char === '|' || $char === '>') && self::opensBlockScalar($content, $i)) {
                $blockScalar = true;

                break;
            }
            $countingInline = false;
        }

        return ['flow' => $maxFlow, 'inline' => $inline, 'block_scalar' => $blockScalar];
    }

    /**
     * Is this `|` or `>` a block-scalar indicator rather than a character in
     * a scalar?
     *
     * It is one only at the end of the line, optionally followed by a chomping
     * or indentation indicator — `|`, `|-`, `>+`, `|2`. A `|` in the middle of
     * `make html | tee log` is not one, and treating it as one would swallow
     * the rest of the file.
     */
    private static function opensBlockScalar(string $content, int $position): bool
    {
        $rest = trim(substr($content, $position + 1));

        return $rest === '' || preg_match('/^[+-]?\d?[+-]?$/', $rest) === 1;
    }

    /**
     * Skip a quoted scalar, returning the index of its closing quote.
     *
     * Single quotes escape by doubling (`''`); double quotes escape with a
     * backslash. Getting this wrong in either direction matters: treat a
     * closing quote as an opening one and the rest of the file is "inside a
     * string", and its depth goes unmeasured.
     */
    private static function skipQuoted(string $content, int $start, string $quote): int
    {
        $length = strlen($content);

        for ($i = $start + 1; $i < $length; $i++) {
            if ($quote === '"' && $content[$i] === '\\') {
                $i++;

                continue;
            }

            if ($content[$i] !== $quote) {
                continue;
            }

            if ($quote === "'" && ($content[$i + 1] ?? '') === "'") {
                $i++;

                continue;
            }

            return $i;
        }

        // Unterminated. The parser will say so with a line number; returning
        // the end of the line here just stops this scan from looping.
        return $length - 1;
    }

    /**
     * The exact depth of the parsed structure.
     *
     * Belt and braces to {@see scan()}'s lexical estimate, which is
     * deliberately conservative and can only over-count. This runs on a value
     * that is already known to be under 256 KiB with no aliases, so it cannot
     * be made to recurse further than the document actually nests.
     */
    public static function depthOf(mixed $value, int $depth = 1): int
    {
        if (! is_array($value) || $value === []) {
            return $depth;
        }

        $deepest = $depth;

        foreach ($value as $child) {
            $deepest = max($deepest, self::depthOf($child, $depth + 1));
        }

        return $deepest;
    }
}
