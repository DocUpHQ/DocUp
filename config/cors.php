<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

/*
|--------------------------------------------------------------------------
| 🛑 Cross-origin resource sharing: none (§9.3.4, Phase 38, D1-11)
|--------------------------------------------------------------------------
|
| > "Wildcard CORS MUST NOT be emitted on documentation or documentation
| > APIs."
|
| This file exists to replace Laravel's default, and its whole content is
| "match no path". Until Phase 38 there was no config/cors.php, so the
| framework's applied: `Access-Control-Allow-Origin: *` on `api/*`, which is
| the token API and the documentation search API, and an answer to every
| preflight that allowed any method and any header.
|
| No DocUp surface needs a cross-origin grant. The documentation chrome
| fetches its payload and its search results from its own origin on purpose,
| so the reader's grant cookie travels (resources/js/chrome/docup.js). The
| dashboard is one origin. An API client is a server or a CLI, which CORS
| does not govern. A browser on another site therefore gets no allowance
| for any path, and the browser enforces that.
|
| 🛑 Adding a path here is a security decision about the documentation's
| readers, not a convenience. A wildcard origin is refused by §9.3.4.
| `supports_credentials` with a reflected origin would hand another site a
| reader's session, which §8.1.4 exists to prevent. Tests\Feature\Edge\CorsTest
| fails on either.
|
*/

return [

    'paths' => [],

    'allowed_methods' => [],

    'allowed_origins' => [],

    'allowed_origins_patterns' => [],

    'allowed_headers' => [],

    'exposed_headers' => [],

    'max_age' => 0,

    'supports_credentials' => false,

];
