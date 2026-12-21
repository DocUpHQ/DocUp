<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

use App\Http\Controllers\Mcp\McpController;
use App\Http\Controllers\OAuth\AgentSignInController;
use App\Http\Controllers\OAuth\AuthorizationServerMetadataController;
use App\Http\Controllers\OAuth\AuthorizeController;
use App\Http\Controllers\OAuth\ConsentController;
use App\Http\Controllers\OAuth\ContinueAuthorizationController;
use App\Http\Controllers\OAuth\DocUpSignInController;
use App\Http\Controllers\OAuth\ProtectedResourceMetadataController;
use App\Http\Controllers\OAuth\RevokeController;
use App\Http\Controllers\OAuth\TokenController;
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
    ->middleware(['docup.trust_proxies', 'docup.security_headers', 'docup.dashboard_host', 'docup.maintenance', 'throttle:mcp_anonymous'])
    ->name('mcp.endpoint');

/*
|------------------------------------------------------------------------------
| §8.24.10's authorization server, on the dashboard host
|------------------------------------------------------------------------------
|
| The metadata documents and the token and revocation endpoints are outside
| the `web` group for the endpoint's reason: they take no cookie, so no
| browser can be made to spend somebody's session on them, and a client
| posting a form needs no CSRF token. Only `/oauth/authorize` is in `web`,
| because the reader signs in there, in a browser, with the dashboard's own
| session.
*/
Route::middleware(['docup.trust_proxies', 'docup.security_headers', 'docup.dashboard_host', 'docup.maintenance'])->group(function (): void {
    Route::get('.well-known/oauth-authorization-server', AuthorizationServerMetadataController::class)
        ->name('oauth.metadata');
    Route::get('.well-known/oauth-protected-resource/mcp/{organisation}', ProtectedResourceMetadataController::class)
        ->where('organisation', '[A-Za-z0-9][A-Za-z0-9._-]{0,63}')
        ->name('oauth.resource_metadata');
    Route::post('oauth/token', TokenController::class)
        ->middleware('throttle:oauth_token')
        ->name('oauth.token');
    Route::post('oauth/revoke', RevokeController::class)
        ->middleware('throttle:oauth_token')
        ->name('oauth.revoke');
});

/*
| §8.24.8's sign-in step, in `web` because the reader signs in with a browser
| and the dashboard session names the pending request
| (App\OAuth\PendingAuthorizations). The request is validated, the reader
| chooses how to sign in, each leg returns to `continue` with a one-use claim
| only the session that began it can take, and consent follows.
*/
Route::middleware(['web', 'docup.trust_proxies', 'docup.security_headers', 'docup.dashboard_host', 'docup.maintenance'])->group(function (): void {
    Route::get('oauth/authorize', AuthorizeController::class)
        ->middleware('throttle:oauth_authorize')
        ->name('oauth.authorize');
    Route::get('oauth/authorize/sign-in', AgentSignInController::class)
        ->name('oauth.sign_in');
    Route::get('oauth/authorize/docup', DocUpSignInController::class)
        ->middleware('auth')
        ->name('oauth.sign_in.docup');
    Route::get('oauth/authorize/continue', ContinueAuthorizationController::class)
        ->middleware('throttle:oauth_authorize')
        ->name('oauth.continue');
    // 🛑 §8.24.11's consent. The POST keeps the group's CSRF check: agreeing is the one step an attacker's page must not submit.
    Route::get('oauth/authorize/consent', [ConsentController::class, 'show'])
        ->name('oauth.consent');
    Route::post('oauth/authorize/consent', [ConsentController::class, 'store'])
        ->middleware('throttle:oauth_authorize')
        ->name('oauth.consent.store');
});
