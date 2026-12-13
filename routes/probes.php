<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

use App\Http\Controllers\Health\LiveController;
use App\Http\Controllers\Health\ReadyController;
use App\Http\Controllers\Health\SelfTestController;
use App\Http\Controllers\MetricsController;
use App\Http\Controllers\SchemaController;
use App\Http\Middleware\RequireMetricsToken;
use Illuminate\Support\Facades\Route;

/*
|------------------------------------------------------------------------------
| The dashboard origin's probes: health, the published schema, and metrics
|------------------------------------------------------------------------------
| 🛑 Not in the `web` group (RM-169, S1-02). These are fetched by machines that
| hold no session: an orchestrator, an author's editor, a Prometheus scraper.
| In the `web` group every anonymous probe started a session and wrote a
| `sessions` row, so hammering `/_/health` grew the credential store, and a
| liveness probe depended on the session store it exists to be independent of.
|
| bootstrap/app.php registers this file with an explicit list: the edge's
| proxy trust, the dashboard's security headers, the dashboard-host check and
| the maintenance switch. Each of those already exempts or serves these routes
| by name. A middleware added to `web` later does not reach them, and that is
| the point of a list.
*/

/*
| §8.1.10's health endpoints: an orchestrator's liveness probe must not depend
| on sessions, on tenancy resolution or on anything else that could itself be
| the thing that is broken.
|
| 🛑 These replace `withRouting(health: '/up')`, which is silently IGNORED
| when `using:` is supplied - as it is in bootstrap/app.php, for the route
| ordering reason recorded there. `/up` 404'd and the compose healthcheck
| had been failing against it from the start.
*/
Route::prefix('_/health')->name('health.')->group(function (): void {
    Route::get('/', LiveController::class)->name('live');
    Route::get('ready', ReadyController::class)->name('ready');
    Route::get('self-test', SelfTestController::class)->name('self-test');
});

/*
| §8.1.11's `.docup.yaml` schema, published. Outside the session stack for the
| same reason the health endpoints are: an author's editor fetches
| this to offer completion while they write the file, and a contract that
| needed a session would not be one.
|
| 🛑 The version is in the PATH, not in a header or a query parameter. §8.1.11
| gives each contract "a two-minor deprecation policy", which only means
| anything if v1 keeps saying what it said — so a v2 is a second URL rather
| than a change to this one.
*/
Route::get('_/schema/docup-yaml/v1.json', [SchemaController::class, 'show'])->name('schema.docup-yaml.v1');

/*
| 🛑 §15.1's Prometheus endpoint, at §20.2's path: "served at the application
| root on the dashboard origin only, never on a documentation host".
|
| At the ROOT and deliberately not under `/_/`. §7.3 reserves that first segment
| on documentation hosts for request-scoped reader surfaces, and the metrics of
| an installation are not one — they are not scoped to a project at all, and
| putting them there would suggest they could be.
|
| 🛑 It never appears on a documentation host, and that is structural rather
| than checked: `routes/docs.php` declares domain-scoped groups and Laravel
| matches a route carrying a domain ahead of every route that does not, so
| `/metrics` on a documentation host is the documentation catch-all and resolves
| through the §7.3 grammar like any other path. `MetricsEndpointTest` asserts it
| by asking a documentation host for it.
|
| 🛑 Named `metrics`, which is load-bearing: `DashboardMaintenance` exempts
| this route by NAME so monitoring survives the window it exists to observe.
*/
Route::get('metrics', MetricsController::class)
    ->middleware(RequireMetricsToken::class)
    ->name('metrics');
