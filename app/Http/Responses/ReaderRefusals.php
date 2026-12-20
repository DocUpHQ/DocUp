<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Responses;

use App\Access\AccessDecision;
use App\Access\ReaderGate;
use App\Http\Middleware\RejectNonCanonicalPath;
use App\Serving\CachePolicy;
use App\Serving\NotFoundChain;
use App\Serving\PublicExistence;
use App\Serving\ReaderPages;
use App\Serving\SnapshotMount;
use App\Serving\SnapshotVersion;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * 🛑 §8.12.23's refusals on a documentation origin: the concealed 404, the
 * decided refusal and the sign-in challenge.
 *
 * One home for them, because two surfaces answer for the same page: the
 * document proxy, and §8.24.16's `/_/md/`, which MUST be "authorised exactly
 * as the page". A private page's Markdown refused with anything but the
 * page's own refusal would tell a prober which pages exist, so the second
 * surface does not get a copy of this code that could drift: it calls the
 * same methods, and `MarkdownAlternateTest` compares the two responses byte
 * for byte.
 *
 * Moved here unchanged from `DocumentController`, which delegates to it.
 */
final class ReaderRefusals
{
    /**
     * 🛑 §8.12.23's refusal, with the status the decision already chose.
     *
     * > "The denial outcome is decided by the request's **authorisation
     * > state**, never by its `Accept` or `Sec-Fetch-*` headers; those choose
     * > only the *representation* of an already-decided outcome (§8.12.24)."
     *
     * So this method chooses no status. {@see AccessDecision::$status} is
     * already 404, 403, 401 or 503 and this is where that number becomes a
     * response — which is the whole reason the status lives on the decision
     * rather than being computed by each of the four surfaces.
     *
     * 🛑 **Private cache directives, always.** §9.3.2 and the §17 exit
     * criterion both: a refusal about something private "carries private cache
     * directives on both axes with no cache tag".
     * {@see CachePolicy::forAbsence()} already makes that decision from the
     * project and version, and the third argument is the decision's — a 404
     * that §12 used to hide something is never publicly cacheable, however
     * cacheable an ordinary 404 is (§8.11.8).
     *
     * 🛑 **A 404 about something whose existence is private is concealed,
     * for every reader** (S2-08). It is the answer an unknown slug gets, and
     * it has to be that answer exactly — no `access.` rule, no decision
     * header — or the difference is the disclosure. Authenticated readers
     * are included because the project's `deny_status` of 404 is the
     * operator saying "tell them nothing"; an operator who wants refused
     * members told chooses 403 (§8.12.23), and a 403, a 401 challenge or a
     * 503 is rendered below as before. Where existence is public a member's
     * 404 keeps its reason: the version is in the index, and an anonymous
     * reader is offered a challenge there anyway.
     */
    public static function refuseAccess(
        Request $request,
        AccessDecision $decision,
        SnapshotMount $mount,
        SnapshotVersion $version,
        ?string $language = null,
    ): Response {
        if ($decision->status === 404 && ! PublicExistence::of($mount, $version)) {
            return self::conceal($request, 'access.'.$decision->reason->value);
        }

        $directives = CachePolicy::forAbsence(
            projectIsPublic: $mount->project->visibility === 'public',
            /*
             * §8.20.1's `no-store` covers a preview's refusals too, not only
             * its content. An ordinary 404 is edge-cacheable for sixty
             * seconds (§8.11.8), and sixty seconds of cached "no such page"
             * on a preview is a cache telling anyone watching which paths a
             * pull request has not added yet. Cheap to exclude, so excluded.
             */
            versionIsPublic: $version->visibility === 'public' && ! $version->isPreview(),
            rulePubliclyCacheable: $decision->rulePubliclyCacheable,
        );

        $headers = [
            RejectNonCanonicalPath::RESOLVER_HEADER => 'access.'.$decision->reason->value,
            'X-Content-Type-Options' => 'nosniff',
            ...$directives->headers(),
            ...ReaderGate::headers($decision),
        ];

        /*
         * 🛑 An **empty** body for everything that is not a plain 404.
         *
         * §8.12.24: "Where §8.12.23 does **not** permit a challenge, both
         * client classes receive the same `deny_status` and the same empty
         * body." A 401 and a 403 therefore carry nothing — and the branded 404
         * page is served only where the answer is indistinguishable from
         * absence, which is the one case where a page is not a disclosure.
         */
        if ($decision->status === 401) {
            return self::challenge($request, $headers, $language);
        }

        /*
         * 🛑 AMENDED (2026-12-12, RM-20 D1-06): a 403 carries a
         * page, and it is the **same** page for every client class. §9.5.3
         * requires a reader-facing 403 in the documentation's language, and
         * §8.12.24's "the same `deny_status` and the same empty body" exists
         * so that a refusal cannot be shopped for by header — which a body
         * chosen by nothing but the URL's language still guarantees. The
         * amendment is recorded at §8.12.24.
         */
        if ($decision->status === 403) {
            return response(ReaderPages::forbidden($language), 403, [
                ...$headers,
                'Content-Type' => 'text/html; charset=utf-8',
            ]);
        }

        if ($decision->status !== 404) {
            return response('', $decision->status, $headers);
        }

        return response(NotFoundChain::builtIn($language), 404, [
            ...$headers,
            'Content-Type' => 'text/html; charset=utf-8',
        ]);
    }

