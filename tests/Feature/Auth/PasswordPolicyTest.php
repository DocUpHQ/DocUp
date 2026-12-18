<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Auth\NotACommonPassword;
use App\Auth\PasswordPolicy;
use App\Models\Organisation;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

/**
 * The dashboard password policy (SPEC 8.13, ASVS 5.0.0 V6.1 and V6.2).
 *
 * 🛑 This file exists because the ASVS matrix found that it did not. The
 * application returned `Password::default()` with no `Password::defaults()`
 * configured anywhere, which is Laravel's bare eight-character minimum: no
 * common-password check (V6.2.4, which is LEVEL 1), no stated maximum, and
 * nothing asserting any of it. The gap was as old as sign-in itself, and
 * every test in the suite passed.
 *
 * The negative cases below are the ones a length rule alone admits, which is
 * the point: `aaaaaaaaaa` and `password123` are both long enough.
 *
 * 🛑 The context-word check (V6.1.2, V6.2.11) was removed on 2026-12-18 by
 * the maintainer's decision, and the minimum lowered from 15 to 10. Both are
 * recorded as such in the ASVS matrix; the tests below hold the new policy.
 */
final class PasswordPolicyTest extends TestCase
{
    use DatabaseTransactions;

    /**
     * 🛑 The floor is ten: above the standard's eight, below its recommended
     * fifteen, by the maintainer's decision of 2026-12-18. The ceiling is far
     * above V6.2.9's floor.
     */
    public function test_the_length_bounds_are_the_published_ones(): void
    {
        $this->assertSame(10, PasswordPolicy::MINIMUM_LENGTH);
        $this->assertGreaterThanOrEqual(
            64,
            PasswordPolicy::MAXIMUM_LENGTH,
            'V6.2.9 requires that passwords of at least 64 characters be permitted',
        );

        $this->assertFails('vellum-fj');
        $this->assertPasses('vellum-fjo');
        $this->assertPasses('verbose-giraffe-lantern-hush');
        $this->assertPasses(str_repeat('ab', 32).'-tail-words-here');
        $this->assertFails(str_repeat('q', PasswordPolicy::MAXIMUM_LENGTH + 1));
    }

    /**
     * 🛑 No composition rules, which is a requirement and not an omission.
     *
     * V6.2.5 forbids requiring upper case, digits or symbols. They shrink the
     * search space an attacker must cover and they are the reason `Password1!`
     * exists. A pure-lower-case passphrase of unrelated words must pass.
     */
    public function test_no_composition_rule_is_imposed(): void
    {
        foreach ([
            'thistle gravel beacon umber',
            'THISTLE GRAVEL BEACON UMBER',
            'kumquat-plinth-vellum-fjord',
            'yF3#mQ8!vR2@nW5$kL9',
        ] as $password) {
            $this->assertPasses($password);
        }
    }

    /**
     * V6.2.8: the password is verified exactly as received.
     *
     * Argon2id is the configured driver, so there is no bcrypt 72-byte
     * truncation to worry about - but the thing to assert is that nothing in
     * the policy trims, folds or truncates before hashing, because a rule that
     * silently normalised would make two different passwords the same one.
     */
    public function test_nothing_modifies_the_password_it_validates(): void
    {
        $password = '  Leading And Trailing Spaces Matter  ';

        $this->assertPasses($password);

        $this->assertSame(
            'argon2id',
            config('hashing.driver'),
            'the configured driver is no longer argon2id; bcrypt truncates at 72 bytes, '
            .'which would silently modify a long password and break V6.2.8',
        );
    }

    /**
     * 🛑 A password containing this installation's or the account's own words
     * is ACCEPTED: the context-word check was removed on 2026-12-18 by the
     * maintainer's decision, because it refused ordinary passwords such as
     * any containing `docup`. V6.1.2 and V6.2.11 are recorded as gaps.
     */
    public function test_a_word_specific_to_this_installation_is_accepted(): void
    {
        Organisation::query()->create(['name' => 'Acme Platform Engineering', 'slug' => 'acme-platform']);
        config(['app.url' => 'https://docup.acme.example']);
        $user = User::factory()->create(['name' => 'Persimmon Hartwell', 'email' => 'hartwell@example.test']);

        foreach (['MyDocUp2026!', 'docup-is-my-password', 'acmeplatformdocs-x', 'hartwell-persimmon-7'] as $password) {
            $validator = Validator::make(
                ['password' => $password, 'password_confirmation' => $password],
                ['password' => PasswordPolicy::rules($user)],
            );

            $this->assertFalse($validator->fails(), 'refused a context word: '.$password);
        }

        $this->assertFalse(class_exists('App\\Auth\\NotAContextWord'), 'the context-word rule is back');
    }

