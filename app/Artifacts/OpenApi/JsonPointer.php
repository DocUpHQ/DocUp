<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Artifacts\OpenApi;

/**
 * RFC 6901 JSON pointers over a decoded document, where an object is a
 * `stdClass` and an array is a list.
 *
 * Objects stay `stdClass` throughout the OpenAPI ingest, rather than PHP
 * arrays, because an array cannot tell `{}` from `[]` or a map keyed `0`, `1`
 * from a list. Both renderers read the difference.
 */
final class JsonPointer
{
    /**
     * The reference tokens of a pointer, unescaped.
     *
     * @param  string  $pointer  `''` for the whole document, or `/a/b`
     * @return list<string>
     *
     * @throws \InvalidArgumentException when the pointer does not start with `/`
     */
    public static function parse(string $pointer): array
    {
        if ($pointer === '') {
            return [];
        }

        if (! str_starts_with($pointer, '/')) {
            throw new \InvalidArgumentException('A JSON pointer starts with "/".');
        }

        return array_map(
            // ~1 before ~0, as RFC 6901 §4 orders it, so `~01` is `~1` and not `/`.
            static fn (string $token): string => str_replace(['~1', '~0'], ['/', '~'], $token),
            explode('/', substr($pointer, 1)),
        );
    }

    /**
     * A pointer from tokens.
     *
     * @param  list<string>  $tokens
     */
    public static function encode(array $tokens): string
    {
        return implode('', array_map(
            static fn (string $token): string => '/'.str_replace(['~', '/'], ['~0', '~1'], $token),
            $tokens,
        ));
    }

    /**
     * A pointer as a URI fragment, `#` included, percent-encoded as RFC 6901
     * §6 requires, so a path such as `/pets/{id}` survives a renderer that
     * decodes the fragment.
     *
     * @param  list<string>  $tokens
     */
    public static function fragment(array $tokens): string
    {
        return '#'.implode('', array_map(
            static fn (string $token): string => '/'.rawurlencode(str_replace(['~', '/'], ['~0', '~1'], $token)),
            $tokens,
        ));
    }

    /**
     * The value at the pointer.
     *
     * @param  list<string>  $tokens
     *
     * @throws \OutOfBoundsException when nothing is there
     */
    public static function get(mixed $document, array $tokens): mixed
    {
        $node = $document;

        foreach ($tokens as $token) {
            if ($node instanceof \stdClass && property_exists($node, $token)) {
                $node = $node->{$token};

                continue;
            }

            // RFC 6901 §4: an array index is decimal digits with no leading zero.
            if (is_array($node) && preg_match('/^(0|[1-9]\d*)$/', $token) === 1 && array_key_exists((int) $token, $node)) {
                $node = $node[(int) $token];

                continue;
            }

            throw new \OutOfBoundsException('Nothing at '.self::encode($tokens).'.');
        }

        return $node;
    }
}
