<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Docs;

/**
 * The `.docup.yaml` reference, rendered from the schema that enforces it.
 *
 * 🛑 **Generated, because a hand-written reference is a second contract.**
 * §8.1.11 makes `.docup.yaml` one of three independently versioned public
 * contracts and §8.4.2 makes `resources/schema/docup-yaml-v1.schema.json`
 * **the** statement of it — "the application validates against this exact
 * document rather than against a PHP reimplementation of it, so that the
 * schema an editor offers completion from and the schema a build is refused
 * by cannot drift apart". A reference page maintained by hand would be
 * exactly the third copy that argument rejects, and the one an author
 * actually reads.
 *
 * So the page is rendered from the schema, committed so it is readable
 * without running anything, and re-rendered and compared by a test. Adding a
 * key to the schema and not to the page is a failing build rather than a
 * documentation gap nobody files.
 *
 * Two kinds of text live in the schema, and only one is rendered. Each key's
 * `description` is written for an author: what the key does, in the words an
 * editor's tooltip and this page both show. The maintainers' reasoning, with
 * its specification citations, is in `$comment`, which JSON Schema reserves
 * for exactly that and which this renderer never reads (RM-349). The
 * specification is not published, so a citation on this page would be a
 * reference nobody reading it can follow.
 *
 * Every key is one entry, headed with its full dotted path, in the order of
 * the file's own structure: the page is looked up from a build error that
 * names `build.jobs.post_checkout`, not read from the top.
 */
final class SchemaReference
{
    /**
     * Render the whole reference body.
     *
     * @param  array<string, mixed>  $schema  the decoded JSON Schema
     */
    public static function render(array $schema): string
    {
        $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
        $required = is_array($schema['required'] ?? null) ? $schema['required'] : [];
        $definitions = is_array($schema['$defs'] ?? null) ? $schema['$defs'] : [];

        $out = [];

        foreach ($properties as $name => $definition) {
            if (! is_string($name) || ! is_array($definition)) {
                continue;
            }

            array_push($out, ...self::entry($name, $definition, in_array($name, $required, true), 2, $definitions));
        }

        return rtrim(implode("\n", $out));
    }

    /**
     * One key's entry, then an entry for each key nested inside it.
     *
     * Top-level keys are second-level headings and every nested key a
     * third-level one, whatever its depth. The dotted path in the heading
     * already says where a key sits, and a tree five headings deep is one a
     * reader scrolls past.
     *
     * @param  array<string, mixed>  $definition
     * @param  array<array-key, mixed>  $definitions  the schema's `$defs`
     * @return list<string> the entry's lines
     */
    private static function entry(string $path, array $definition, bool $required, int $level, array $definitions): array
    {
        $lines = [str_repeat('#', $level).' `'.$path.'`', ''];

        $description = self::description($definition, $definitions);

        if ($description !== '') {
            $lines[] = $description;
            $lines[] = '';
        }

        $items = is_array($definition['items'] ?? null) ? $definition['items'] : [];

        if (is_string($items['description'] ?? null) && $items['description'] !== '') {
            $lines[] = 'Each entry is '.lcfirst(self::prose($items['description']));
            $lines[] = '';
        }

        $children = self::children($definition);

        /*
         * An object whose keys each have an entry of their own gets no
         * facts table: "accepts an object" above a list of that object's
         * keys says nothing the list does not.
         */
        if ($children === []) {
            $accepts = self::accepts($definition);
            $default = array_key_exists('default', $definition) ? '`'.self::scalar($definition['default']).'`' : 'None';

            $lines[] = '| Accepts | Default | Required |';
            $lines[] = '|---|---|---|';
            $lines[] = '| '.self::cell($accepts === '' ? 'An object' : ucfirst($accepts)).' | '.$default.' | '.($required ? 'Yes' : 'No').' |';
            $lines[] = '';
        }

        // A key that points at a shared definition takes that definition's
        // limits as well as its own.
        $ref = $definition['$ref'] ?? null;
        $shared = is_string($ref) && is_array($definitions[substr($ref, strlen('#/$defs/'))] ?? null) ? $definitions[substr($ref, strlen('#/$defs/'))] : [];
        $limits = self::limits([...$shared, ...$definition]);

        if ($limits !== '') {
            $lines[] = $limits;
            $lines[] = '';
        }

        foreach ($children as [$name, $child, $childRequired]) {
            array_push($lines, ...self::entry($path.$name, $child, $childRequired, 3, $definitions));
        }

        return $lines;
    }

