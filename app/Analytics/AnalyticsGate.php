<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Analytics;

use Illuminate\Http\Request;

/**
 * 🛑 §8.17.1's "off by default, with a consent hook", decided in one place.
 *
 * > §8.17.1: "Analytics MUST be **off by default**, with a consent hook for the
 * > operator-as-controller. EDPB Guidelines 2/2023 v2.0 place cookieless and
 * > IP-derived designs inside ePrivacy Article 5(3) … **'Cookieless means
 * > consent-free' MUST NOT be written into this product.**"
 *
 * One function, called by the beacon, the feedback endpoint and the search
 * recorder alike, and it returns **why** rather than a boolean — because the
 * reason is what the addons payload has to tell the runtime and what
 * `docup:doctor` has to report. A gate that answered true or false would make
 * "analytics is quiet" and "analytics is refused" indistinguishable from
 * outside, which is the state an operator cannot debug and cannot attest to.
 *
 * ## 🛑 Consent is asserted by the client and checked here
 *
 * Consent is state held in the reader's browser by the operator's own
 * consent-management platform. No server can observe it, so no server can
 * *establish* it — but a server can insist that a client assert it, and this is
 * where that insistence lives. §8.17.1's `required` means: **a request may
 * contribute to a visitor-linked rollup only if the client asserted consent for
 * it.**
 *
 * That rule has two shapes, written down in {@see ConsentEvidence}: a request
 * that exists only to measure asserts by arriving (the beacon, which the chrome
 * refuses to send without consent), and a request that would have been sent
 * anyway asserts in {@see AnalyticsContract::CONSENT} (the search request, which
 * a reader makes because they want an answer). Both shapes are checked by the
 * one method below, because a second consent check somewhere else is how the
 * first one comes to be wrong (§4.3/7).
 *
 * 🛑 **AMENDED (2026-12-06, §8.17.1).** This class used not to check consent at
 * all, on the reasoning that the beacon's arrival was the whole of the signal
 * and that server-side writes were covered by §8.17.2's audience-measurement
 * profile. The consequence was that `DOCUP_ANALYTICS_CONSENT_MODE=required`
 * governed two of the three visitor-linked writes and not the third: the search
 * query recorded when a search answers carries the same `visitor_hash` as a
 * page view, and was written without consulting consent. That is the shape
 * §8.17.1 exists to forbid — a lawful basis decided by which transport happened
 * to carry the request, which is the same move as deciding it by whether a
 * cookie was involved. The operator is the controller; a mode named `required`
 * that they can read, believe and be wrong about is a trap. §8.17.1 now states
 * the scope rather than leaving it to be inferred, and `search_queries` is
 * inside it.
 *
 * 🛑 The limit is stated rather than left to be discovered: a **forged**
 * assertion bypasses this, because no server-side check can distinguish a
 * forged request from a consented one. A forged "I did not consent" merely
 * suppresses measurement, which costs the operator a number and costs nobody
 * any privacy. A forged "I consented" records something that should not have
 * been recorded, and what bounds it is the §8.11.8 penalty box in front of
 * these endpoints and the rollup shape behind them: a counter on one row per
 * (day, project, path-or-query, visitor), from which nothing is learned,
 * nothing is disclosed and no private version is reachable.
 *
 * 🛑 **AMENDED (2026-12-06) — the first version of this paragraph said a forged
 * assertion "lets a caller record their own searches, which they could have
 * recorded by consenting", and that was wrong in a way worth keeping.** Review
 * found the case it missed: `GET /_/search` is a public read, so a third-party
 * page can cause **another reader's** browser to issue one with `consent=1`
 * attached, and the row is then keyed by that reader's truncated network. The
 * forgery was never limited to the forger's own traffic, so the symmetry
 * argument was doing work it could not do — it had been written into §8.17.1 as
 * the justification for accepting a client assertion at all.
 * {@see AnalyticsContract::FETCH_SITE} is the check that closes it, and the
 * claim above is now about what a forgery can *achieve* rather than about whose
 * traffic it can touch. It is written in `docs/operator/docs/analytics.md` too,
 * because an operator relying on consent needs to know whose enforcement it is.
 */