    /**
     * 🛑 Padding is what a length minimum lets through, so padding is what the
     * common-password rule is built to catch (V6.2.4).
     */
    public function test_a_password_that_reaches_its_length_by_padding_is_refused(): void
    {
        foreach ([
            'aaaaaaaaaaaaaaa',
            'aaaaaaaaaa',
            'abcabcabcabcabc',
            'passwordpassword',
            '1234567890',
            'qwertyuiop',
            'qwertyuiopasdfgh',
            'correcthorsebatterystaple',
            'poiuytrewqlkjhg',
            'docupadministrator',
        ] as $password) {
            $this->assertFails($password, 'accepted padding: '.$password);
        }
    }

    /**
     * 🛑 A common word with only digits after it is refused (V6.2.4).
     *
     * At fifteen characters `password123` was refused on length. At ten it is
     * long enough, and it is the commonest long password there is, so the
     * stems carry that work now. Punctuation and case do not get past it,
     * and a column walk is caught alongside the row walks.
     */
    public function test_a_common_word_with_digits_on_the_end_is_refused(): void
    {
        foreach (['password123', 'Password123!', 'password-1234', 'iloveyou12', 'football1234', 'princess123', '1q2w3e4r5t', '1qaz2wsx3edc'] as $password) {
            $this->assertFails($password, 'accepted a common password: '.$password);
        }

        // A stem followed by more words is a passphrase, not the stem padded.
        foreach (['sunshine-over-the-harbour', 'password-manager-made-this', 'docup-wiki-2026'] as $password) {
            $this->assertPasses($password);
        }
    }

    /**
     * And a real passphrase of repeated-looking words is not refused.
     *
     * The repetition check only fires on a unit up to a third of the string,
     * so `thistle thistle` - two halves - is caught while a genuine passphrase
     * that merely contains a repeated syllable is not.
     */
    public function test_a_genuine_passphrase_is_not_mistaken_for_padding(): void
    {
        foreach ([
            'thistle gravel beacon umber',
            'banana-banana-split-fjord',
            'mississippi-vellum-kumquat',
        ] as $password) {
            $this->assertPasses($password);
        }
    }

    /**
     * 🛑 The refusal does not name what it matched: it would teach the next
     * attempt which padding to try instead.
     */
    public function test_neither_message_names_what_it_matched(): void
    {
        $common = Validator::make(
            ['password' => 'qwertyuiopasdfgh', 'password_confirmation' => 'qwertyuiopasdfgh'],
            ['password' => PasswordPolicy::rules()],
        );

        $commonMessage = implode(' ', $common->errors()->all());

        $this->assertNotSame('', $commonMessage, 'the keyboard walk was accepted');
        $this->assertStringNotContainsStringIgnoringCase('keyboard', $commonMessage);
        $this->assertStringNotContainsStringIgnoringCase('qwerty', $commonMessage);
    }

    /**
     * 🛑 The breach check is OFF unless an operator turns it on, and the
     * default is the assertion.
     *
     * `uncompromised()` is an outbound request that fails OPEN on a network
     * error, so an installation that believed it had the control would
     * silently not have it. Defaulting it on would make that the normal case.
     */
    public function test_the_third_party_breach_check_is_off_by_default(): void
    {
        $this->assertFalse(
            (bool) config('docup.auth.password.breach_check'),
            'the Pwned Passwords check is on by default, which makes every password change '
            .'depend on an outbound request that fails open',
        );

        $rules = PasswordPolicy::rules();

        $this->assertCount(
            5,
            $rules,
            'the rule list changed; the documentation and this count are the only things '
            .'that would notice a control being removed',
        );
    }