    /**
     * The keys nested in a definition, each with the path suffix it adds.
     *
     * An array of objects contributes its items' keys as `path[].key`, and a
     * `oneOf` over object shapes contributes the keys of every shape, which is
     * how `python.install`'s two entry forms both get entries.
     *
     * @param  array<string, mixed>  $definition
     * @return list<array{string, array<string, mixed>, bool}> suffix, definition, required
     */
    private static function children(array $definition): array
    {
        $children = [];
        $shapes = [['.', $definition]];

        if (is_array($definition['items'] ?? null)) {
            $shapes[] = ['[].', $definition['items']];

            foreach (is_array($definition['items']['oneOf'] ?? null) ? $definition['items']['oneOf'] : [] as $shape) {
                if (is_array($shape)) {
                    $shapes[] = ['[].', $shape];
                }
            }
        }

        foreach ($shapes as [$joint, $shape]) {
            $properties = is_array($shape['properties'] ?? null) ? $shape['properties'] : [];
            $required = is_array($shape['required'] ?? null) ? $shape['required'] : [];

            foreach ($properties as $name => $child) {
                if (is_string($name) && is_array($child)) {
                    /** @var array<string, mixed> $child */
                    $children[] = [$joint.$name, $child, in_array($name, $required, true)];
                }
            }
        }

        return $children;
    }

    /**
     * The key's own description, or the shared definition's it points at.
     *
     * @param  array<string, mixed>  $definition
     * @param  array<array-key, mixed>  $definitions
     */
    private static function description(array $definition, array $definitions): string
    {
        $own = $definition['description'] ?? null;

        if (is_string($own) && $own !== '') {
            return self::prose($own);
        }

        $ref = $definition['$ref'] ?? null;
        $name = is_string($ref) ? substr($ref, strlen('#/$defs/')) : '';
        $shared = is_array($definitions[$name] ?? null) ? $definitions[$name] : [];

        return is_string($shared['description'] ?? null) ? self::prose($shared['description']) : '';
    }

    /**
     * What a value may be, as a phrase: "a boolean", "one of `a`, `b`".
     *
     * @param  array<array-key, mixed>  $definition
     */
    private static function accepts(array $definition): string
    {
        if (array_key_exists('const', $definition)) {
            return '`'.self::scalar($definition['const']).'`';
        }

        if (is_array($definition['enum'] ?? null)) {
            return 'one of '.implode(', ', array_map(
                static fn (mixed $value): string => '`'.self::scalar($value).'`',
                $definition['enum'],
            ));
        }

        $ref = $definition['$ref'] ?? null;

        if ($ref === '#/$defs/repositoryPath') {
            return 'a path from the repository\'s root';
        }

        if ($ref === '#/$defs/commandList') {
            return 'a list of shell commands';
        }

        if (is_array($definition['oneOf'] ?? null)) {
            $forms = [];

            foreach ($definition['oneOf'] as $form) {
                if (is_array($form)) {
                    $forms[] = self::accepts($form);
                }
            }

            return implode(', or ', array_filter($forms, static fn (string $form): bool => $form !== ''));
        }

        $type = $definition['type'] ?? null;

        if (is_array($type)) {
            return implode(' or ', array_map(
                static fn (mixed $one): string => self::article((string) $one),
                $type,
            ));
        }

        if ($type === 'array') {
            $items = is_array($definition['items'] ?? null) ? $definition['items'] : [];

            return 'a list'.self::plural($items);
        }

        if ($type === 'object' && is_array($definition['additionalProperties'] ?? null)) {
            return 'a map of keys to '.self::plural($definition['additionalProperties'], bare: true);
        }

        return is_string($type) ? self::article($type) : '';
    }