    /**
     * 🛑 §8.12.23's 401, in the representation the client can use (RM-25
     * O-04).
     *
     * The status and `WWW-Authenticate` are already decided and identical for
     * every client — `DogfoodServedTest` fails if either varies by header.
     * What varies is only the body, which §8.12.23 allows ("those choose only
     * the *representation*"): an interactive browser gets a page with a link
     * to sign in, and anything else gets §8.12.24's problem document. Before
     * this the body was empty, so a browser reader saw a blank page with no
     * way in.
     *
     * 🛑 A link, not a form. The credential page is on the dashboard host
     * (§8.14.12), reached through `/_/auth/start`, which picks the leg — OIDC,
     * SAML, LDAP, password or the member handoff — from the project's
     * bindings.
     *
     * `Vary` gains `Accept` and `Sec-Fetch-Mode` because the body now depends
     * on them; the response is private on both axes already, so this costs
     * no cache anything.
     *
     * @param  array<string, string>  $headers
     */
    public static function challenge(Request $request, array $headers, ?string $language): Response
    {
        $returnPath = RejectNonCanonicalPath::rawPath($request);
        $vary = trim(($headers['Vary'] ?? '').', Accept, Sec-Fetch-Mode', ', ');

        if (ReaderPages::interactive($request->headers->get('Sec-Fetch-Mode'), $request->headers->get('Accept'))) {
            return response(ReaderPages::signIn($language, $returnPath), 401, [
                ...$headers,
                'Vary' => $vary,
                'Content-Type' => 'text/html; charset=utf-8',
            ]);
        }

        return response(ReaderPages::problem(401, $returnPath), 401, [
            ...$headers,
            'Vary' => $vary,
            'Content-Type' => 'application/problem+json',
        ]);
    }

    /**
     * 🛑 The one 404 that says nothing (S2-08, §8.2.2, §8.2.7, §8.12.23).
     *
     * Every refusal of something whose existence is not public ends here —
     * an unknown host, an unknown version or language slug, an unpublished
     * version, a private project or version refused to its reader — and gets
     * the same status, the same headers with the same values, the same cache
     * class and the same bytes. That sameness is the whole requirement, so
     * the response takes **nothing** from its cause: no host, no slug, no
     * rule, no reason, no decision. {@see NotFoundChain::HEADER_RULE} in the
     * resolver header says only that DocUp's chain answered rather than the
     * edge, which is true of all of them.
     *
     * 🛑 **Private on both axes** ({@see CachePolicy::forConcealment()}),
     * because half of what this answers is a refusal and §9.3.2 forbids a
     * refusal about something private a public directive. The absences take
     * the refusal's class, not the other way round.
     *
     * The reason goes to the server log instead, at `debug`: §9.3.5 makes a
     * 404 flood a named abuse class, and a line per 404 at a level production
     * keeps would turn that flood into a disk-filling one. Monolog drops a
     * record below its handlers' level before formatting it, so this costs
     * next to nothing until an operator asks for it; the request id
     * `AssignRequestId` puts on every private response — and so on this one —
     * is what ties a reader's report to the line. §20.3's log and §8.12.25's
     * simulator carry the access reasons regardless of the log level.
     *
     * @param  string  $reason  `<rule>:<reason>`, for the log only
     * @param  string|null  $pagePath  the documentation page the request is about,
     *                                 when that is not its own path: `/_/md/` asks
     *                                 about a page, and its 404 is that page's, in
     *                                 that page's language
     */
    public static function conceal(Request $request, string $reason, ?string $pagePath = null): Response
    {
        Log::debug('docup.serving.concealed', [
            'host' => $request->getHost(),
            'path' => RejectNonCanonicalPath::rawPath($request),
            'reason' => $reason,
        ]);

        /*
         * 🛑 The language comes from the path the reader typed, never from
         * what was resolved (§9.5.3 without S2-08's leak): a private project
         * and an unknown slug at the same path get the same bytes.
         */
        return response(NotFoundChain::builtIn(ReaderPages::languageOfPath($pagePath ?? RejectNonCanonicalPath::rawPath($request))), 404, [
            RejectNonCanonicalPath::RESOLVER_HEADER => NotFoundChain::HEADER_RULE,
            'X-Content-Type-Options' => 'nosniff',
            'Content-Type' => 'text/html; charset=utf-8',
            ...CachePolicy::forConcealment()->headers(),
        ]);
    }
}
