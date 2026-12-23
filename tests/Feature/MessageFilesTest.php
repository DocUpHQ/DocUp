<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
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
     * Empty since RM-71 moved the last of the seven Projects pages. Every
     * template must now hold none. The ratchet stays so the mechanism is
     * there if it is ever needed, but adding an entry to fit new copy lowers
     * the gate, which §9.4 forbids: put the copy in `lang/` instead.
     *
     * @var array<string, int>
     */
    private const array CEILINGS = [];

    /**
     * The message files whose English is the framework's own, so `lang/en` has
     * none and every other locale must.
     *
     * @var list<string>
     */
    private const array FRAMEWORK_FILES = ['passwords.php', 'validation.php'];

    /** Every key in one locale's message files exists in every other's. */
    public function test_every_locale_has_every_key(): void
    {
        $locales = array_map('basename', glob(lang_path('*'), GLOB_ONLYDIR) ?: []);
        $this->assertContains('en', $locales);
        $this->assertGreaterThan(1, count($locales));

        $files = array_map('basename', glob(lang_path('en/*.php')) ?: []);
        $this->assertNotSame([], $files);

        foreach ($locales as $locale) {
            $theirs = array_map('basename', glob(lang_path($locale.'/*.php')) ?: []);

            $this->assertSame(
                $files,
                $locale === 'en' ? $theirs : array_values(array_diff($theirs, self::FRAMEWORK_FILES)),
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

    /**
     * RM-281 (WCAG 3.1.2): the framework's messages are in every locale, with
     * the same placeholders, so an update that adds one cannot put an English
     * sentence on a French page.
     */
    public function test_every_locale_translates_the_frameworks_messages(): void
    {
        $english = base_path('vendor/laravel/framework/src/Illuminate/Translation/lang/en/');

        foreach ($this->otherLocales() as $locale) {
            foreach (self::FRAMEWORK_FILES as $file) {
                $theirs = Arr::dot(Arr::except(require $english.$file, ['attributes', 'custom']));
                $ours = Arr::dot(Arr::except(require lang_path($locale.'/'.$file), ['attributes']));

                $this->assertEqualsCanonicalizing(array_keys($theirs), array_keys($ours), $locale.'/'.$file);

                foreach ($theirs as $key => $message) {
                    $this->assertNotSame($message, $ours[$key], $locale.'/'.$file.' '.$key);
                    $this->assertSame($this->placeholders((string) $message), $this->placeholders((string) $ours[$key]), $locale.'/'.$file.' '.$key);
                }
            }
        }
    }

    /** The sentences Fortify and the error pages pass to `__()` as they are, in every locale. */
    public function test_every_locale_translates_the_sentences_used_as_keys(): void
    {
        $sources = [
            ...(glob(base_path('vendor/laravel/fortify/src/*/*.php')) ?: []),
            ...(glob(base_path('vendor/laravel/fortify/src/Http/*/*.php')) ?: []),
            ...(glob(base_path('vendor/laravel/framework/src/Illuminate/Foundation/Exceptions/views/*.php')) ?: []),
            // RM-784 (B38-8): DocUp's own sentences, the reset e-mail and the
            // mail template, which reached French readers in English.
            ...$this->appSources(),
            base_path('vendor/laravel/framework/src/Illuminate/Auth/Notifications/ResetPassword.php'),
            base_path('vendor/laravel/framework/src/Illuminate/Notifications/resources/views/email.blade.php'),
        ];
        $sentences = [];

        foreach ($sources as $source) {
            // Fortify's own password rule, which DocUp's replaces (§8.13.2).
            if (basename($source) === 'Password.php') {
                continue;
            }

            preg_match_all("/(?:\\b__|Lang::get|@lang)\\('([A-Z][^']+)'/", (string) file_get_contents($source), $found);
            $sentences = [...$sentences, ...$found[1]];
        }

        $sentences = array_values(array_unique($sentences));
        $this->assertContains('The provided two factor authentication code was invalid.', $sentences);
        $this->assertContains('Page Expired', $sentences);
        $this->assertContains('Reset Password', $sentences);
        $this->assertContains('Hello!', $sentences);
        $this->assertContains('The provided password does not match your current password.', $sentences);

        // The mail template's last sentence is two concatenated strings, which the pattern cannot see.
        $sentences[] = "If you're having trouble clicking the \":actionText\" button, copy and paste the URL below\ninto your web browser:";

        foreach ($this->otherLocales() as $locale) {
            foreach ($sentences as $sentence) {
                $this->assertNotSame($sentence, __($sentence, [], $locale), $locale.'.json has no '.$sentence);
            }
        }
    }

    /**
     * 🛑 Every field a dashboard form validates has a name in each locale's
     * `attributes`, so a refusal does not read "Le champ slug est
     * obligatoire" (RM-784, B38-8).
     */
    public function test_every_dashboard_field_has_a_name_in_every_locale(): void
    {
        $fields = [];

        foreach ($this->appSources('app/Http/Controllers') as $source) {
            if (str_contains($source, DIRECTORY_SEPARATOR.'Api'.DIRECTORY_SEPARATOR) || str_contains($source, '/Api/')) {
                continue;
            }

            preg_match_all('/->validate\(\[(.*?)\n\s*\]\)/s', (string) file_get_contents($source), $calls);

            foreach ($calls[1] as $rules) {
                preg_match_all("/^\\s*'([a-z_]+)(?:\\.\\*)?'\\s*=>/m", $rules, $keys);
                $fields = [...$fields, ...$keys[1]];
            }
        }

        $fields = array_values(array_unique($fields));
        $this->assertContains('slug', $fields, 'the controllers were read');

        foreach ($this->otherLocales() as $locale) {
            /** @var array{attributes: array<string, string>} $validation */
            $validation = require lang_path($locale.'/validation.php');

            $this->assertSame([], array_values(array_diff($fields, array_keys($validation['attributes']))), $locale.'/validation.php names no field for these');
        }
    }

    /**
     * Sentences with a count take its plural form, in each language's rule:
     * "used by 1 repositories" and "1 publics" were the singular cases
     * (RM-784, B38-10).
     */
    public function test_a_counted_sentence_agrees_with_its_count(): void
    {
        $this->assertSame('This account is still used by 1 repository. Give it another one first.', trans_choice('dashboard.repositories.connection_in_use', 1, ['count' => 1], 'en'));
        $this->assertStringContainsString('used by 3 repositories', trans_choice('dashboard.repositories.connection_in_use', 3, ['count' => 3], 'en'));
        $this->assertSame('1 public', trans_choice('dashboard.overview.public_projects', 1, ['count' => 1], 'fr'));
        $this->assertSame('0 public', trans_choice('dashboard.overview.public_projects', 0, ['count' => 0], 'fr'));
        $this->assertSame('2 publics', trans_choice('dashboard.overview.public_projects', 2, ['count' => 2], 'fr'));
        $this->assertStringStartsWith('1 écarté,', trans_choice('dashboard.repositories.left_out', 1, ['count' => 1], 'fr'));
        $this->assertStringNotContainsString(' à les ', __('dashboard.project.locked_open', ['name' => 'Guide', 'level' => 'les membres'], 'fr'));
    }

    /** A refused form names its field in the page's language too. */
    public function test_a_refused_form_is_in_the_pages_language(): void
    {
        app()->setLocale('fr');

        $this->assertSame(
            ['Le champ adresse e-mail est obligatoire.', 'Le champ nom d’utilisateur ne doit pas contenir plus de 3 caractères.'],
            Validator::make(['username' => 'abcd'], ['email' => 'required', 'username' => 'max:3'])->errors()->all(),
        );
    }

    /** No template outside the ratchet writes visible copy as a literal. */
    public function test_templates_take_their_copy_from_message_files(): void
    {
        $counts = [];

        // Typed here because an empty constant is `array{}` to Larastan.
        /** @var array<string, int> $ceilings */
        $ceilings = self::CEILINGS;

        foreach ($this->templates() as $path) {
            $literals = $this->literals((string) file_get_contents(base_path($path)));

            if ($literals !== []) {
                $counts[$path] = count($literals);
            }

            $this->assertLessThanOrEqual(
                $ceilings[$path] ?? 0,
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

    /** @return list<string> every locale but English */
    private function otherLocales(): array
    {
        $locales = array_values(array_diff(array_map('basename', glob(lang_path('*'), GLOB_ONLYDIR) ?: []), ['en']));
        $this->assertNotSame([], $locales);

        return $locales;
    }

    /** @return list<string> a message's placeholders, sorted and without repeats */
    private function placeholders(string $message): array
    {
        preg_match_all('/:[a-z]+/', $message, $found);
        $placeholders = array_values(array_unique($found[0]));
        sort($placeholders);

        return $placeholders;
    }

    /** @return list<string> every PHP file under a directory, absolute */
    private function appSources(string $directory = 'app'): array
    {
        $found = [];

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path($directory), \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
                $found[] = $file->getPathname();
            }
        }

        return $found;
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
