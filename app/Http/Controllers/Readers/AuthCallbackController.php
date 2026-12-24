<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Readers;

use App\Audit\ActorType;
use App\Audit\Audit;
use App\Models\Project;
use App\Models\ReaderIdentity;
use App\Models\User;
use App\Readers\HandoffRefused;
use App\Readers\HandoffRejection;
use App\Readers\ReaderCookies;
use App\Readers\ReaderHandoff;
use App\Readers\ReaderHandoffState;
use App\Readers\ReaderRejection;
use App\Readers\ReaderSessions;
use App\Serving\RoutingSnapshotLoader;
use App\Serving\TransportSecurity;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * §20.2's `/_/auth/callback`: §8.12.10's step 3, on the documentation origin.
 *
 * 🛑 **This is where §18.10 stops being a dependency**, and the reasoning is
 * worth having beside the code because the assumption is still unverified.
 *
 * §18 records: "A `__Host-`, `SameSite=Lax`, HttpOnly grant cookie is sent on
 * the top-level 302 back from the dashboard to the documentation origin, in
 * Chrome, Firefox and Safari under the strictest third-party cookie blocking."
 * Its *if wrong* column already names the remedy: "The callback serves a tiny
 * same-origin interstitial that sets the cookie and navigates with
 * `location.replace()`. One extra paint per domain, no model change."
 *
 * The remedy ships **unconditionally**, so the assumption's outcome
 * changes nothing:
 *
 * 1. It cannot be verified here. Safari and Firefox under their strictest
 *    settings are not available to this build, and shipping the un-mitigated
 *    form would mean shipping a feature whose failure mode is an infinite
 *    redirect loop in a browser nobody tested.
 * 2. The interstitial is strictly better regardless. A 302 that silently loses
 *    its cookie produces a loop with no error anywhere; a document that sets
 *    the cookie and then navigates gives the next request somewhere to notice
 *    (a callback with no state cookie) and the reader a page that explains
 *    itself ({@see ReaderRejection::cookiesBlocked()}).
 * 3. The cost is one paint per origin per session — once every eight to
 *    twenty-four hours — against a redirect that was going to happen anyway.
 *
 * 🛑 So §18.10 should be recorded as **not depended upon** rather than left
 * open: the mitigation is the default, and verifying the assumption later would
 * only ever let somebody remove a safety net. That is a proposed amendment
 * (§1.1), not a silent divergence.
 */
