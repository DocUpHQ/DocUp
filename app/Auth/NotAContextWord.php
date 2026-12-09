<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Auth;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * A password may not contain a word specific to this installation.
 *
 * ASVS 5.0.0 V6.2.11, with the list V6.1.2 requires to be documented. The
 * attack is the one nobody models: an attacker who knows which product and
 * which company they are attacking does not start from `rockyou.txt`, they
 * start from `acme`, `acmedocs` and `acmeportal2026`, and a fifteen-character
 * minimum does nothing against `acmeplatformdocs`.
 *
 * 🛑 **The comparison normalises before it matches**, because the substitution
 * is the whole point. `Acme-Docs-2026` and `@cme_d0cs!` are the same guess
 * dressed differently, so digits and punctuation that stand in for letters are
 * folded back before the needle is looked for. This produces false positives -
 * a legitimate passphrase containing `acme` is refused - and that is the right
 * direction for a control whose failure costs an administrator account.
 */
final readonly class NotAContextWord implements ValidationRule
{
    /**
     * 🛑 Only the substitutions an attacker actually uses, and only ones that
     * cannot collide with a letter.
     *
     * Folding `1` to `l` as well as `i` would be more thorough and would start
     * matching words nobody typed. The map is deliberately small: leet-speak
     * has a long tail and the tail is where the false positives live.
     */
    private const array SUBSTITUTIONS = [
        '0' => 'o',
        '1' => 'i',
        '3' => 'e',
        '4' => 'a',
        '5' => 's',
        '7' => 't',
        '@' => 'a',
        '$' => 's',
        '!' => 'i',
    ];

    /**
     * @param  list<string>  $words  lower-cased words, each at least 4 characters
     */
    public function __construct(private array $words) {}

    /**
     * @param  \Closure(string, string|null=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, \Closure $fail): void
    {
        if (! is_string($value) || $value === '') {
            return;
        }

        $normalised = self::normalise($value);

        foreach ($this->words as $word) {
            if ($word === '' || mb_strlen($word) < 4) {
                continue;
            }

            if (str_contains($normalised, self::normalise($word))) {
                /*
                 * 🛑 The message names the KIND of word, never the word
                 * itself. Telling an unauthenticated password-reset flow which
                 * of this installation's organisation names it just matched
                 * turns a password rule into an enumeration oracle.
                 */
                /*
                 * `__()` rather than `$fail('key')->translate()`, because the
                 * latter needs the framework's own closure to be the one that
                 * was passed - which makes the rule untestable in isolation.
                 */
                $fail(__('auth.password.context'));

                return;
            }
        }
    }

    /**
     * Fold a string to the form the comparison happens in.
     *
     * Lower-cased, leet-speak reversed, then everything that is not a letter
     * or a digit removed - so `A.c.m.e` and `acme` are the same needle.
     */
    private static function normalise(string $value): string
    {
        $value = mb_strtolower($value);

        $value = strtr($value, self::SUBSTITUTIONS);

        return (string) preg_replace('/[^a-z0-9]+/', '', $value);
    }
}
