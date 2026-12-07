<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

return [

    /*
    |---------------------------------------------------------------------------
    | Feature flags (SPEC 8.22.10)
    |---------------------------------------------------------------------------
    | 🛑 "The system MUST support feature flags through a simple
    | configuration-driven registry scoped to installation, organisation and
    | project, auditing every flip, with the invariant that 🛑 no security
    | control sits behind a flag that defaults open."
    |
    | One entry per flag, and every entry declares six things:
    |
    | - `default`    the value with no override anywhere. 🛑 For a `security`
    |                flag this MUST NOT be the `open` value; `FeatureRegistryTest`
    |                fails CI when it is, and `doctor` reports it.
    | - `scopes`     which of installation / organisation / project may override
    |                it. A flag with no organisation scope cannot be turned on
    |                for one tenant, and saying so here is what stops a UI
    |                offering it.
    | - `security`   whether the flag governs a security or privacy control.
    | - `open`       the value at which the control is ABSENT, or null for a
    |                flag that governs no control. This is what makes the
    |                invariant checkable rather than a convention: "defaults
    |                open" needs to know which way open is, and for half of
    |                these flags the weakening value is `false` (a protection
    |                switched off) rather than `true`.
    | - `env`        the installation-scope variable, for messages and docs.
    | - `config`     where that variable's value is READ from. 🛑 `config()`,
    |                never `env()`: under `config:cache` an `env()` read in
    |                `app/` returns null in every process but the one that
    |                built the cache, so a flag read that way silently falls
    |                to its default on a cached deployment.
    | - `describes`  one line, for the registry report and the audit payload.
    |
    | 🛑 **A flag nothing reads does not belong here.** This phase removed three
    | published promises nothing kept — a retention period with no sweep, an
    | audit retention figure with no reader, and a §20.4 escape hatch with no
    | call site — and a registry of aspirational flags would be the fourth.
    | `delegated` names the existing owner for a capability that is already
    | gated elsewhere, so the registry can DOCUMENT it without becoming a
    | second answer to the same question. `config/retention.php` uses the same
    | device for the classes the maintenance principal sweeps.
    */

    'flags' => [

        /*
         * §8.22.12: telemetry is off by default and opt-in, and the invariant
         * reads the other way round here. The protection is "DocUp phones
         * nobody", so the OPEN value — the one that removes it — is `true`,
         * and the default is `false`. A security flag whose default equals its
         * open value is what §8.22.10 forbids, and this is the shape that
         * makes the check meaningful rather than decorative.
         */
        'telemetry' => [
            'default' => false,
            'scopes' => ['installation'],
            'security' => true,
            'open' => true,
            'env' => 'DOCUP_TELEMETRY',
            'config' => 'docup.telemetry.enabled',
            'describes' => 'send the aggregate telemetry payload of §8.22.12',
        ],

        /*
         * §8.22.12's separately toggleable security-advisory check. A second
         * flag rather than a mode of the first, because the clause says
         * "separately toggleable" and because its privacy cost is different
         * and stated plainly: it reveals your IP and your version.
         */
        'advisory_check' => [
            'default' => false,
            'scopes' => ['installation'],
            'security' => true,
            'open' => true,
            'env' => 'DOCUP_ADVISORY_CHECK',
            'config' => 'docup.telemetry.advisory_check',
            'describes' => 'check for DocUp security advisories, revealing this installation\'s IP and version',
        ],

        /*
         * §8.17.1's analytics, DELEGATED.
         *
         * 🛑 Analytics is already a two-level gate: `analytics.enabled` for the
         * installation and `projects.analytics_enabled` for the project, both
         * off by default, both read by `App\Analytics\AnalyticsGate`, and
         * §8.17's consent hook sits in front of them. Re-answering "is
         * analytics on" from this registry would create a second source of
         * truth for a PRIVACY decision, which is the worst place to have one:
         * the two would be consistent on the day they were written and nobody
         * would notice when they stopped being.
         *
         * So it is declared and delegated. The registry documents the
         * capability and its scopes; `Features::enabled()` refuses to answer
         * for it and names the gate instead.
         */
        'analytics' => [
            'default' => false,
            'scopes' => ['installation', 'project'],
            'security' => true,
            'open' => true,
            'env' => 'DOCUP_ANALYTICS_ENABLED',
            'config' => 'analytics.enabled',
            'describes' => 'collect §8.17 page-view rollups',
            'delegated' => 'App\Analytics\AnalyticsGate',
        ],
    ],
];
