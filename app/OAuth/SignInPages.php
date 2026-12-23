<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\OAuth;

use Illuminate\Http\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The answers every step of an agent's sign-in shares (§8.24.8).
 */
final class SignInPages
{
    /**
     * 🛑 A step that cannot continue says so here, with no link onward and
     * no redirect to the client: a request that is gone, spent or claimed
     * by another browser no longer proves which redirect is the client's.
     */
    public static function expired(): Response
    {
        return new Response(
            'This sign-in has expired or was completed elsewhere. Return to the application and connect it again.',
            400,
            ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'no-store', 'X-Robots-Tag' => 'noindex, nofollow'],
        );
    }

    /** The client is known, and its document could not be fetched again just now (§8.24.11). */
    public static function unavailable(): Response
    {
        return new Response(
            'The application could not be checked just now. Reload this page in a minute.',
            503,
            ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'no-store', 'Retry-After' => '60', 'X-Robots-Tag' => 'noindex, nofollow'],
        );
    }

    /**
     * A redirect between the steps. `no-store`, because several carry a
     * one-use claim, and `no-referrer` so none leaks onward.
     */
    public static function redirect(string $url): RedirectResponse
    {
        return (new RedirectResponse($url))->withHeaders([
            'Cache-Control' => 'private, no-store',
            'Referrer-Policy' => 'no-referrer',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }
}
