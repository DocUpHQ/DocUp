<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Serving;

use App\Http\Middleware\TrustEdgeProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * A proxy in front of the application whose forwarded client addresses are
 * being ignored.
 *
 * 🛑 RM-172 (S1-14). With `DOCUP_TRUSTED_PROXIES` empty, a reverse proxy the
 * operator added in front of the application makes every visitor the proxy's
 * one address, and every per-client limit becomes one bucket for the whole
 * internet: five wrong guesses from a stranger close a password-protected
 * project to everyone. {@see TrustEdgeProxies} reports
 * what it sees here and `docup:doctor` fails on it.
 */
final class IgnoredForwarding
{
    private const string KEY = 'docup:edge:ignored-forwarding';

    /**
     * Remember the peer if this request looks like an ignored proxy's.
     *
     * A forwarded header arriving from a private or loopback peer is that
     * proxy. A public peer sending the header is a client writing its own and
     * is not recorded, so a stranger cannot make the doctor fail.
     */
    public static function notice(Request $request): void
    {
        $peer = $request->server->get('REMOTE_ADDR');

        if (! $request->headers->has('X-Forwarded-For') || ! is_string($peer) || ! IpUtils::isPrivateIp($peer)) {
            return;
        }

        // `add`, so a busy installation writes the key once a day, not per request.
        Cache::add(self::KEY, $peer, now()->addDay());
    }

    /** The proxy seen in the last day, or null. */
    public static function seenFrom(): ?string
    {
        $peer = Cache::get(self::KEY);

        return is_string($peer) ? $peer : null;
    }

    /** Forget it, once the setting is fixed or for a test. */
    public static function forget(): void
    {
        Cache::forget(self::KEY);
    }
}