    /**
     * "of strings", "of paths from the repository's root": a list's items.
     *
     * @param  array<array-key, mixed>  $items
     * @param  bool  $bare  without the leading "of", for "a map of keys to integers"
     */
    private static function plural(array $items, bool $bare = false): string
    {
        $inner = self::accepts($items);

        if ($inner === '') {
            return '';
        }

        // "a list of a string" is how a generated page announces that it was
        // generated, so the article becomes a plural.
        $phrase = match (true) {
            str_starts_with($inner, 'a path from') => 'paths from the repository\'s root',
            str_starts_with($inner, 'a string') => 'strings',
            str_starts_with($inner, 'an integer') => 'integers',
            str_starts_with($inner, 'an object or a string') => 'objects or strings',
            str_starts_with($inner, 'an object') => 'objects',
            str_starts_with($inner, 'one of ') => substr($inner, strlen('one of ')),
            default => 'entries, each '.$inner,
        };

        return $bare ? $phrase : ' of '.$phrase;
    }

    /**
     * The limits a value must stay within, as one sentence, or nothing.
     *
     * @param  array<array-key, mixed>  $definition
     */
    private static function limits(array $definition): string
    {
        $limits = [];

        if (isset($definition['minItems']) && is_int($definition['minItems']) && $definition['minItems'] > 0) {
            $limits[] = 'at least '.$definition['minItems'].' '.($definition['minItems'] === 1 ? 'entry' : 'entries');
        }

        if (isset($definition['maxItems']) && is_int($definition['maxItems'])) {
            $limits[] = 'at most '.$definition['maxItems'].' entries';
        }

        if (isset($definition['maxProperties']) && is_int($definition['maxProperties'])) {
            $limits[] = 'at most '.$definition['maxProperties'].' keys';
        }

        if (isset($definition['maxLength']) && is_int($definition['maxLength'])) {
            $limits[] = 'at most '.$definition['maxLength'].' characters';
        }

        $items = is_array($definition['items'] ?? null) ? $definition['items'] : [];

        if (isset($items['maxLength']) && is_int($items['maxLength'])) {
            $limits[] = 'each entry at most '.$items['maxLength'].' characters';
        }

        $values = is_array($definition['additionalProperties'] ?? null) ? $definition['additionalProperties'] : [];

        if (isset($values['minimum'], $values['maximum']) && is_int($values['minimum']) && is_int($values['maximum'])) {
            $limits[] = 'each value from '.$values['minimum'].' to '.$values['maximum'];
        }

        return $limits === [] ? '' : 'Limits: '.implode(', ', $limits).'.';
    }

    /** `a` or `an`, so a generated sentence reads like a written one. */
    private static function article(string $noun): string
    {
        return (str_contains('aeiou', substr($noun, 0, 1)) ? 'an ' : 'a ').$noun;
    }

    /**
     * A schema description, as Markdown prose.
     *
     * The descriptions are written for authors and carry no citation. If one
     * ever does, it is removed here rather than published: a `§8.4.2` on this
     * page is a reference to a document its reader cannot open.
     */
    private static function prose(string $description): string
    {
        return trim((string) preg_replace('/\s*\((?:§|SPEC )\s?\d[\d.]*(?:,\s*(?:§|SPEC )\s?\d[\d.]*)*\)/u', '', $description));
    }

    private static function cell(string $text): string
    {
        return str_replace('|', '\\|', $text);
    }

    private static function scalar(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        return is_scalar($value) ? (string) $value : '';
    }
}
