<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Readers;

use App\Auth\Providers\ReaderCredentials;
use App\Readers\PkceChallenge;
use App\Readers\ReaderCookies;
use App\Readers\ReaderHandoff;
use App\Readers\ReaderHandoffState;
use App\Readers\ReaderInput;
use App\Readers\ReaderRejection;
use App\Readers\SignInMethods;
use App\Serving\RoutingSnapshotLoader;
use App\Serving\TransportSecurity;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * §20.2's `/_/auth/start`: the documentation origin's half of §8.12.10, step 1.
 *
 * 🛑 **On the documentation origin, and the PKCE verifier never leaves it.**
 * That is the whole shape of the handoff: the secret that redeems the code lives
 * in a `__Host-` cookie on the origin that will use it, so the code travelling
 * through the dashboard and back through a URL is worthless to anybody who
 * intercepts it.
 *
 * 🛑 **No session, no CSRF token, no `web` group** — `routes/docs.php`'s own
 * note says why, and this endpoint is the first thing on that origin that sets
 * a cookie at all. It sets exactly one, `__Host-docup_state`, which carries no
 * authority: a stolen verifier redeems nothing without a code, and a code is
 * minted only for a signed-in dashboard user.
 */
final readonly class AuthStartController
{
    /**
     * @param  RoutingSnapshotLoader  $snapshots  the host's routing snapshot, the serving path's
     *                                            one database read (§8.9.1)
     * @param  ReaderHandoff  $handoff  §8.12.10's handoff between the dashboard and a documentation
     *                                  origin
     * @param  SignInMethods  $methods  which of the project's sign-in methods serves a page
     * @param  ReaderCredentials  $credentials  the one reader of share links, for a link's password page
     */
    public function __construct(
        private RoutingSnapshotLoader $snapshots,
        private ReaderHandoff $handoff,
        private SignInMethods $methods,
        private ReaderCredentials $credentials,
    ) {}

    /**
     * Begin a reader's sign-in from the documentation origin, keeping the PKCE verifier there
     * (§8.12.10, step 1).
     */
    public function __invoke(Request $request): Response
    {
        $snapshot = $this->snapshots->load((string) $request->getHost());
        TransportSecurity::remember($request, $snapshot); // §8.10.19, applied on the way out (RM-807, B22-11)

        /*
         * 🛑 §8.9.3's hard 404 applies here too. An unknown or unservable host
         * has no origin to establish a session on, and answering anything else
         * would make this endpoint a probe for which hostnames the installation
         * knows about.
         */
        if (! $snapshot->servable || $snapshot->domainId === null) {
            return ReaderRejection::notFound();
        }

        /*
         * 🛑 Where the reader was going, **from the path they asked for and
         * normalised before it is stored**. A `return` parameter is accepted
         * because the reader's own browser supplies it and it is a path on
         * this origin; {@see ReaderHandoff::safeReturnPath()} is what keeps it
         * from becoming an origin, and §8.12.10's rule about the *return URL*
         * is satisfied by the other half — the origin comes from the domain
         * row at redemption and is never carried here at all. A `return`
         * given as a list is read as none (§8.12.23), never cast.
         */
        $returnPath = ReaderHandoff::safeReturnPath(
            ReaderInput::string($request->query('return')) ?? self::cameFrom($request) ?? '/',
        );

        /*
         * Which project? The one whose mount covers the path the reader was
         * trying to reach. A documentation host may carry mounts from several
         * projects (§8.7), so "this host's project" is not a question with one
         * answer — and establishing a session for the wrong one would send the
         * reader back to a page they still cannot read.
         */
        $match = $snapshot->matchFor($returnPath);

        if ($match === null) {
            return ReaderRejection::notFound();
        }

        /*
         * 🛑 A share link with a password is answered on this host, by its own
         * page (RM-505). Sent on from here, its reader reached a sign-in meant
         * for another kind of reader, and the link could never be opened.
         */
        [$shareSecret, $shareProof] = ReaderCookies::shareParts(ReaderInput::string($request->cookies->get(ReaderCookies::SHARE)));

        if ($shareSecret !== null) {
            $credential = $this->credentials->resolve($shareSecret, 'shared_link', $match->mount->project->id, opened: true);

            if ($credential !== null && $credential['passworded']
                && ! ReaderCredentials::passwordProven($credential['id'], $shareSecret, $shareProof)) {
                return new RedirectResponse(
                    '/_/auth/share?'.http_build_query(['return' => $returnPath], '', '&', PHP_QUERY_RFC3986),
                    302,
                    ['Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer'],
                );
            }
        }

        /*
         * 🛑 No start-side loop breaker (RM-496). It counted starts in the
         * state cookie and, at the third within five minutes, told the reader
         * their browser had blocked cookies: wrong every time, because the
         * cookie that carried the count is the proof the browser kept it. A
         * reader who went back to find their password twice, or opened three
         * private tabs, was locked out. The loop it guarded against cannot
         * happen: since §8.12.24's amendment a refusal is a page with a link,
         * and nothing redirects to this leg by itself. A browser that drops the
         * state cookie gets the callback's own explanation (§18.10).
         */
        $state = ReaderHandoffState::fromCookie($request->cookies->get(ReaderCookies::STATE));

        $pkce = PkceChallenge::create();

        $next = new ReaderHandoffState(
            verifier: $pkce->verifier,
            returnPath: $returnPath,
            attempt: ($state->attempt ?? 0) + 1,
        );

        /*
         * 🛑 Which leg of the dashboard to send the reader to, decided here
         * because this is where the project is already resolved.
         *
         * An active `oidc` or `saml` binding means the project's readers
         * authenticate at an identity provider, so the member handoff — which
         * is behind `auth` — would bounce them to a dashboard login they have
         * no account for. With no such binding, the member handoff stands.
         *
         * 🛑 The PKCE verifier cookie is set either way and the final hop is
         * `/_/auth/callback` either way, so §8.12.10's mechanism is untouched:
         * every provider leg ends by minting the same handoff code this origin
         * is already waiting for. That is what kept this a choice of URL rather
         * than a second session mechanism — and it is why adding SAML in Phase
         * 25 was one more entry in the list below rather than a new flow.
         *
         * 🛑 Which method, where a project has several, is
         * {@see SignInMethods}' answer: the one the page's own rule names.
         *
         * 🛑 `ldap` and `password` too (RM-25 O-04). A list naming only the two
         * drivers with an identity provider to visit would send a reader of an
         * LDAP- or password-protected project who followed the sign-in link to the
         * member handoff and a dashboard login they have no account
         * for. Both are credential pages on the dashboard host (§8.14.12), and
         * both end in the same handoff code this origin is waiting for.
         */
        $viaProvider = $this->methods->forPath($snapshot, $returnPath)?->type;

        $redirect = new RedirectResponse(match ($viaProvider) {
            null => $this->handoff->startUrl($snapshot->domainId, $pkce->challenge, $returnPath),
            'ldap', 'password' => $this->handoff->credentialPageUrl(
                $viaProvider,
                $snapshot->domainId,
                $pkce->challenge,
                $returnPath,
            ),
            default => $this->handoff->providerStartUrl(
                $viaProvider === 'saml' ? 'saml' : 'oidc',
                $snapshot->domainId,
                $pkce->challenge,
                $returnPath,
            ),
        });

        return $redirect
            ->withCookie(ReaderCookies::state($next->toCookie()))
            /*
             * 🛑 Never cached, anywhere. This response carries a `Set-Cookie`
             * holding a one-use secret; a shared cache storing it would hand
             * the next reader somebody else's verifier. §9.3.2's rule about
             * private content is the same rule.
             */
            ->withHeaders([
                'Cache-Control' => 'private, no-store',
                'Vary' => 'Cookie',
                'X-Robots-Tag' => 'noindex, nofollow',
            ]);
    }

    /**
     * The path of the page the reader clicked "Sign in" on, where no `return`
     * was given (RM-402).
     *
     * Every 404 page links here with no path, so that the page is the same
     * bytes for every missing address and for a private one (§8.12.23). The
     * browser says where the click came from in `Referer`, and that is read
     * only when it is this origin: another origin's page has no say in where
     * a sign-in on this one returns. Its path is a path on this origin, the
     * same thing `return` carries, and {@see ReaderHandoff::safeReturnPath()}
     * holds it to the same rules. A browser that sends no `Referer` returns
     * the reader to `/`, as before.
     */
    private static function cameFrom(Request $request): ?string
    {
        $referer = ReaderInput::string($request->headers->get('referer'));
        $parts = $referer === null ? false : parse_url($referer);

        if (! is_array($parts)) {
            return null;
        }

        $port = (int) $request->getPort();
        $sameOrigin = ($parts['scheme'] ?? null) === $request->getScheme()
            && strtolower($parts['host'] ?? '') === strtolower($request->getHost())
            && ($parts['port'] ?? null) === (in_array($port, [80, 443], true) ? null : $port);

        return $sameOrigin ? ($parts['path'] ?? '/') : null;
    }
}
