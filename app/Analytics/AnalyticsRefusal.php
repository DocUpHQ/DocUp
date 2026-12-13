<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Analytics;

/**
 * Why a request did or did not contribute to a rollup.
 *
 * 🛑 An enum rather than a boolean, because every one of these is answered to
 * the caller with the **same HTTP status** — 204, as a beacon must be — and the
 * difference has to live somewhere an operator can see.
 *
 * It lives in the `X-DocUp-Analytics` response header, which is the same
 * pattern §8.9.6's resolver header uses: a short vocabulary, stable enough to
 * match in an alerting rule, carrying no information about the project or the
 * reader. "Analytics appears not to work" is then one `curl -I` away from an
 * answer, rather than a database query somebody has to be talked through.
 */
enum AnalyticsRefusal: string
{
    /** Recorded. */
    case Permitted = 'recorded';

    /**
     * §8.17.1's default. `analytics.enabled` is false, which is what a fresh
     * install reports and what exit criterion 3 requires it to report.
     */
    case InstallationDisabled = 'installation_disabled';

    /** The installation permits it; `projects.analytics_enabled` is false. */
    case ProjectDisabled = 'project_disabled';

    /** §8.17.2's objection mechanism: `Sec-GPC: 1` or `DNT: 1`. */
    case ReaderObjected = 'reader_objected';

    /**
     * 🛑 §8.17.1's consent mode is `required` and this request asserted no
     * consent.
     *
     * Distinct from {@see self::ReaderObjected}, which is the reader saying no.
     * This one is the reader saying nothing: no consent platform on the page,
     * a platform that has not been answered yet, or a caller that is not the
     * chrome at all. The operator's configured requirement was simply not met,
     * which is the direction §8.17.1 wants the failure to run.
     *
     * The two are kept apart because an operator debugging their consent
     * integration needs them apart: "every reader objects" and "nobody's
     * consent ever reaches us" have different causes and different fixes.
     */
    case ConsentWithheld = 'consent_withheld';

    /** §8.17.6's user-agent filter matched a bot or an HTTP library. */
    case NotAReader = 'not_a_reader';

    /**
     * The request carried no address DocUp could truncate, so there was no
     * visitor to key the rollup by. {@see VisitorHash} returns null rather than
     * hashing the empty string, and this is that path's name.
     */
    case NoVisitor = 'no_visitor';

    /**
     * Nothing survived redaction. Only `search_queries` can reach this:
     * {@see QueryRedactor} returned the empty string, so there is no query left
     * to attribute to anybody.
     */
    case NothingToRecord = 'nothing_to_record';

    /** Whether the event is recorded, which only a permitted one is. */
    public function recorded(): bool
    {
        return $this === self::Permitted;
    }
}
