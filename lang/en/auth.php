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

    /*
    | §8.2.4 invitation acceptance (O-01).
    */
    'invitation' => [
        'title' => 'Accept your invitation',
        'summary' => 'You have been invited to :organisation as :role, at :email.',
        'signed_in_as' => 'You are signed in as :email.',
        'accept' => 'Accept the invitation',
        'sign_in_first' => 'This address already has an account. Sign in, and you will come back here to accept.',
        'sign_in' => 'Sign in to accept',
        'name' => 'Your name',
        'password' => 'Choose a password',
        'password_help' => 'At least 10 characters, with an upper-case letter, a lower-case letter, a number and a symbol.',
        'password_confirmation' => 'Type it again',
        'create_and_accept' => 'Create my account and accept',
    ],

    'login' => [
        'title' => 'Sign in',
        'subtitle' => 'Sign in to the documentation portal',
        'email' => 'Email address',
        'password' => 'Password',
        'submit' => 'Sign in',
        'forgot' => 'Forgot your password?',
        'locale_label' => 'Locale',
        // RM-330, RM-344: why the last session ended, shown on arrival.
        'signed_out' => [
            'choice' => 'You have signed out.',
            'idle_title' => 'You were signed out',
            'idle' => 'Nothing happened for :minutes minutes, so you were signed out to keep your account safe. Sign in again to carry on.',
            'absolute' => 'Sessions end :hours hours after signing in, so you were signed out. Sign in again to carry on.',
            'ended' => 'Your session had already ended. Sign in again to carry on.',
            'close' => 'OK',
            'dismiss' => 'Dismiss',
        ],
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

    'two_factor_enrol' => [
        'title' => 'Set up two-factor authentication',
        'required_because' => 'Your account holds a role that requires it:',
        'an_administrative_role' => 'an administrative role',
        'required_installation' => 'Two-factor authentication is required across this installation.',
        'required_organisation' => 'It is required by an organisation you are a member of.',
        'blocked_until_done' => 'You will not be able to use the dashboard until this is finished.',
        'optional' => 'Two-factor authentication is not required for your account. Setting it up anyway is a good idea.',
        'already_enrolled' => 'Two-factor authentication is already set up on this account.',
        'start' => 'Start',
        'scan' => 'Scan this with an authenticator app, then enter the six-digit code it shows.',
        'manual_key' => 'Cannot scan it? Enter this key by hand:',
        'code' => 'Code from your app',
        'confirm' => 'Confirm',
        'enabled' => 'Two-factor authentication is on.',
        'save_codes' => 'Save these recovery codes somewhere safe. Each one works once, and this is the only time they are shown.',
        'continue' => 'Continue to the dashboard',
    ],

    'forgot' => [
        'title' => 'Reset your password',
        'intro' => 'We will email you a link to choose a new password.',
        'email' => 'Email address',
        'submit' => 'Send reset link',
        // RM-67: the one answer, whether or not the address has an account.
        'sent' => 'If that address belongs to an account, a link to reset its password is on its way.',
    ],

    'profile' => [
        'email_needs_step_up' => 'Confirm your password again before changing your e-mail address.',
    ],

    // RM-66: sent to the NEW address, which must answer before it counts.
    'email_change' => [
        'subject' => 'Confirm your new e-mail address for :installation',
        'line' => 'Someone signed in to your account asked to use this address for it.',
        'action' => 'Confirm this address',
        'expires' => 'The link works once, for :minutes minutes, and only while you are signed in. If you did not ask for this, ignore it: nothing changes.',
        'requested' => 'Check your new address: your e-mail address changes when you follow the link we sent there.',
        'done' => 'Your e-mail address has changed.',
        'invalid' => 'That link is not valid or has expired, so your e-mail address has not changed.',
    ],

    // RM-66: sent to the OLD address when an account's e-mail address changes.
    'email_changed' => [
        'subject' => 'The e-mail address on your :installation account changed',
        'line' => 'The e-mail address on your account is now :address.',
        'not_you' => 'If you did not make this change, contact your administrator now: whoever holds that address can reset your password.',
    ],

    // §8.18.4 (RM-630): the page an unsubscribe link opens. A GET only shows it.
    'unsubscribe' => [
        'title' => 'Unsubscribe',
        'intro_all' => 'Stop all notification email from this installation to this address.',
        'intro_one' => 'Stop email about :event from this installation to this address.',
        'submit' => 'Unsubscribe',
        'done_all' => 'You will not receive notification email from this installation.',
        'done_one' => 'You will not receive email about :event from this installation.',
    ],

    'reset' => [
        'title' => 'Choose a new password',
        'password' => 'New password',
        'password_help' => 'At least 10 characters, with an upper-case letter, a lower-case letter, a number and a symbol.',
        'confirm' => 'Confirm new password',
        'submit' => 'Save password',
        'ask_again' => 'Ask for a new link',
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
    'reader_password' => [
        'title' => 'Enter the password',
        'intro' => 'This documentation is protected by a password.',
        'username' => 'Username',
        'password' => 'Password',
        'submit' => 'Continue',
        'failed' => 'That password did not work. Please try again.',
    ],

    'agent_sign_in' => [
        'title' => 'Sign in to connect an AI agent',
        'intro' => ':client wants to read :organisation documentation for you. Sign in so it reads only what you can.',
        'docup' => 'Sign in with your DocUp account',
        'oidc' => 'Sign in with :name',
        'saml' => 'Sign in with :name',
        'password' => 'Enter the password for :name',
        'next' => 'You will be asked to agree before anything is shared.',
    ],

    'agent_consent' => [
        'title' => 'Allow this AI application?',
        'intro' => ':client wants to read :organisation documentation for you.',
        'client' => 'Application',
        'host' => 'Its address',
        'registered' => 'Registered by your organisation',
        'redirect' => 'Your answer goes to',
        'redirect_device' => 'An application on this device (:host)',
        'organisation' => 'Organisation',
        'reads' => 'What it can do',
        'reads_value' => 'Search and read the documentation you can read. It cannot change anything.',
        'lasts' => 'For how long',
        'days' => 'Up to :count days, or until you disconnect it',
        'hours' => 'Up to :count hours, or until you disconnect it',
        'sent_title' => 'What it reads leaves DocUp',
        'sent' => 'Everything it reads is sent to the service that runs :client. Allow it only if you trust :host with private documentation.',
        'sent_registered' => 'Everything it reads is sent to the service that runs :client. Allow it only if you trust that service with private documentation.',
        'allow' => 'Allow',
        'refuse' => 'Do not allow',
    ],

    'agent_approval' => [
        'title' => 'Waiting for approval',
        'intro' => 'An administrator of :organisation must approve :client before you can connect it. They have been asked.',
        'again' => 'Check again',
        'later' => 'Once they approve it, reload this page. If it has expired, connect again from the application.',
        'refused_title' => 'This application is not allowed',
        'refused_intro' => 'An administrator of :organisation has decided that :client may not read its documentation.',
        'refused_later' => 'Ask them if you think this is a mistake. You can close this page.',
        'address' => 'Its address is :host.',
    ],

    'reader_sign_in' => [
        'title' => 'Sign in to continue',
        'intro' => 'This documentation is private. Sign in with your :directory account.',
        'username' => 'Username',
        'password' => 'Password',
        'submit' => 'Sign in',
        'failed' => 'That username and password did not work. Please try again.',
    ],

    'failed' => 'Those credentials do not match our records.',
    'throttle' => 'Too many attempts. Please try again in :seconds seconds.',

];
