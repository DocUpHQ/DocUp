<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);
use App\Features\Features;

/*
|------------------------------------------------------------------------------
| Analytics and page feedback (SPEC 8.17)
|------------------------------------------------------------------------------
| 🛑 SPEC 8.17.1: "Analytics MUST be **off by default**, with a consent hook for
| the operator-as-controller. EDPB Guidelines 2/2023 v2.0 place cookieless and
| IP-derived designs inside ePrivacy Article 5(3) … **'Cookieless means
| consent-free' MUST NOT be written into this product.**"
|
| That last sentence is a constraint on this file as much as on the
| documentation. There is no `consent_exempt` setting here, and there is no mode
| whose name asserts that this design does not need consent — because a setting
| called `exempt` is that claim, written into the product, in the place an
| operator is most likely to read as authoritative.
|
| What is here instead is a two-level switch that is off at both levels, and a
| hook that hands the consent decision to the operator's own consent management,
| which is where the controller's obligation actually sits.
|
| 🛑 And SPEC 8.17.6: a GeoIP database MUST NOT be bundled. There is no
| `geoip_path`, no `geoip_download` and no city/country dimension anywhere in
| this file or in the schema, because GeoLite2 "requires an account and licence
| key, caps at 30 downloads/day, forbids redistribution without written consent
| and requires destroying superseded databases within 30 days" — none of which
| a Docker image can honour. A setting that pointed at a database an operator
| supplied themselves would be the same feature arriving by the back door, so
| there is not one.
*/

