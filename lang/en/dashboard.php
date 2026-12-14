<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

return [

    /*
    | RM-24 (O-03): the landing page after sign-in. 🛑 §9.5.2: every
    | user-visible string comes from a message file.
    */
    'home' => [
        'title' => 'Your organisations',
        'intro' => 'Choose an organisation to open its projects.',
        'empty' => 'You do not hold a role in any organisation yet. An administrator of one can invite you.',
        'open' => 'Open projects',
        'sign_out' => 'Sign out',
    ],

    /*
    | An organisation's project list (RM-71, §9.5.2).
    */
    'projects' => [
        'empty' => 'No projects yet.',
    ],

    /*
    | The theme screen's flash messages and errors (RM-19 D1-01).
    */
    'theme' => [
        'not_json' => 'The tokens must be a JSON object of token names and values.',
        'unreadable' => 'The upload could not be read.',
        'published' => 'Revision :number is live. Readers receive it on their next page load.',
        'uploaded' => 'Stored as :hash. Use that hash as the value of an asset token.',
    ],

    /*
    | The reader-chrome settings screen (RM-55 D1-03, RM-111 A-12).
    */
    'reader_chrome' => [
        'saved' => 'Saved. Readers see the change on their next page load.',
    ],

];
