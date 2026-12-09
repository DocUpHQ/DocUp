<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

/*
| SPEC 9.5.2: all UI strings live in message files from the first string, and the
| dashboard locale is kept strictly separate from documentation-content locale
| routing (SPEC 8.6.12) - this file is the dashboard's, not a project's.
*/

return [

    'login' => [
        'title' => 'Sign in',
        'subtitle' => 'Sign in to the documentation portal',
        'email' => 'Email address',
        'password' => 'Password',
        'submit' => 'Sign in',
        'phase_notice' => 'Authentication arrives in Phase 02.',
        'locale_label' => 'Locale',
    ],

    /*
    | §8.13.5 step-up re-authentication. 🛑 §9.5.2: every user-visible string
    | comes from a message file, from the first string onward.
    */
    'confirm' => [
        'title' => 'Confirm your password',
        'intro' => 'This action is sensitive, so please confirm your password to continue.',
        'password' => 'Password',
        'submit' => 'Confirm',
    ],

    /*
    | §8.13.4 two-factor challenge.
    */
    'two_factor' => [
        'title' => 'Two-factor authentication',
        'intro' => 'Enter the code from your authenticator app.',
        'code' => 'Authentication code',
        'recovery_prompt' => 'Use a recovery code instead',
        'recovery_code' => 'Recovery code',
        'submit' => 'Continue',
    ],

    'forgot' => [
        'title' => 'Reset your password',
        'intro' => 'We will email you a link to choose a new password.',
        'email' => 'Email address',
        'submit' => 'Send reset link',
    ],

    'reset' => [
        'title' => 'Choose a new password',
        'password' => 'New password',
        'confirm' => 'Confirm new password',
        'submit' => 'Save password',
    ],

    /*
    | §8.12.16's reader credential page, for the `ldap` driver.
    |
    | 🛑 `failed` is ONE sentence for every cause: a wrong password, a
    | username with no directory entry, a directory that is down and a lockout
    | all say this. Separating them would be an enumeration oracle over the
    | operator's own employee directory, which anybody who can reach the
    | dashboard host could read. §8.12.23 says the same thing about
    | 404-versus-401 and the reasoning transfers intact; the distinction lives
    | in the audit chain instead.
    |
    | 🛑 And there is no `project` or `organisation` string here, because
    | §8.14.12 forbids one: "Pages that accept credentials MUST carry **no
    | project or organisation branding**." `directory` is the binding's own
    | label, which is installation-scoped by §8.12.4.
    */
    'reader_sign_in' => [
        'title' => 'Sign in to continue',
        'intro' => 'This documentation is private. Sign in with your :directory account.',
        'username' => 'Username',
        'password' => 'Password',
        'submit' => 'Sign in',
        'failed' => 'That username and password did not work. Please try again.',
    ],

    /*
    | The password policy's own refusals (SPEC 8.13, ASVS 5.0.0 V6.2).
    |
    | 🛑 Neither message names what it matched. `context` would otherwise tell
    | an unauthenticated password-reset flow which of this installation's
    | organisation names it just recognised, and `common` would teach the next
    | attempt which padding to try instead. Both say what to do rather than
    | what was wrong, which is also the more useful thing for the person who
    | typed it honestly.
    */
    'password' => [
        'context' => 'That password contains a word related to this installation or your account. Please choose something unrelated to it.',
        'common' => 'That password is a common one, or reaches its length by repetition. Please choose a longer passphrase of unrelated words.',
    ],

    'failed' => 'Those credentials do not match our records.',
    'throttle' => 'Too many attempts. Please try again in :seconds seconds.',

];