    /**
     * V6.2.10: a password stays valid until it is rotated or found compromised.
     *
     * 🛑 Asserted as an ABSENCE, which is the only way to assert it: no column
     * holds a password's age or expiry, no scheduled task expires one, and no
     * middleware forces a change. Periodic rotation is what produces
     * `Summer2026!` and the standard now forbids requiring it.
     */
    public function test_no_periodic_password_rotation_is_imposed(): void
    {
        $columns = Schema::getColumnListing('users');

        foreach (['password_expires_at', 'password_changed_at', 'password_age', 'force_password_change'] as $column) {
            $this->assertNotContains(
                $column,
                $columns,
                'the users table carries `'.$column.'`, which suggests periodic rotation - V6.2.10 forbids requiring it',
            );
        }
    }

    /** The common-password lists exist, and `docup` is not a stem. */
    public function test_the_common_password_lists_are_present(): void
    {
        $this->assertNotSame([], NotACommonPassword::COMMON);
        $this->assertNotSame([], NotACommonPassword::COMMON_STEMS);
        $this->assertNotContains('docup', NotACommonPassword::COMMON_STEMS, 'the maintainer asked for docup passwords to be allowed');
    }

    /**
     * V6.2.2 and V6.2.3: a password change needs the current password.
     *
     * 🛑 The assertion is on the ACTION's own rules rather than on a route,
     * because that is where the requirement lives: a stolen session must not
     * be able to change the password it is riding on without the password it
     * does not know. Fortify owns the route; `UpdateUserPassword` owns the
     * rule, and `current_password:web` is what makes it the web guard's
     * current password rather than any user's.
     */
    public function test_a_password_change_requires_the_current_password(): void
    {
        $source = (string) file_get_contents(
            __DIR__.'/../../../app/Actions/Fortify/UpdateUserPassword.php',
        );

        $this->assertStringContainsString(
            "'current_password:web'",
            $source,
            'UpdateUserPassword no longer requires the current password, so a stolen session '
            .'could change the password it is riding on',
        );

        $this->assertStringContainsString(
            '$this->passwordRules($user)',
            $source,
            'UpdateUserPassword no longer applies the shared policy, so a change could be '
            .'held to weaker rules than the installer or the reset flow',
        );

        /*
         * And the reset flow, which is the other half: it has no current
         * password to ask for - that is the point of a reset - so the thing to
         * assert is that it applies the same policy, with the account known so
         * its own name and email are denied words.
         */
        $reset = (string) file_get_contents(
            __DIR__.'/../../../app/Actions/Fortify/ResetUserPassword.php',
        );

        $this->assertStringContainsString('$this->passwordRules($user)', $reset);
    }

    /**
     * A `$fail` closure of the shape `ValidationRule` declares, which records
     * that it was called.
     *
     * 🛑 It has to return a `PotentiallyTranslatedString` rather than `void`,
     * because that is the contract's own signature - a rule may chain
     * `->translate()` onto the call, and a test closure that returned nothing
     * would make the rule untestable for the wrong reason.
     *
     * @param  bool  $flag  set to true when the rule refuses
     */
    private function catcher(bool &$flag): \Closure
    {
        return function (string $message, ?string $replacement = null) use (&$flag): PotentiallyTranslatedString {
            $flag = true;

            return new PotentiallyTranslatedString($message, app('translator'));
        };
    }

    private function assertPasses(string $password, string $message = ''): void
    {
        $validator = Validator::make(
            ['password' => $password, 'password_confirmation' => $password],
            ['password' => PasswordPolicy::rules()],
        );

        $this->assertTrue(
            $validator->passes(),
            ($message !== '' ? $message.': ' : '').implode(' ', $validator->errors()->all()),
        );
    }

    private function assertFails(string $password, string $message = ''): void
    {
        $validator = Validator::make(
            ['password' => $password, 'password_confirmation' => $password],
            ['password' => PasswordPolicy::rules()],
        );

        $this->assertTrue(
            $validator->fails(),
            $message !== '' ? $message : 'the password was accepted and should not have been',
        );
    }
}
