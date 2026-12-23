<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

/*
|------------------------------------------------------------------------------
| One request with a large body, in a thread kept for them (SPEC 9.3.5, RM-478)
|------------------------------------------------------------------------------
| deploy/Caddyfile gives FrankenPHP this file as a `worker`, which is the only
| way FrankenPHP has to keep some of its threads for some addresses.
|
| 🛑 It answers ONE request and ends. SPEC 11.3 does not run DocUp as a
| long-lived worker, because state would pass from one request to the next. A
| script that ends takes its state with it, and FrankenPHP starts it again.
| Nothing of the application is loaded before the request arrives.
*/

frankenphp_handle_request(static function (): void {
    // The front controller's own names. The request brings this file's, and
    // Laravel works out the application's base address from them.
    $_SERVER['SCRIPT_FILENAME'] = dirname(__DIR__).'/public/index.php';
    $_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'] = '/index.php';

    require $_SERVER['SCRIPT_FILENAME'];
});
