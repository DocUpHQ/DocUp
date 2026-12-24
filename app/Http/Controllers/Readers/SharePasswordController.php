<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Readers;

use App\Auth\Providers\ReaderCredentials;
use App\Readers\ReaderCookies;
use App\Readers\ReaderHandoff;
use App\Readers\ReaderInput;
use App\Readers\ReaderRejection;
use App\Serving\ReaderPages;
use App\Serving\RoutingSnapshotLoader;
use App\Serving\TransportSecurity;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * §8.12.16 (RM-505): the password page of a share link that has one, on the
 * documentation host the link is for.
 *
 * A link could be issued with a password and then never opened: the reader
 * was sent to a sign-in meant for another kind of reader, and the only thing
 * that worked was a password appended to every address by hand, where it
 * reached every proxy log and left every asset refused. Here the password is
 * typed once; the share cookie then carries a keyed proof of it
 * ({@see ReaderCredentials::passwordProof()}), bound to that one link, and
 * every request still checks the link's own scope, expiry and revocation.
 */
final readonly class SharePasswordController
{
    /**
     * @param  RoutingSnapshotLoader  $snapshots  the host's routing snapshot, the serving path's
     * @param  ReaderCredentials  $credentials  the one reader of share links
     */
    public function __construct(
        private RoutingSnapshotLoader $snapshots,
        private ReaderCredentials $credentials,
    ) {}

    /** The form, for the page the reader was going to. */
    public function create(Request $request): Response
    {
        $returnPath = ReaderHandoff::safeReturnPath(ReaderInput::string($request->query('return')) ?? '/');

        return self::page($returnPath, failed: false, status: 200);
    }

    /**
     * Check the password once and, if it is right, add its proof to the
     * share cookie and offer the reader the way on.
     */
    public function store(Request $request): Response
    {
        $returnPath = ReaderHandoff::safeReturnPath(ReaderInput::string($request->input('return')) ?? '/');
        [$secret] = ReaderCookies::shareParts(ReaderInput::string($request->cookies->get(ReaderCookies::SHARE)));
        $password = ReaderInput::string($request->input('password'));

        $snapshot = $this->snapshots->load((string) $request->getHost());

        TransportSecurity::remember($request, $snapshot); // §8.10.19, applied on the way out (RM-807, B22-11)
        $match = $snapshot->servable ? $snapshot->matchFor($returnPath) : null;

        if ($secret === null || $match === null) {
            return ReaderRejection::notFound();
        }

        // Opened already: its use was counted when it became the cookie (RM-503).
        $credential = $this->credentials->resolve($secret, 'shared_link', $match->mount->project->id, opened: true);

        if ($credential === null) {
            return ReaderRejection::notFound();
        }

        /*
         * 🛑 Checked once, behind the link's own rate limit, for each link
         * and each address: the same check, and the same limit, the driver
         * applied when the password arrived on every request.
         */
        if ($credential['passworded'] && ($password === null
            || ! $this->credentials->passwordMatches($credential['id'], $password, $request->ip()))) {
            return self::page($returnPath, failed: true, status: 401);
        }

        $proof = $credential['passworded'] ? ReaderCredentials::passwordProof($credential['id'], $secret) : null;

        return (new \Illuminate\Http\Response(
            ReaderPages::sharePasswordAccepted(ReaderPages::languageOfPath($returnPath), $returnPath),
            200,
            self::headers(),
        ))->withCookie(ReaderCookies::share($secret, $credential['expiresIn'], $proof));
    }

    private static function page(string $returnPath, bool $failed, int $status): Response
    {
        return new Response(
            ReaderPages::sharePassword(ReaderPages::languageOfPath($returnPath), $returnPath, $failed),
            $status,
            self::headers(),
        );
    }

    /** @return array<string, string> */
    private static function headers(): array
    {
        return [
            'Content-Type' => 'text/html; charset=utf-8',
            'Cache-Control' => 'private, no-store',
            'Vary' => 'Cookie',
            'X-Robots-Tag' => 'noindex, nofollow',
            'Referrer-Policy' => 'no-referrer',
        ];
    }
}
