<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Auth;

use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * 🛑 ASVS V6.2.6 and V6.2.7 (RM-717): a password field hides what is typed,
 * and nothing stops a password manager pasting into it. Read from the pages
 * themselves; the rows cited a scope test and a branding test, neither of
 * which looks at an input.
 */
final class PasswordFieldsTest extends TestCase
{
    public function test_every_password_field_is_of_type_password(): void
    {
        $plain = [];
        $seen = 0;

        foreach ($this->pages() as $path => $source) {
            // An element, `<FormField …>` or `<input …>`, whose name is a password's.
            preg_match_all('/<(?:FormField|input|Input)\b[^>]*\bname="(?:current_|new_)?password(?:_confirmation)?"[^>]*>/s', $source, $fields);

            foreach ($fields[0] as $field) {
                $seen++;

                if (preg_match('/\btype="password"/', $field) !== 1) {
                    $plain[] = $path.': '.preg_replace('/\s+/', ' ', $field);
                }
            }
        }

        $this->assertSame([], $plain, '🛑 a password field shows what is typed');
        $this->assertGreaterThanOrEqual(5, $seen, 'too few password fields were found, so this proves nothing');
    }

    public function test_nothing_stops_a_password_being_pasted_or_filled(): void
    {
        $blocking = [];

        foreach ($this->pages() as $path => $source) {
            if (preg_match('/@paste\b|v-on:paste\b|onpaste\b|addEventListener\(\s*[\'"]paste[\'"]/', $source) === 1) {
                $blocking[] = $path;
            }

            // And no password field turns the browser's own helper off.
            if (preg_match('/<(?:FormField|input|Input)\b[^>]*\bname="(?:current_|new_)?password(?:_confirmation)?"[^>]*\bautocomplete="off"/s', $source) === 1) {
                $blocking[] = $path.' (autocomplete="off")';
            }
        }

        $this->assertSame([], $blocking, '🛑 a page handles paste, or turns autocomplete off on a password, which is how a password manager fills a field');
    }

    /** @return array<string, string> every Vue page and component, by path */
    private function pages(): array
    {
        $pages = [];

        foreach ((new Finder)->files()->in(resource_path('js'))->name(['*.vue', '*.js'])->notPath('chrome') as $file) {
            $pages[str_replace(base_path().DIRECTORY_SEPARATOR, '', $file->getPathname())] = $file->getContents();
        }

        return $pages;
    }
}
