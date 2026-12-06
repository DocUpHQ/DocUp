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
 * ## 🛑 Where the consent check actually runs, and why it cannot run here
 *
 * It runs in the browser. `config('analytics.consent.mode')` is `required` by
 * default and the chrome runtime refuses to send the beacon until the global
 * the operator's own consent platform sets is strictly `true`.
 *
 * That is not a shortcut. Consent is a state held in the reader's browser by
 * the operator's consent manager; the server cannot observe it, and a server
 * that claimed to check it would be checking something the client asserted. So
 * the beacon's *arrival* is the client's assertion that consent was given, and
 * this class checks the things the server genuinely knows: whether the
 * installation and the project are on, whether the reader has objected in a
 * header, and whether the caller is a reader at all.
 *
 * 🛑 The consequence is stated rather than left to be discovered: a **forged**
 * beacon bypasses the consent gate, because no server-side check can
 * distinguish a forged request from a consented one. What bounds it is the
 * §8.11.8 penalty box in front of the endpoint and the rollup shape behind it,
 * which caps what any one truncated address can contribute to a day at one row
 * per path. It is written in `docs/operator/docs/analytics.md` too, because an
 * operator relying on consent needs to know whose enforcement it is.
 */
final readonly class AnalyticsGate
{
    public function __construct(private BotFilter $bots) {}

    /**
     * Whether this request may contribute to this project's visitor-linked
     * rollups, and why.
     *
     * The order is deliberate: the cheapest and most absolute checks first, so
     * an installation with analytics off never parses a user-agent, and a
     * reader who has objected is refused before any work is done on their
     * behalf.
     */
    public function decide(Request $request, AnalyticsTarget $target): AnalyticsRefusal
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

        if ($this->bots->isBot($request)) {
            return AnalyticsRefusal::NotAReader;
        }

        return AnalyticsRefusal::Permitted;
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
