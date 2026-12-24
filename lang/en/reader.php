<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

/*
| 🛑 §9.5.3: reader-facing 404, 401, 403 and 503 pages and the chrome's own
| strings use the DOCUMENTATION's language, not the operator's (RM-20
| D1-06). These files are chosen by the language segment of the URL a
| reader asked for (App\Serving\ReaderPages::locale()), never by the
| dashboard's locale and never by `Accept-Language`, which §8.6.13 keeps out
| of documentation responses so they stay cacheable.
|
| A language with no file here falls back to English. Add a language by
| copying this file to lang/<code>/reader.php; ReaderPagesTest fails if a key
| is missing from any translation.
*/

return [
    'not_found' => [
        'title' => 'Not found',
        'heading' => 'That page is not here',
        'body' => 'The link may be out of date, or the page may have been removed in a newer version of this documentation.',
        'sign_in_prompt' => 'Have access to this documentation?',
    ],
    'sign_in' => [
        'title' => 'Sign in to continue',
        'heading' => 'This page needs you to sign in',
        'body' => 'You are not signed in, or your sign-in has expired.',
        'action' => 'Sign in',
    ],
    // RM-505: a share link that has a password.
    'share_password' => [
        'title' => 'Password needed',
        'heading' => 'This link needs a password',
        'body' => 'Whoever sent you this link has the password. You type it once in this browser.',
        'label' => 'Password',
        'action' => 'Continue',
        'failed' => 'That password is not right. Check it with whoever sent you the link.',
    ],
    'share_password_accepted' => [
        'title' => 'Password accepted',
        'heading' => 'Password accepted',
        'body' => 'This browser can now read what the link covers.',
        'action' => 'Continue',
    ],
    'forbidden' => [
        'title' => 'Not available to you',
        'heading' => 'You do not have access to this page',
        'body' => 'You are signed in, but this documentation has not been shared with you. Ask its owner for access.',
    ],
    'unavailable' => [
        'title' => 'Temporarily unavailable',
        'heading' => 'Sign-in is temporarily unavailable',
        'body' => 'This documentation is protected by :provider, and that provider is not responding. Your access has not changed; the site cannot check it right now, so it is refusing rather than guessing. Please try again in a few minutes.',
        'administrators' => 'For administrators: the dashboard, where the project’s Access page shows the provider’s state',
    ],

    /*
    | The reader chrome's own strings, delivered to resources/js/chrome/docup.js
    | in the `/_/addons` payload so the chrome speaks the page's language.
    */
    'chrome' => [
        // Placeholders are `:name`; resources/js/chrome/docup.js fills them.
        'skip' => 'Skip to the page',
        'page_start' => 'Start of the page',
        'documentation' => 'Documentation',
        'search' => 'Search',
        'search_label' => 'Search this documentation',
        'search_prompt' => 'Type to search.',
        'search_not_configured' => 'Search is not configured for this project.',
        'search_unavailable' => 'Search is unavailable.',
        'search_busy' => 'Search is busy. Try again in a moment.',
        'search_one_result' => '1 result',
        'search_results' => ':count results',
        'version' => 'version',
        'feedback_question' => 'Was this page helpful?',
        'feedback_yes' => 'Yes',
        'feedback_no' => 'No',
        'feedback_thanks' => 'Thank you.',
        'feedback_not_recorded' => 'Not recorded — this site has not been given consent to measure.',
        'feedback_not_sent' => 'Not sent — your browser declined to send it. Try again?',
        'banner_old_version' => 'You are reading version :version, which is not the current version.',
        'banner_development_version' => 'This is the development version (:version). It may describe unreleased behaviour.',
        'banner_pull_request' => 'This is a pull-request build. It is not published documentation.',
        'banner_page_untranslated' => 'This page is not available in :requested.',
        'this_language' => 'this language',
        'action_old_version' => 'Go to the current version',
        'action_page_untranslated' => 'Read it in another language',
        'action_default' => 'Go there',
        // RM-786 (B40-12): the version list's note and the API reference notices.
        'version_page_absent' => 'page not in this version',
        'collection' => 'Projects',
        'api_viewer_unavailable' => 'The API reference viewer is not available. The document above describes every operation.',
        'api_document_unavailable' => 'The API document could not be loaded.',
        'api_try_it_out' => 'Try it out sends requests from your browser to :origins. Whether they succeed is up to that API\'s own CORS settings. Anything you type stays in this page.',
    ],
];
