<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Analytics;

/**
 * The events §8.17's beacon accepts, as a closed set.
 *
 * ## 🛑 Why this is an enum and not the string allowlist it replaced
 *
 * The first draft matched on `AnalyticsContract::EVENT_VIEW` and
 * `AnalyticsContract::EVENT_FEEDBACK` with a `default` arm "for the unreachable
 * case". That shape has a specific failure: a third event added to the
 * allowlist falls into `default` and is silently recorded as the last thing the
 * match happened to handle. Nothing fails, and the operator sees feedback rows
 * for an event nobody meant to be feedback.
 *
 * As an enum the `match` is exhaustive and needs no default, so adding a case
 * here makes every `match` over it a static-analysis error until somebody
 * decides what the new event does. That is the whole reason for the type: the
 * compiler and Larastan become the reviewer who notices.
 *
 * 🛑 The values are the **wire** vocabulary. `resources/js/chrome/docup.js`
 * sends these exact strings, so changing one is a contract change and belongs
 * in {@see AnalyticsContract}'s version discussion, not here.
 */
enum AnalyticsEvent: string
{
    /** §8.17.3's page view: one row per (day, project, path, visitor). */
    case View = 'view';

    /** §8.17.7's "was this page helpful": one opinion, same key. */
    case Feedback = 'feedback';
}
