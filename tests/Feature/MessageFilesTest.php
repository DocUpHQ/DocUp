<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature;

use Tests\TestCase;

/**
 * §9.5.2: "all UI strings in message files", checked where the strings
 * actually are (RM-71).
 *
 * `BedrockTest` compared the `auth.login` keys of two locales, and its name
 * claimed every user-facing string. The review found the claim wider than
 * the check: eight Projects pages wrote their copy straight into the
 * template. This file checks the two things the claim needs:
 *
 * - every key in every message file exists in every locale;
 * - no template writes visible copy as a literal, except where the ceiling
 *   below still allows it.
 *
 * The scanner reads `<template>` only. Copy built in `<script>` is a known
 * blind spot, so keep copy out of script. It counts:
 * - text between tags that holds a letter, after removing `{{ … }}`
 *   interpolations and comments;
 * - literal (unbound) `placeholder`, `aria-label`, `title`, `alt` and `label`
 *   attributes.
 */
final class MessageFilesTest extends TestCase
{
    /**
     * 🛑 A ratchet: pages not yet moved to message files, with the number of
     * literals each still holds.
     *
     * A count may only go down, and when it does this figure must follow it,
     * so the list stays exact. A page not listed here must hold none. Raising a
     * figure to fit new copy lowers the gate, which §9.4 forbids: put the copy
     * in `lang/` instead.
     */
    private const array CEILINGS = [
        'resources/js/Pages/Projects/Access.vue' => 64,
        'resources/js/Pages/Projects/Analytics.vue' => 57,
        'resources/js/Pages/Projects/PolicySimulator.vue' => 44,
        'resources/js/Pages/Projects/ReaderChrome.vue' => 32,
        'resources/js/Pages/Projects/SearchSettings.vue' => 59,
        'resources/js/Pages/Projects/Show.vue' => 29,
        'resources/js/Pages/Projects/Theme.vue' => 38,
    ];

    /** Every key in one locale's message files exists in every other's. */
    public function test_every_locale_has_every_key(): void
    {
        $locales = array_map('basename', glob(lang_path('*'), GLOB_ONLYDIR) ?: []);
        $this->assertContains('en', $locales);
        $this->assertGreaterThan(1, count($locales));

        $files = array_map('basename', glob(lang_path('en/*.php')) ?: []);
        $this->assertNotSame([], $files);

        foreach ($locales as $locale) {
            $this->assertSame(
                $files,
                array_map('basename', glob(lang_path($locale.'/*.php')) ?: []),
                'lang/'.$locale.' does not hold the same message files as lang/en',
            );

            foreach ($files as $file) {
                $this->assertSame(
                    $this->keys(require lang_path('en/'.$file)),
                    $this->keys(require lang_path($locale.'/'.$file)),
                    'lang/'.$locale.'/'.$file.' has diverged from lang/en/'.$file,
                );
            }
        }
    }

    /** No template outside the ratchet writes visible copy as a literal. */
    public function test_templates_take_their_copy_from_message_files(): void
    {
        $counts = [];

        foreach ($this->templates() as $path) {
            $literals = $this->literals((string) file_get_contents(base_path($path)));

            if ($literals !== []) {
                $counts[$path] = count($literals);
            }

            $this->assertLessThanOrEqual(
                self::CEILINGS[$path] ?? 0,
                count($literals),
                $path." writes copy into its template; move it to lang/:\n  ".implode("\n  ", array_slice($literals, 0, 10)),
            );
        }

        // Exact, so the ratchet tightens as pages move and a migrated page
        // cannot keep a ceiling it no longer needs.
        $this->assertSame(self::CEILINGS, $counts, 'a page moved copy to lang/; lower or remove its ceiling to match');
    }

    /** The scanner finds what it claims to, so a zero above means something. */
    public function test_the_scanner_sees_text_and_literal_attributes(): void
    {
        $literals = $this->literals(<<<'VUE'
            <script setup>const x = 'not scanned'</script>
            <template>
              <!-- a comment is not copy -->
              <h1 :title="t.title" v-if="a > b">{{ t.heading }} Hard-coded</h1>
              <input placeholder="Type here" :aria-label="t.label" />
              <p>{{ count }} — 42</p>
            </template>
            VUE);

        $this->assertSame(['Hard-coded', 'Type here'], $literals);
    }

    /** @return list<string> every Vue file under resources/js, repository-relative and sorted */
    private function templates(): array
    {
        $root = base_path('resources/js');
        $found = [];

        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'vue') {
                $found[] = 'resources/js/'.str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            }
        }

        sort($found);
        $this->assertNotSame([], $found);

        return $found;
    }

    /** @return list<string> the template's literal copy, text first and then attributes */
    private function literals(string $vue): array
    {
        if (preg_match('/<template>(.*)<\/template>/s', $vue, $match) !== 1) {
            return [];
        }

        $template = (string) preg_replace('/<!--.*?-->/s', '', $match[1]);

        preg_match_all('/\s(?:placeholder|aria-label|title|alt|label)="([^"]*\p{L}[^"]*)"/u', $template, $attributes);

        $text = (string) preg_replace('/\{\{.*?\}\}/s', '', $template);
        // A tag, including quoted attribute values that may hold `>`.
        $text = (string) preg_replace('/<(?:[^>"\']|"[^"]*"|\'[^\']*\')*>/s', "\0", $text);

        $runs = [];

        foreach (explode("\0", $text) as $run) {
            $run = trim((string) preg_replace('/\s+/u', ' ', $run));

            if (preg_match('/\p{L}/u', $run) === 1) {
                $runs[] = $run;
            }
        }

        return [...$runs, ...$attributes[1]];
    }

    /**
     * @param  array<array-key, mixed>  $messages
     * @return list<string> dotted keys, sorted
     */
    private function keys(array $messages, string $prefix = ''): array
    {
        $keys = [];

        foreach ($messages as $key => $value) {
            $keys = is_array($value)
                ? [...$keys, ...$this->keys($value, $prefix.$key.'.')]
                : [...$keys, $prefix.$key];
        }

        sort($keys);

        return $keys;
    }
}
