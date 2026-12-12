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

];
