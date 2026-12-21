<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

use App\Http\Controllers\Mcp\McpController;
use Illuminate\Support\Facades\Route;

/*
|------------------------------------------------------------------------------
| §8.24.2's MCP endpoints, one per organisation, on the dashboard host
|------------------------------------------------------------------------------
| 🛑 Required outside the `web` group, so the endpoint carries no session,
| cookie or CSRF middleware: "Credentials MUST arrive only as `Authorization:
| Bearer`, never in a cookie … so a browser cannot be made to call the
| endpoint with anybody's session." An architecture test holds the route's
| middleware to this list.
|
| `docup.security_headers` outermost, so every refusal carries the dashboard's
| headers; `docup.dashboard_host` so the endpoint answers on the dashboard
| origin only (§8.9.5); `docup.maintenance` because §15.3 takes the dashboard's
| other doors down during an upgrade and an agent's read is no different.
|
| One route for every method: the controller answers POST and the CORS
| preflight, and 405 to anything else, after the Origin check, so a request
| with a foreign Origin learns nothing from the method it used.
*/
Route::match(['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'], 'mcp/{organisation}', McpController::class)
    ->where('organisation', '[A-Za-z0-9][A-Za-z0-9._-]{0,63}')
    ->middleware(['docup.trust_proxies', 'docup.security_headers', 'docup.dashboard_host', 'docup.maintenance'])
    ->name('mcp.endpoint');
