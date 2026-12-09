<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Auth\NotACommonPassword;
use App\Auth\NotAContextWord;
use App\Auth\PasswordPolicy;
use App\Models\Organisation;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Translation\PotentiallyTranslatedString;
use Tests\TestCase;

/**
 * The dashboard password policy (SPEC 8.13, ASVS 5.0.0 V6.1 and V6.2).
 *
 * 🛑 This file exists because Phase 37's matrix found that it did not. The
 * application returned `Password::default()` with no `Password::defaults()`
 * configured anywhere, which is Laravel's bare eight-character minimum: no
 * context-word list (V6.2.11), no common-password check (V6.2.4, which is
 * LEVEL 1), no stated maximum, and nothing asserting any of it. The gap had
 * been there since Phase 02 and every test in the suite passed.
 *
 * The negative cases below are the ones a length rule alone admits, which is
 * the point: `aaaaaaaaaaaaaaa` and `acmeplatformdocs` are both fifteen
 * characters.
 */
final class PasswordPolicyTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::forget('auth:password:context-words');
    }

    /**
     * 🛑 The floor is fifteen, which is the standard's recommendation rather
     * than its minimum, and the ceiling is far above its floor.
     *
     * V6.2.1 permits eight. The reason to take fifteen is V6.2.4: it asks for
     * a check against the top 3000 passwords **that match the policy**, and at
     * fifteen characters almost none of them do.
     */
    public function test_the_length_bounds_are_the_published_ones(): void
    {
        $this->assertSame(15, PasswordPolicy::MINIMUM_LENGTH);
        $this->assertGreaterThanOrEqual(
            64,
            PasswordPolicy::MAXIMUM_LENGTH,
            'V6.2.9 requires that passwords of at least 64 characters be permitted',
        );

        $this->assertFails(str_repeat('x', 14).'!');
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
     * 🛑 A word specific to THIS installation is refused (V6.2.11).
     *
     * The attack nobody models: an attacker who knows the product and the
     * company does not start from a breach list, they start from the company's
     * own name - and a fifteen-character minimum does nothing against
     * `acmeplatformdocs`.
     */
    public function test_a_word_specific_to_this_installation_is_refused(): void
    {
        Organisation::query()->create(['name' => 'Acme Platform Engineering', 'slug' => 'acme-platform']);

        Cache::forget('auth:password:context-words');

        foreach ([
            'docup-is-my-password',
            'acmeplatformdocs-x',
            'engineering-forever-1',
        ] as $password) {
            $this->assertFails($password, 'accepted a context word: '.$password);
        }

        $this->assertPasses('thistle gravel beacon umber');
    }

    /**
     * 🛑 And dressing the word up does not get past it.
     *
     * `@cme_d0cs` is the same guess as `acmedocs`, so the comparison folds
     * leet-speak and strips punctuation before looking. This produces false
     * positives, and that is the right direction for a control whose failure
     * costs an administrator account.
     */
    public function test_a_substituted_context_word_is_still_refused(): void
    {
        $rule = new NotAContextWord(['acme', 'docup']);

        foreach (['my-@cme-passphrase', 'd0cup-forever-and-ever', 'A.C.M.E.-is-here', 'd0c2p-not-a-match'] as $candidate) {
            $failed = false;
            $rule->validate('password', $candidate, $this->catcher($failed));

            $expected = $candidate !== 'd0c2p-not-a-match';

            $this->assertSame(
                $expected,
                $failed,
                $candidate.($expected ? ' should have been refused' : ' should not have been refused'),
            );
        }
    }

    /**
     * 🛑 A word shorter than four characters is not a denylist entry.
     *
     * It would match almost any passphrase, the rule would refuse everything,
     * and the operator's remedy would be to turn it off - which is how a
     * control gets deleted.
     */
    public function test_a_short_word_is_not_used_as_a_needle(): void
    {
        config(['app.url' => 'https://a.b.example']);

        $this->assertNotContains('a', PasswordPolicy::denylist());
        $this->assertNotContains('b', PasswordPolicy::denylist());
        $this->assertContains('example', PasswordPolicy::denylist());
    }

    /**
     * The user's own name and email local part join the list.
     *
     * Only when the caller knows which account is being changed - a password
     * reset arrives unauthenticated and the policy must still work there.
     */
    public function test_the_accounts_own_words_join_the_denylist(): void
    {
        $user = User::factory()->create(['name' => 'Persimmon Hartwell', 'email' => 'hartwell@example.test']);

        $denylist = PasswordPolicy::denylist($user);

        $this->assertContains('persimmon hartwell', $denylist);
        $this->assertContains('hartwell', $denylist);
        $this->assertNotContains('hartwell', PasswordPolicy::denylist());
    }

    /**
     * 🛑 Padding is what a fifteen-character minimum actually lets through, so
     * padding is what the common-password rule is built to catch (V6.2.4).
     */
    public function test_a_password_that_reaches_its_length_by_padding_is_refused(): void
    {
        foreach ([
            'aaaaaaaaaaaaaaa',
            'abcabcabcabcabc',
            'passwordpassword',
            'qwertyuiopasdfgh',
            'correcthorsebatterystaple',
            'poiuytrewqlkjhg',
            'docupadministrator',
        ] as $password) {
            $this->assertFails($password, 'accepted padding: '.$password);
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
     * 🛑 Neither refusal names what it matched.
     *
     * The context message would otherwise tell an unauthenticated
     * password-reset flow which of this installation's organisation names it
     * just recognised, and the common message would teach the next attempt
     * which padding to try instead.
     */
    public function test_neither_message_names_what_it_matched(): void
    {
        Organisation::query()->create(['name' => 'Persimmon Holdings', 'slug' => 'persimmon']);

        Cache::forget('auth:password:context-words');

        $validator = Validator::make(
            ['password' => 'persimmon-holdings-x', 'password_confirmation' => 'persimmon-holdings-x'],
            ['password' => PasswordPolicy::rules()],
        );

        $message = implode(' ', $validator->errors()->all());

        $this->assertNotSame('', $message, 'the context word was accepted');
        $this->assertStringNotContainsStringIgnoringCase('persimmon', $message);
        $this->assertStringNotContainsStringIgnoringCase('holdings', $message);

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
            6,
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

    /** The documented context words are the ones the code uses. */
    public function test_the_context_word_list_is_the_documented_one(): void
    {
        $this->assertSame(
            ['docup', 'documentation', 'readthedocs', 'docs', 'portal'],
            PasswordPolicy::CONTEXT_WORDS,
            'the context-word list changed; docs/operator/docs/authentication.md publishes it '
            .'and V6.1.2 requires the published list to be the enforced one',
        );

        $this->assertNotSame([], NotACommonPassword::COMMON);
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