return [

    /*
     * The installation-wide switch. SPEC 8.17.1's "off by default".
     *
     * 🛑 Two levels, both off, and both must be on before a single row is
     * written: this one, and `projects.analytics_enabled` (which the migration
     * also defaults to false). Exit criterion 3 — "Analytics is off on a fresh
     * install" — is satisfied twice over, deliberately, because the two answer
     * different questions. The operator is the controller under ePrivacy and
     * decides whether this installation measures anything at all; a project
     * admin decides whether their own project is measured (SPEC 6's role table
     * gives them "analytics").
     *
     * An installation that leaves this off cannot be made to record by any
     * project-level setting, which is the direction the asymmetry has to run.
     */
    // Read strictly (RM-686): `(bool) 'off'` is true, so `off` turned analytics on.
    'enabled' => Features::affirmative(env('DOCUP_ANALYTICS_ENABLED'), false),

    /*
     * SPEC 8.17.1's "consent hook for the operator-as-controller".
     *
     * 🛑 `required` by default, and the name of the other mode is the careful
     * part. DocUp does not implement a consent management platform — that is
     * out of scope and would be a worse one than the operator already has — so
     * the hook is a contract: the addons payload tells the runtime which global
     * the operator's own CMP sets, and the beacon is not sent until that global
     * is true.
     *
     *   required  The runtime looks for `signal` on `window` and sends nothing
     *             until it is strictly `true`. A page with no CMP therefore
     *             records nothing, which is the failure direction that cannot
     *             create a liability.
     *
     *   assumed   The operator asserts a lawful basis established elsewhere —
     *             their CMP already gates the whole page, or they have made
     *             their own assessment against the SPEC 8.17.2 audience-
     *             measurement profile. DocUp records the view and makes **no
     *             claim** that it was exempt; `docup:doctor` reports the mode
     *             so it is visible rather than forgotten in an env file.
     *
     * 🛑 It is called `assumed` and not `exempt` for the reason at the top of
     * this file. "Assumed" describes what the product is doing — proceeding on
     * an assumption the operator made — and does not describe the law. SPEC 17
     * puts "any claim that cookieless analytics is consent-exempt" explicitly
     * out of scope for this phase, and a well-chosen identifier is how that
     * stays true after the documentation has been skimmed.
     */
    'consent' => [

        'mode' => env('DOCUP_ANALYTICS_CONSENT_MODE', 'required'),

        /*
         * The global the runtime reads in `required` mode.
         *
         * A name rather than a callback, because the value is read in the
         * browser by the chrome runtime and crosses the payload as a string.
         * One property on `window`, resolved by name, never `eval`'d — see
         * `resources/js/chrome/docup.js`.
         */
        'signal' => (string) env('DOCUP_ANALYTICS_CONSENT_SIGNAL', 'docupAnalyticsConsent'),
    ],

    /*
     * SPEC 8.17.2's "free objection mechanism", and the two headers that are
     * one.
     *
     * 🛑 On by default and there is no setting to turn it off, which is why
     * this is a constant-shaped entry rather than an env read. A reader sends
     * `Sec-GPC: 1` (Global Privacy Control) or `DNT: 1` and nothing about them
     * is recorded — no row, no hash, no counter increment. That is an objection
     * mechanism which is genuinely free (it costs the reader one browser
     * setting), genuinely cookieless, and available to every reader without
     * DocUp having to serve a preference UI on a documentation origin that
     * admits no cookies to remember the preference in.
     *
     * The alternative — an opt-out DocUp stored itself — is the one this
     * replaces, and it is incoherent here: storing "this visitor objects"
     * requires an identifier for the visitor, so the objection mechanism would
     * create the tracking it exists to refuse.
     */
    'honour_objection_headers' => true,

    /*
     * SPEC 8.17.5's k-anonymity threshold for displayed search queries.
     *
     * 🛑 A query seen by fewer than this many **distinct visitors** on a day is
     * never shown — not to a project admin, not to an organisation owner, not
     * in an export. The count is over `COUNT(DISTINCT visitor_hash)` and not
     * over `SUM(searches)`, and the difference is the whole protection: one
     * person searching their own name forty times is one visitor, and a
     * threshold counting searches would display it on the fortieth.
     *
     * 5 is the floor as well as the default. `App\Analytics\AnalyticsReports`
     * clamps anything lower, because a threshold an operator could set to 1 is
     * not a threshold, and SPEC 9.4's rule that a committed gate may not be
     * lowered applies to this number for the same reason it applies to a
     * coverage percentage.
     */
    'k_anonymity' => (int) env('DOCUP_ANALYTICS_K_ANONYMITY', 5),

    /*
     * SPEC 20.3's retention row: "`page_views` rollups | 90 days | 1 day |
     * 25 months".
     *
     * 🛑 The maximum is the CNIL audience-measurement ceiling (25 months), and
     * `App\Analytics\AnalyticsRetention` clamps to it rather than trusting this
     * value — an operator who sets 10 years gets 25 months and a `doctor`
     * finding, because SPEC 8.17.2's exemption profile names "collected-data
     * retention ≤25 months" as one of its conditions and a product that
     * silently exceeded it would have documented a profile it cannot meet.
     *
     * 🛑 The figure itself lives in `config/retention.php` under
     * `page_views`, which is §8.22.8's one retention block: one table, one
     * configuration, one owner, one report. It is not repeated here:
     * two places for one number is how a published retention
     * period and the period actually applied come apart. The reasoning
     * above is why the bound exists; `App\Retention\Retention` applies it.
     */

    /*
     * SPEC 8.17.6's bot filtering.
     *
     * User-agent based, as the requirement specifies, using
     * `matomo/device-detector` — LGPL-3.0-or-later, a separable composer
     * dependency, never vendored into DocUp's own source, with its licence
     * boundary recorded in SPEC 13.5.
     *
     * 🛑 Not a setting that can be turned off. A traffic figure with bots in it
     * is not a traffic figure, and an operator who disabled the filter would be
     * reading a number whose meaning had silently changed. The cache TTL is
     * configurable because that is a performance decision; the filtering is
     * not, because it is a correctness one.
     */
    'bot_cache_seconds' => (int) env('DOCUP_ANALYTICS_BOT_CACHE_SECONDS', 86_400),
];