final readonly class AnalyticsGate
{
    /** @param  BotFilter  $bots  user-agent bot filtering (§8.17.6) */
    public function __construct(private BotFilter $bots) {}

    /**
     * Whether this request may contribute to this project's visitor-linked
     * rollups, and why.
     *
     * The order is deliberate: the cheapest and most absolute checks first, so
     * an installation with analytics off never parses a user-agent, and a
     * reader who has objected is refused before any work is done on their
     * behalf.
     *
     * 🛑 **The objection check runs before the consent check, and that
     * ordering is correctness rather than tidiness.** `Sec-GPC: 1` is the
     * reader's own word, sent by their own browser; a consent assertion is a
     * claim made *about* the reader by a page they are reading. If consent were
     * checked first, a page asserting consent would overrule a reader who had
     * objected — a consent-management platform configured wrongly, or an
     * attacker's page, could then undo §8.17.2's objection mechanism by
     * agreeing on the reader's behalf. Objection wins. It cannot be consented
     * away.
     *
     * The bot filter stays last because it is the expensive one: a refusal for
     * want of consent should not first parse a user-agent through
     * device-detector.
     *
     * 🛑 What `required` governs is §8.17.1's amended scope: **every
     * visitor-linked write**. Page views and page feedback arrive on the
     * beacon, whose existence is the assertion; search queries arrive on a
     * request the reader made anyway and must carry
     * {@see AnalyticsContract::CONSENT}. See {@see ConsentEvidence} for the one
     * rule both shapes express.
     *
     * 🛑 Broken-link records are **not** governed by consent, and that is
     * decided on its own reasoning rather than by analogy — see
     * {@see self::decideBrokenLink()}, which is a different method precisely so
     * that the difference has to be argued rather than inherited.
     *
     * @param  ConsentEvidence  $evidence  where this surface's consent
     *                                     assertion lives. Named by the one
     *                                     {@see AnalyticsRecorder} per method
     *                                     and never derived from the request,
     *                                     because a request that could nominate
     *                                     its own evidence could nominate
     *                                     {@see ConsentEvidence::Arrival}
     */
    public function decide(Request $request, AnalyticsTarget $target, ConsentEvidence $evidence): AnalyticsRefusal
    {
        if (config('analytics.enabled') !== true) {
            return AnalyticsRefusal::InstallationDisabled;
        }

        if (! $target->analyticsEnabled) {
            return AnalyticsRefusal::ProjectDisabled;
        }

        if ($this->objected($request)) {
            return AnalyticsRefusal::ReaderObjected;
        }

        if (! $this->consented($request, $evidence)) {
            return AnalyticsRefusal::ConsentWithheld;
        }

        if ($this->bots->isBot($request)) {
            return AnalyticsRefusal::NotAReader;
        }

        return AnalyticsRefusal::Permitted;
    }

    /**
     * Whether an AI agent's search may be recorded (§8.24.14: "only while
     * analytics are on").
     *
     * Two of {@see decide()}'s questions do not arise. The consent parameter
     * is about storing or reading something in a reader's browser, and an
     * agent's request involves no browser. The bot filter keeps machines out
     * of the readers' figures, and these are recorded apart from them. An
     * objection header is honoured from an agent as from anybody.
     */
    public function decideAgent(Request $request, AnalyticsTarget $target): AnalyticsRefusal
    {
        if (config('analytics.enabled') !== true) {
            return AnalyticsRefusal::InstallationDisabled;
        }

        if (! $target->analyticsEnabled) {
            return AnalyticsRefusal::ProjectDisabled;
        }

        return $this->objected($request) ? AnalyticsRefusal::ReaderObjected : AnalyticsRefusal::Permitted;
    }

    /**
     * Whether broken-link reporting may record for this project.
     *
     * 🛑 A separate switch, and a shorter list of checks, because
     * `broken_links` holds no identifier at all — no visitor hash, no address,
     * nothing derived from one. So a reader's objection does not apply: there
     * is nothing about them to object to, and honouring `Sec-GPC` here would
     * suppress a documentation-quality signal in exchange for no privacy
     * whatever.
     *
     * Bots are still excluded, for the opposite reason to the figures: a
     * crawler following a stale link floods this table with the same row, and
     * the operator's useful signal is which *human-followed* links are broken.
     *
     * ## 🛑 Consent does not gate this, decided on its own reasoning
     *
     * When §8.17.1's scope was settled in favour of gating every visitor-linked
     * write (2026-12-06), this one was put to the same question separately and
     * answered the other way. The reason is not that the write is server-side —
     * that was the reasoning this amendment rejected for search queries, and it
     * would be no better here. It is that there is no personal data in the row
     * to consent to. `broken_links` holds a project, a day, a path, a trimmed
     * referring URL and a counter; {@see RefererTrimmer} drops the query and
     * the fragment, so what is stored is which *document* links to which
     * missing *document*. No visitor hash, no address, nothing derived from
     * terminal equipment, and nothing any later request can be re-linked to.
     *
     * Consent under ePrivacy Article 5(3) is consent to storing or accessing
     * information in the reader's terminal equipment. A row that records a
     * property of the documentation rather than of the reader puts nothing
     * there and takes nothing from it, so gating it would suppress a
     * documentation-quality signal in exchange for no privacy whatever — the
     * same trade, and the same answer, as the objection headers above.
     *
     * 🛑 And it remains gated by the installation and project switches, for the
     * unrelated reason §8.17's own rationale records: an operator who set
     * `DOCUP_ANALYTICS_ENABLED=false` has said this installation does not
     * collect. That is about operator expectation, not about reader privacy,
     * which is why it survives an argument that turns on the absence of an
     * identifier.
     */
    public function decideBrokenLink(Request $request, AnalyticsTarget $target): AnalyticsRefusal
    {
        /*
         * 🛑 The installation switch gates this too, and the reason is
         * §8.17.1's own wording: "Analytics MUST be **off by default**" is
         * about §8.17 as a whole, and §8.17.7's broken-link reports are part
         * of it. An operator who set `DOCUP_ANALYTICS_ENABLED=false` has said
         * this installation does not collect; one analytics table filling up
         * anyway would be a surprise in the direction nobody wants to be
         * surprised in, and "but that table has no identifier in it" is an
         * argument made after the fact to somebody who did not ask for the
         * distinction.
         *
         * So the asymmetry is the same as {@see self::decide()}'s and runs the
         * same way: installation-off cannot be overridden by any project
         * setting, and the separate project switch only subdivides what an
         * installation has already permitted.
         */
        if (config('analytics.enabled') !== true) {
            return AnalyticsRefusal::InstallationDisabled;
        }

        if (! $target->brokenLinkReportsEnabled) {
            return AnalyticsRefusal::ProjectDisabled;
        }

        if ($this->bots->isBot($request)) {
            return AnalyticsRefusal::NotAReader;
        }

        return AnalyticsRefusal::Permitted;
    }

    /**
     * §8.17.1's consent hook: did the client assert consent for this request?
     *
     * 🛑 Two modes and two shapes, and the fail-closed direction in both. An
     * unrecognised mode — a typo in `DOCUP_ANALYTICS_CONSENT_MODE`, a value
     * from a future version — is treated as `required`, because the comparison
     * is against `assumed` rather than against `required`. An operator who
     * mistyped the strict mode gets the strict mode; one who mistyped the
     * permissive mode gets the strict one too. `App\Addons\AddonsPayload` and
     * `docup:doctor` normalise the same way round, so the three agree about
     * what an installation is doing.
     *
     * 🛑 `query()` and not `input()`. The only surface that carries an explicit
     * assertion is a GET, so the assertion is a query parameter and nothing
     * else; `input()` would additionally read a JSON body, which would let a
     * POST assert consent for a request shape that does not exist and would
     * quietly widen {@see AnalyticsContract::CONSENT}'s contract to the beacon
     * — the one surface {@see ConsentEvidence::Arrival} says must not need it.
     *
     * The comparison is `===` against one string. A `mixed` from the query bag
     * — an array from `?consent[]=1`, a null from an absent parameter — is
     * simply not that string, which is why this reads as a comparison rather
     * than as a cast. §9.4 puts this namespace at level 9 for exactly that
     * class of coercion.
     */
    private function consented(Request $request, ConsentEvidence $evidence): bool
    {
        if (config('analytics.consent.mode') === 'assumed') {
            /*
             * The operator asserts a lawful basis established elsewhere, and
             * DocUp makes no claim that the measurement was exempt — see
             * `config/analytics.php` for why the mode is called `assumed` and
             * not `exempt`. In this mode no surface needs an assertion, so the
             * evidence does not matter.
             */
            return true;
        }

        if ($evidence === ConsentEvidence::Arrival) {
            return true;
        }

        if ($request->query(AnalyticsContract::CONSENT) !== AnalyticsContract::CONSENT_GIVEN) {
            return false;
        }

        /*
         * 🛑 And the assertion has to come from the document's own origin.
         *
         * `GET /_/search` is a public read that any third-party page can cause
         * a reader's browser to issue, so without this the parameter would be a
         * claim about a stranger's consent on a request that stranger never
         * made — and the row would be keyed by the stranger's truncated
         * network. {@see AnalyticsContract::FETCH_SITE} carries the whole
         * argument, including why `same-site` is refused on this product in
         * particular and why an absent header is refused too.
         */
        return trim((string) $request->header(AnalyticsContract::FETCH_SITE))
            === AnalyticsContract::FETCH_SITE_OWN_ORIGIN;
    }

    /**
     * §8.17.2's "free objection mechanism".
     *
     * 🛑 `Sec-GPC: 1` and `DNT: 1`, both honoured, with no setting to stop
     * honouring them ({@see config('analytics.honour_objection_headers')} is a
     * constant-shaped entry for exactly that reason). The CNIL-style profile
     * §8.17.2 requires DocUp to document names a free objection mechanism among
     * its conditions, and these two headers are the only mechanism that is
     * genuinely free on an origin which admits no cookies to remember a
     * preference in.
     *
     * DNT is deprecated and widely ignored by other products, which is an
     * argument for honouring it here rather than against: a reader who set it
     * expressed an objection, and the fact that the industry stopped listening
     * does not withdraw it.
     */
    private function objected(Request $request): bool
    {
        if (config('analytics.honour_objection_headers') !== true) {
            return false;
        }

        return trim((string) $request->header('Sec-GPC')) === '1'
            || trim((string) $request->header('DNT')) === '1';
    }
}
