<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

/*
| 🛑 §9.5.3: reader-facing 404, 401, 403 and 503 pages and the chrome's own
| strings use the DOCUMENTATION's language, not the operator's (Phase 43,
| RM-20 D1-06). These files are chosen by the language segment of the URL a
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
    ],
    'sign_in' => [
        'title' => 'Sign in to continue',
        'heading' => 'This page needs you to sign in',
        'body' => 'You are not signed in, or your sign-in has expired.',
        'action' => 'Sign in',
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
    ],

    /*
    | The reader chrome's own strings, delivered to resources/js/chrome/docup.js
    | in the `/_/addons` payload so the chrome speaks the page's language.
    */
    'chrome' => [
        'search' => 'Search',
        'search_placeholder' => 'Search the documentation',
        'search_results' => 'Search results',
        'no_results' => 'No results',
        'close' => 'Close',
        'versions' => 'Versions',
        'languages' => 'Languages',
        'downloads' => 'Downloads',
        'outdated' => 'You are reading an old version of this documentation.',
        'latest' => 'Read the latest version',
        'preview' => 'This is a preview build.',
        'sign_in' => 'Sign in',
        'sign_out' => 'Sign out',
    ],
];
