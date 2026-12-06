<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Analytics;

/**
 * 🛑 Where a request's consent assertion lives — which is a different question
 * from whether consent was given, and the reason {@see AnalyticsGate} needs to
 * be told.
 *
 * §8.17.1's consent hook is enforced by the client, because consent is state
 * held in the reader's browser by the operator's own consent-management
 * platform and no server can observe it. That leaves one rule with two shapes,
 * and the rule is this: **a request may contribute to a visitor-linked rollup
 * only if the client asserted consent for it.** A request that exists only to
 * measure asserts by arriving. A request that would have been sent anyway has
 * to say so.
 *
 * Which shape applies is a property of the surface, not of the request, so the
 * one {@see AnalyticsRecorder} names it per method — hard-coded, never derived
 * — and the gate does the deciding. A call site that could choose its own
 * evidence is a call site that could choose {@see self::Arrival} for a request
 * nobody consented to.
 */
enum ConsentEvidence: string
{
    /**
     * The request exists only to measure, so its arrival **is** the assertion.
     *
     * §8.17's beacon and nothing else. `resources/js/chrome/docup.js` refuses
     * to send it until the operator's consent signal is strictly `true`, and a
     * page with no consent platform therefore sends nothing at all — so the
     * presence of the request carries exactly the information an explicit flag
     * on it would carry, and carries it in a form that cannot disagree with
     * itself.
     *
     * 🛑 There is a second reason not to add that flag, and it is operational:
     * the chrome runtime is a cached asset in every reader's browser. A new
     * required body key would stop page views recording for every reader
     * holding an older runtime, for as long as their cache holds it — a silent
     * measurement outage bought for no privacy at all, since the older runtime
     * already enforced consent before sending.
     */
    case Arrival = 'arrival';

    /**
     * The request would have been sent regardless, so consent is asserted in
     * {@see AnalyticsContract::CONSENT} or it was not asserted.
     *
     * §8.16.10's search request and nothing else today. A reader searching has
     * asked DocUp a question and is owed an answer whether or not they agreed
     * to be counted, so the request itself says nothing about consent — and
     * reading it as an assertion would have made `required` mean "required,
     * except where the reader happened to want something".
     */
    case Parameter = 'parameter';
}
