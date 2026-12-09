<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Auth;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * A password may not be a common one, or a cheap way of reaching the length.
 *
 * ASVS 5.0.0 V6.2.4 asks for a check against "the top 3000 passwords **which
 * match the application's password policy**", and V6.2.12 for a check against
 * a set of breached passwords. 🛑 **Read the qualifier**: at DocUp's
 * fifteen-character minimum, the top 3000 passwords from any published breach
 * list are almost all too short to be accepted in the first place, so shipping
 * that list verbatim would be a 3000-line file whose every line is already
 * unreachable - an impressive-looking control that catches nothing.
 *
 * What a fifteen-character minimum actually lets through is **padding**, and
 * that is what this rule is built to catch:
 *
 * - a short password repeated (`passwordpassword`, `abcabcabcabcabc`),
 * - a short password with a run on the end (`password1234567`),
 * - a keyboard walk (`qwertyuiopasdfg`),
 * - a single character held down (`aaaaaaaaaaaaaaa`),
 * - and the long passphrases that are themselves common (`correcthorsebatterystaple`,
 *   which an xkcd comic made the most predictable passphrase in the world).
 *
 * So the list is short and the structure checks do the work. This is stated
 * plainly in `docs/operator/docs/authentication.md` as well, because a control
 * described as "checked against breached passwords" when it is this would be a
 * lie by omission - and an installation that wants the real breach corpus can
 * have it with `DOCUP_PASSWORD_BREACH_CHECK=true`, which adds Laravel's
 * Pwned Passwords check on top.
 */
final class NotACommonPassword implements ValidationRule
{
    /**
     * Passphrases that are common AT FIFTEEN CHARACTERS OR MORE.
     *
     * 🛑 Not a breach corpus and not pretending to be one. These are the long
     * strings that recur across published lists and security advice - the ones
     * a length rule does nothing about because they already satisfy it.
     */
    public const array COMMON = [
        'correcthorsebatterystaple',
        'administratorpassword',
        'passwordpassword',
        'password123456789',
        'thisisapassword',
        'letmeinalready',
        'iloveyouforever',
        'trustno1trustno1',
        'changemepleasenow',
        'welcometothejungle',
        'mypasswordissecret',
        'nobodywillguessthis',
        'ireallyhatepasswords',
        'onetwothreefourfive',
        'thequickbrownfox',
        'allworkandnoplay',
        'tobeornottobe',
        'opensesameopensesame',
        'supersecretpassword',
        'defaultpassword1',
        'docupadministrator',
        'changethispassword',
    ];

    /**
     * Keyboard rows and columns, for the walk check.
     *
     * QWERTY only: a product that refused a Dvorak user's walk and accepted a
     * QWERTY one would be worse than useless, but the overwhelming majority of
     * walks come off these four rows and checking them costs nothing.
     */
    private const array KEYBOARD_ROWS = [
        'qwertyuiop',
        'asdfghjkl',
        'zxcvbnm',
        '1234567890',
        'qazwsxedcrfvtgbyhnujmikolp',
    ];

    /**
     * The shortest run of a keyboard row that counts as a walk.
     *
     * Five, because four-letter sequences occur in real words (`asdf` does
     * not, but `poiu` reversed is `uiop` and `type` contains no row run at
     * all) and six would miss `qwert`.
     */
    private const int WALK_LENGTH = 5;

    /**
     * @param  \Closure(string, string|null=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, \Closure $fail): void
    {
        if (! is_string($value) || $value === '') {
            return;
        }

        $folded = (string) preg_replace('/[^a-z0-9]+/', '', mb_strtolower($value));

        if ($folded === '') {
            return;
        }

        if (in_array($folded, self::COMMON, true)
            || self::isRepetition($folded)
            || self::containsKeyboardWalk($folded)) {
            /*
             * One message for every reason, because explaining WHICH padding
             * was detected teaches the next attempt how to pad differently.
             */
            /*
             * `__()` rather than `$fail('key')->translate()`, for the same
             * reason as `NotAContextWord`: the latter needs the framework's own
             * closure, which makes the rule untestable in isolation.
             */
            $fail(__('auth.password.common'));
        }
    }

    /**
     * Is the whole string one short string repeated, or one character held?
     *
     * 🛑 This is the check that makes the length minimum mean something. A
     * fifteen-character rule is satisfied by `abcabcabcabcabc`, which has the
     * entropy of `abc`.
     */
    private static function isRepetition(string $folded): bool
    {
        $length = strlen($folded);

        /*
         * Any unit up to a third of the string: `passwordpassword` is two
         * halves, `abcabcabcabcabc` is five thirds of nothing. A unit longer
         * than a third repeated twice is a real passphrase said twice, which
         * the COMMON list handles where it matters and which is otherwise
         * stronger than this rule should refuse.
         */
        for ($unit = 1; $unit <= intdiv($length, 3); $unit++) {
            if ($length % $unit !== 0) {
                continue;
            }

            if (str_repeat(substr($folded, 0, $unit), intdiv($length, $unit)) === $folded) {
                return true;
            }
        }

        return false;
    }

    /**
     * Does the string contain a run of five or more along a keyboard row?
     *
     * Both directions, because `poiuy` is as much a walk as `yuiop`.
     */
    private static function containsKeyboardWalk(string $folded): bool
    {
        foreach (self::KEYBOARD_ROWS as $row) {
            foreach ([$row, strrev($row)] as $direction) {
                $limit = strlen($direction) - self::WALK_LENGTH;

                for ($offset = 0; $offset <= $limit; $offset++) {
                    if (str_contains($folded, substr($direction, $offset, self::WALK_LENGTH))) {
                        return true;
                    }
                }
            }
        }

        return false;
    }
}