final readonly class AuthCallbackController
{
    /**
     * @param  RoutingSnapshotLoader  $snapshots  the host's routing snapshot, the serving path's
     *                                            one database read (§8.9.1)
     * @param  ReaderHandoff  $handoff  §8.12.10's handoff between the dashboard and a documentation
     *                                  origin
     * @param  ReaderSessions  $sessions  the server-side reader sessions (§12.4)
     */
    public function __construct(
        private RoutingSnapshotLoader $snapshots,
        private ReaderHandoff $handoff,
        private ReaderSessions $sessions,
    ) {}

    /**
     * Redeem the handoff code on the documentation origin and open the reader's session there
     * (§8.12.10, step 3).
     */
    public function __invoke(Request $request): Response
    {
        $response = $this->answer($request);

        /*
         * 🛑 §8.12.10 and §14.1 (RM-490): the window this lands in loses its
         * opener, so script on this documentation host that opened the
         * handoff cannot read the code from the address. Set here, not by
         * middleware, because a documentation route runs its group's fixed
         * middleware and nothing else (§8.9.6); the dashboard's steps use
         * {@see \App\Http\Middleware\SeverOpener}.
         */
        $response->headers->set('Cross-Origin-Opener-Policy', 'same-origin');

        return $response;
    }

    private function answer(Request $request): Response
    {
        $snapshot = $this->snapshots->load((string) $request->getHost());
        TransportSecurity::remember($request, $snapshot); // §8.10.19, applied on the way out (RM-807, B22-11)

        if (! $snapshot->servable || $snapshot->domainId === null) {
            return ReaderRejection::notFound();
        }

        $code = $request->query('code');
        $state = ReaderHandoffState::fromCookie($request->cookies->get(ReaderCookies::STATE));

        if (! is_string($code) || $code === '' || $state === null) {
            /*
             * 🛑 A missing state cookie is indistinguishable from a reader
             * whose browser dropped it, so it gets the same visible page the
             * loop breaker gives rather than a 404. There is nothing to probe
             * here: reaching this point with no cookie reveals only that the
             * endpoint exists, which §20.2 publishes.
             *
             * 🛑 And a code that arrives here without its verifier is spent
             * (RM-490). It is in a browser that did not ask for it, which is
             * exactly where script that chose the challenge would want it;
             * the reader who did ask signs in again.
             */
            if (is_string($code) && $code !== '') {
                $this->handoff->spend($code);
            }

            /*
             * Logged, not audited: this route has no limiter, and a row in the
             * chain per request is what RM-511 took away from unknown codes.
             * Before, it left no trace at all (RM-789, B03-13).
             */
            Log::info('A reader handoff was refused: '.HandoffRejection::NoState->value, ['host' => $request->getHost()]);

            return ReaderRejection::cookiesBlocked();
        }

        /*
         * The project, from the mount covering where the reader was going —
         * the same question {@see AuthStartController} asked, answered the same
         * way so the two halves cannot disagree about which project the code
         * was minted for.
         */
        $match = $snapshot->matchFor($state->returnPath);

        if ($match === null) {
            return ReaderRejection::notFound();
        }

        $projectId = $match->mount->project->id;

        try {
            $redeemed = $this->handoff->redeem(
                code: $code,
                projectId: $projectId,
                domainId: $snapshot->domainId,
                verifier: $state->verifier,
            );
        } catch (HandoffRefused $refused) {
            /*
             * 🛑 §8.22's chain gets the reason; the reader gets §8.12.23's
             * default and nothing else. The organisation is known because the
             * snapshot resolved, so the event has a chain to append to.
             *
             * 🛑 Except for a code that matches nothing (RM-511). A made-up
             * code with a home-made state cookie wrote a permanent row into
             * the organisation's own chain on every request, so one tenant
             * could be singled out; this route, on the documentation host,
             * has no limiter of its own to stop it.
             */
            if ($refused->rejection !== HandoffRejection::UnknownCode) {
                Audit::record(
                    action: 'reader.handoff.refused',
                    actorType: ActorType::System,
                    organisationId: $match->mount->project->organisationId,
                    subjectType: 'project',
                    subjectId: $projectId,
                    payload: ['reason' => $refused->rejection->value],
                );
            }

            return ReaderRejection::notFound();
        }

        /*
         * 🛑 Either a dashboard member or a provider-vouched reader, and
         * **exactly one** — the table's CHECK guarantees it, so the branch here
         * is a read of which column is set rather than a decision.
         *
         * `ReaderSessions::establish()` takes `User|ReaderIdentity`, the seam that
         * makes the second case two lines rather than a refactor.
         */
        $subject = $redeemed['userId'] !== null
            ? User::query()->find($redeemed['userId'])
            : ReaderIdentity::query()->withoutGlobalScopes()->find($redeemed['readerIdentityId']);

        $project = Project::query()->withoutGlobalScopes()->find($projectId);

        if ((! $subject instanceof User && ! $subject instanceof ReaderIdentity) || ! $project instanceof Project) {
            return ReaderRejection::notFound();
        }

        /*
         * 🛑 A deprovisioned reader identity establishes nothing, checked
         * here as well as at provisioning. The two are different moments: that
         * one is a login, this one is a code redeemed up to thirty seconds
         * later, and an operator who deprovisioned a reader in between should
         * win.
         */
        if ($subject instanceof ReaderIdentity && $subject->deprovisioned_at !== null) {
            return ReaderRejection::notFound();
        }

        $established = $this->sessions->establish(
            project: $project,
            domainId: $snapshot->domainId,
            subject: $subject,
            // The snapshot's own sum, so this record and the grants minted
            // later use one definition of the combined epoch (RM-79).
            combinedEpoch: $match->mount->project->combinedEpoch(),
        );

        /*
         * 🛑 **The interstitial, not a redirect.** See the class note: the
         * cookies are set on a document this origin serves, and the navigation
         * happens from inside it.
         *
         * `location.replace()` rather than `assign()` so the callback URL — the
         * one carrying a spent code — does not enter the history. A reader
         * pressing Back would otherwise re-request it, get a refusal for an
         * already-used code, and see a 404 where they expected the page they
         * came from.
         *
         * 🛑 And the `<meta refresh>` beside it is the no-JavaScript path.
         * Documentation readers with scripting disabled are a real population,
         * and a sign-in that needs JavaScript to complete would exclude them
         * from private documentation entirely.
         */
        $response = new Response(
            self::interstitial($state->returnPath),
            200,
            [
                'Content-Type' => 'text/html; charset=utf-8',
                'Cache-Control' => 'private, no-store',
                'Vary' => 'Cookie',
                'X-Robots-Tag' => 'noindex, nofollow',
                /*
                 * 🛑 **This header matters more here than anywhere else in the
                 * product.** This document's own URL carries the handoff code
                 * in its query string, and the next thing that happens is a
                 * navigation away from it — which would otherwise send this URL
                 * as the `Referer`, into the access log of whatever the
                 * documentation page loads. The code is spent by then, but
                 * §8.12.10's thirty-second window and a clock skew are not a
                 * margin worth relying on, and a spent code in a third party's
                 * log is still a record of who read what.
                 */
                'Referrer-Policy' => 'no-referrer',
                /*
                 * 🛑 This one page is the only HTML the application itself
                 * serves on a documentation origin, so it carries its own
                 * CSP — and a strict one, which §8.14.15's "permissive by
                 * default" rule does not cover because that rule is about
                 * *documentation*. Nothing here loads anything.
                 */
                'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; script-src 'unsafe-inline'; base-uri 'none'; form-action 'none'",
            ],
        );

        $response->headers->setCookie(ReaderCookies::session($established['handle']));

        /*
         * 🛑 The state cookie is cleared here, which is what makes the attempt
         * counter mean something: a handoff that got this far succeeded, so the
         * next one starts from zero. Leaving it would make the second genuine
         * sign-in of the day look like a retry.
         */
        $response->headers->setCookie(ReaderCookies::forget(ReaderCookies::STATE));

        return $response;
    }

    /**
     * The interstitial document.
     *
     * 🛑 The destination is a **path** that {@see ReaderHandoff::safeReturnPath()}
     * has already normalised, and it is escaped again on the way into both the
     * HTML attribute and the JavaScript string. Two encodings for two contexts:
     * `htmlspecialchars` for the `<meta>` and `json_encode` for the script, so
     * neither a quote nor a `</script>` in a path can break out.
     */
    private static function interstitial(string $returnPath): string
    {
        $html = htmlspecialchars($returnPath, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $js = (string) json_encode($returnPath, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);

        return <<<HTML
        <!DOCTYPE html>
        <html lang="en"><head><meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta http-equiv="refresh" content="0; url={$html}">
        <title>Signing in…</title>
        <style>body{font:16px/1.6 system-ui,sans-serif;margin:0;padding:3rem 1.5rem}</style>
        </head><body>
        <p>Signing in… <a href="{$html}">continue</a>.</p>
        <script>location.replace({$js});</script>
        </body></html>
        HTML;
    }
}
