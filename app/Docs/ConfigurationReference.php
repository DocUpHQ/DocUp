<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Docs;

/**
 * The operator manual's index of every `DOCUP_` variable, generated from
 * `.env.example` and `config/`.
 *
 * `.env.example` is where each variable is explained, beside the line an
 * operator edits. This index lists them all in one place, so an operator can
 * look a variable up without reading 700 lines of comments. It shows the value
 * the file ships and the configuration file that reads it.
 *
 * 🛑 Generated rather than written, for the reason {@see GeneratedBlocks}
 * gives. The review found 74 variables that `config/` read and no document
 * named (RM-91). A hand-kept table is the same gap waiting to reopen.
 * `Tests\Arch\ConfigurationReferenceTest` holds `.env.example` to `config/`,
 * and this table is rendered from both, so it cannot fall behind either.
 */
final class ConfigurationReference
{
    /**
     * The markdown table, one row per variable, sorted by name.
     *
     * @return string the block body, without its markers
     */
    public static function toMarkdown(): string
    {
        $readers = self::readers();
        $rows = [
            '| Variable | Shipped in `.env.example` | Read by |',
            '|---|---|---|',
        ];

        foreach (self::shipped() as $name => [$value, $commented]) {
            $shown = $value === '' ? '*empty*' : '`'.str_replace('|', '\\|', $value).'`';

            if ($commented) {
                $shown .= ' (commented out)';
            }

            $read = $readers[$name] ?? [];
            $where = $read === [] ? 'compose and `deploy/`' : implode(', ', array_map(static fn (string $file): string => '`'.$file.'`', $read));

            $rows[] = '| `'.$name.'` | '.$shown.' | '.$where.' |';
        }

        return implode("\n", $rows);
    }

    /**
     * Each `DOCUP_` variable `.env.example` names, with the value on its line
     * and whether that line is commented out. A live line wins over a
     * commented one, because the live line is what a copied file sets;
     * otherwise the first mention wins.
     *
     * @return array<string, array{0: string, 1: bool}> sorted by name
     */
    private static function shipped(): array
    {
        $contents = (string) file_get_contents(base_path('.env.example'));
        preg_match_all('/^(#?)[ \t]*(DOCUP_[A-Z0-9_]+)=(.*)$/m', $contents, $matches, PREG_SET_ORDER);

        $shipped = [];

        foreach ($matches as [, $hash, $name, $value]) {
            if (! isset($shipped[$name]) || ($shipped[$name][1] && $hash === '')) {
                $shipped[$name] = [trim($value), $hash === '#'];
            }
        }

        ksort($shipped);

        return $shipped;
    }

    /**
     * Which `config/` files read each variable, from their `env()` calls with
     * comments removed, so a docblock quoting an old call is not a read.
     *
     * @return array<string, list<string>>
     */
    private static function readers(): array
    {
        $readers = [];
        $paths = glob(base_path('config/*.php'));

        foreach ($paths === false ? [] : $paths as $path) {
            $code = '';

            foreach (token_get_all((string) file_get_contents($path)) as $token) {
                if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                    continue;
                }

                $code .= is_array($token) ? $token[1] : $token;
            }

            preg_match_all("/env\\(\\s*'(DOCUP_[A-Z0-9_]+)'/", $code, $matches);

            foreach (array_unique($matches[1]) as $name) {
                $readers[$name][] = 'config/'.basename($path);
            }
        }

        return $readers;
    }
}
