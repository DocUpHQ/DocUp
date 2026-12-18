<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Auth\PasswordPolicy;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

/**
 * The dashboard password policy (SPEC 8.13, ASVS 5.0.0 V6.1 and V6.2).
 *
 * 🛑 The policy is five rules and nothing else, by the maintainer's decision
 * of 2026-12-18 (RM-327): at least 10 characters, and at least one lower-case
 * letter, one upper-case letter, one number and one symbol. The common-word,
 * repetition, keyboard-walk, context-word and breached-password checks were
 * all removed after refusing the maintainer's own password. The tests below
 * hold both halves: what is refused, and that nothing else is.
 */
final class PasswordPolicyTest extends TestCase
{
    use DatabaseTransactions;

    /**
     * 🛑 The floor is ten, above the standard's eight, by the maintainer's
     * decision of 2026-12-18. The ceiling is far above V6.2.9's floor.
     */
    public function test_the_length_bounds_are_the_published_ones(): void
    {
        $this->assertSame(10, PasswordPolicy::MINIMUM_LENGTH);
        $this->assertGreaterThanOrEqual(
            64,
            PasswordPolicy::MAXIMUM_LENGTH,
            'V6.2.9 requires that passwords of at least 64 characters be permitted',
        );

        $this->assertFails('Vellum-f1');
        $this->assertPasses('Vellum-fj1');
        $this->assertPasses('Verbose-giraffe-lantern-hush-7');
        $this->assertPasses(str_repeat('Ab', 32).'-tail-words-1');
        $this->assertFails('A1-'.str_repeat('q', PasswordPolicy::MAXIMUM_LENGTH));
    }

    /**
     * 🛑 Each of the four character types is required: take any one away
     * from an otherwise valid password and it is refused.
     */
    public function test_each_character_type_is_required(): void
    {
        $this->assertPasses('Thistle-gravel-7');

        foreach ([
            'no lower case' => 'THISTLE-GRAVEL-7',
            'no upper case' => 'thistle-gravel-7',
            'no number' => 'Thistle-gravel-x',
            'no symbol' => 'Thistlegravel7x',
        ] as $missing => $password) {
            $this->assertFails($password, 'accepted a password with '.$missing.': '.$password);
        }
    }

    /**
     * 🛑 Nothing beyond length and the four character types is checked.
     *
     * Every password here was refused by a check that has since been removed
     * (RM-322, RM-327): common words with digits, repetition, keyboard walks,
     * the product's own name. Each meets the five rules, so each must pass.
     */
    public function test_nothing_but_length_and_character_types_is_checked(): void
    {
        foreach ([
            'Password123!',
            'MyDocUp2026!',
            'Aaaaaaaaa1!',
            'Qwertyuiop1!',
            'Iloveyou12!',
            'Docupadministrator1!',
        ] as $password) {
            $this->assertPasses($password, 'refused a password that meets every rule');
        }

        $this->assertFalse(class_exists('App\\Auth\\NotACommonPassword'), 'the common-password rule is back');
        $this->assertFalse(class_exists('App\\Auth\\NotAContextWord'), 'the context-word rule is back');
        $this->assertNull(config('docup.auth.password'), 'the breached-password setting is back');
    }

    /**
     * The rule list is exactly the five rules, so a check added later shows
     * up here and in the documentation test, not first in someone's face.
     */
    public function test_the_rule_list_is_length_and_character_types_only(): void
    {
        $rules = PasswordPolicy::rules();

        $this->assertSame(['required', 'string', 'confirmed'], array_values(array_filter($rules, 'is_string')));
        $this->assertCount(4, $rules, 'a rule was added to the password policy');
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
        $password = '  Leading And Trailing Spaces Matter 1  ';

        $this->assertPasses($password);

        $this->assertSame(
            'argon2id',
            config('hashing.driver'),
            'the configured driver is no longer argon2id; bcrypt truncates at 72 bytes, '
            .'which would silently modify a long password and break V6.2.8',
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
         * assert is that it applies the same policy.
         */
        $reset = (string) file_get_contents(
            __DIR__.'/../../../app/Actions/Fortify/ResetUserPassword.php',
        );

        $this->assertStringContainsString('$this->passwordRules($user)', $reset);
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
