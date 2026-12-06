<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Analytics;

use App\Access\ReaderGate;
use App\Addons\AddonsContract;
use App\Serving\CanonicalPath;
use App\Serving\Resolver;
use App\Serving\SnapshotMount;

/**
 * §8.17's reader-facing endpoint, and the shape of what it accepts.
 *
 * ## 🛑 One endpoint for two events, not two endpoints
 *
 * A page view and a "was this page helpful" answer both arrive at
 * {@see self::PATH} with an `event` discriminator. That is a deliberate choice
 * against the tidier-looking alternative of a route each.
 *
 * The expensive and security-critical part of this endpoint is not the write:
 * it is resolving the host and path through the one {@see Resolver},
 * authorising the result through {@see ReaderGate}, and passing it
 * through {@see AnalyticsGate}. Three routes would be three copies of that,
 * and the copy written last is the one that authorises nothing — which on this
 * endpoint is not a privacy bug but an **existence oracle**: a caller who can
 * get a different answer for a path that exists has read a private version's
 * table of contents one request at a time.
 *
 * So there is one resolution, one authorisation, and a `match` on the event at
 * the end, where the only thing that differs is which recorder method is
 * called.
 *
 * ## 🛑 Two things deliberately do NOT arrive here
 *
 * §8.17.7's **broken-link reports** are captured on the server, in
 * `DocumentController`'s refusal path, from the document request's own
 * `Referer` header. The browser was the obvious place and it is the wrong one
 * three times over: the `Referer` on a beacon POST names DocUp's own 404 page
 * rather than the page that linked to it; a client-side report costs an extra
 * round trip on a path §9.3.5 names as an abuse class; and a build that ships
 * its own `404.html` is handed off by the edge (§4.3/2), so there is no moment
 * at which DocUp could mark that page as absent for a runtime to notice. The
 * server already knows the path resolved to nothing and already holds the
 * referring page, so that is where it is recorded — which also means a reader
 * with JavaScript disabled still reports the broken link.
 *
 * And search queries:
 *
 * §8.17.5's search-query rollup is written by the search endpoint itself, on
 * the server, because the server already holds both the query and the result
 * count — and because §8.17.5 requires "query redaction **before** storage",
 * which is only meaningfully true if the raw query never leaves the process
 * that already had it. Asking the browser to report what it searched for would
 * add a second, forgeable source for a column this product promises is
 * redacted.
 *
 * ## 🛑 The response is always 204
 *
 * Every outcome — recorded, installation off, project off, reader objected, bot
 * — is 204 with no body. The difference is in `X-DocUp-Analytics`
 * ({@see self::DECISION_HEADER}), which carries an {@see AnalyticsRefusal}
 * value.
 *
 * Two reasons, and the second is the one that matters. First, `sendBeacon`
 * discards the response, so a status nothing reads is a status that only
 * misleads whoever curls the endpoint later. Second, a distinguishable refusal
 * is a disclosure: a 403 for "project disabled" and a 204 for "recorded" would
 * tell any caller which projects are being measured, which is operator
 * configuration and none of a reader's business. The header carries it because
 * an operator debugging "analytics does not work" needs one `curl -i`, and a
 * header is not something a reader's browser surfaces.
 */
final class AnalyticsContract
{
    /**
     * Where the beacon posts.
     *
     * 🛑 Under §7.3's reserved first segment, beside {@see AddonsContract::PATH},
     * and registered on all three host shapes for the reason that one is: the
     * runtime resolves it against the document's **own** origin, so a reader on
     * a custom domain must reach it there. An endpoint present on two of the
     * three shapes would mean a silently unmeasured custom domain — the host an
     * operator configured by hand and the one nobody checks first.
     */
    public const string PATH = '/_/analytics';

    /**
     * The decision, for the operator and not for the reader.
     *
     * Named like §8.9.6's resolver header and §8.12.13's decision header, so
     * the three read the same way in a log.
     */
    public const string DECISION_HEADER = 'X-DocUp-Analytics';

    /** Which event this is: an {@see AnalyticsEvent} value. */
    public const string EVENT = 'event';

    /**
     * The document the event is about.
     *
     * 🛑 Reader input from the first line, exactly as {@see AddonsContract}'s
     * `path` is: this endpoint's own URI is `/_/analytics`, so the document has
     * to say where it is, and the value decides which {@see SnapshotMount} and
     * version are authorised. It is re-canonicalised rather than trusted.
     */
    public const string PATH_PARAMETER = 'path';

    /**
     * How many bytes of a document path the rollups store, and therefore how
     * wide the `path` column is in `page_views`, `page_feedback` and
     * `broken_links`.
     *
     * 🛑 It is 2048 because that is {@see CanonicalPath}'s own
     * limit, and these two numbers being EQUAL is the whole point. It was 512,
     * and `path_hash` is a stored `UNHEX(SHA1(path))` of whatever got stored
     * — so two distinct paths that shared their first 512 bytes hashed
     * identically and merged into ONE rollup row. The counter was then the sum
     * of two pages, attributed to whichever of them was written first, with
     * nothing in the data to say so.
     *
     * Widening the column costs nothing in index size: every unique index on
     * these tables keys on the 20-byte `path_hash`, never on `path`.
     *
     * A test pins this to `CanonicalPath`'s limit by reflection rather than
     * trusting the comment, because a truncation limit that drifts below what
     * the resolver accepts reopens the merge silently.
     */
    public const int PATH_BYTES = 2048;

    /** `true` or `false`, for the `feedback` event only. */
    public const string HELPFUL = 'helpful';

    /**
     * 🛑 §8.17.1's consent assertion, carried by a request that would have been
     * sent anyway — today only §8.16.10's search request.
     *
     * It is defined **here** rather than in `App\Search\SearchContract` even
     * though the search endpoint is where it arrives, because the thing that
     * reads it is {@see AnalyticsGate} and the rule it belongs to is §8.17.1's,
     * not §8.16.10's. One definition, owned by the requirement that needs it:
     * a copy in the search contract would be a second place for the name to
     * drift, on a parameter whose whole value is that client and server agree
     * about it.
     *
     * 🛑 The beacon does **not** carry it, and that asymmetry is the rule
     * rather than an exception to it — {@see ConsentEvidence} is where the two
     * shapes are written down.
     */
    public const string CONSENT = 'consent';

    /**
     * The only value that asserts consent: the string `1`.
     *
     * 🛑 Strictly, in the same way `resources/js/chrome/docup.js` requires its
     * signal to be `=== true` and for the same reason. A truthiness test would
     * read `pending` as consent, and `0`, `no` and `false` are all non-empty
     * strings. The grammar matches §8.17.2's objection headers — `Sec-GPC: 1`,
     * `DNT: 1` — so an operator reading an access log sees one convention
     * rather than two.
     */
    public const string CONSENT_GIVEN = '1';

    /**
     * 🛑 The header that says who caused the request, and the only value that
     * may carry a consent assertion.
     *
     * § Why an assertion needs this at all. `GET /_/search` is a public read,
     * so any third-party page can cause a reader's browser to issue one —
     * `<img src="https://docs.example.org/_/search?q=…&consent=1">` is enough,
     * and the response being unreadable cross-origin does not matter because
     * the row is written before anything is returned. Without this check the
     * assertion would be a claim about a *third party's* consent, carried on a
     * request that third party never made, and {@see VisitorHash} would key the
     * row by **their** truncated network.
     *
     * 🛑 `Sec-Fetch-Site` is sound for this because page script cannot touch
     * it: the `Sec-` prefix makes it a forbidden header name, so `fetch()` and
     * `XMLHttpRequest` may neither set nor remove it, and the browser writes it
     * on every request from a browsing context. §14's trap list already records
     * that Laravel's own `PreventRequestForgery` rests on the same header, so
     * this is the project's existing judgement applied where it belongs rather
     * than a new one.
     *
     * 🛑 **`same-site` is NOT accepted, and that is specific to this product.**
     * §2 is explicit that built documentation is "attacker-controlled HTML and
     * JavaScript served from your own domain", and §8.1.4 puts every project's
     * documentation on one registrable domain. So a hostile build on
     * `evil.docs.example.org` is same-site with `victim.docs.example.org` and
     * could forge an assertion for its sibling's readers. Only the document's
     * own origin — which is where the chrome's own search fetch comes from —
     * may assert.
     *
     * 🛑 An **absent** header is refused too, which is the fail-closed
     * direction §8.17.1 requires and is also the whole defence: the attack
     * needs a browser, because a browser is what lends the request the reader's
     * address. Accepting an absent header would leave the hole open for exactly
     * the readers whose browser does not report the site. Chrome has sent it
     * since 76, Firefox since 90 and Safari since 16.4, all outside §6.4's
     * "browsers released within roughly two years" window, so the cost is an
     * uncounted search for a reader on a browser this product does not claim to
     * support — the same outcome as a reader with no consent platform, which
     * §8.17.1 already accepts.
     *
     * This does not decide authorisation and could not: §8.12.23 forbids an
     * authorisation outcome varying with a client header, and an architecture
     * test greps the four `app/Access` files for exactly this header name. What
     * is decided here is whether a row is written. The search is answered
     * identically either way.
     */
    public const string FETCH_SITE = 'Sec-Fetch-Site';

    /** The one `Sec-Fetch-Site` value that may carry a consent assertion. */
    public const string FETCH_SITE_OWN_ORIGIN = 'same-origin';

    /**
     * The whole vocabulary lives in {@see AnalyticsEvent}, which is a closed
     * set rather than a list of constants — see that enum for why the
     * difference matters at the one `match` that dispatches on it.
     *
     * 🛑 It is an allowlist, and an unknown event is refused with 400 rather
     * than ignored. §8.16.12's rule about an injected `filter` parameter —
     * ignore it silently, because a rejection confirms the name is real — does
     * not apply here and the asymmetry is deliberate: `event` is not a smuggled
     * parameter, it is the one field the endpoint dispatches on, and an
     * unrecognised value means the runtime and the server disagree about the
     * contract version. Silently recording nothing would make that a bug
     * somebody finds in six months by noticing a missing figure.
     */
    public const string EVENT_VIEW = AnalyticsEvent::View->value;

    /** §8.17.7's "was this page helpful". */
    public const string EVENT_FEEDBACK = AnalyticsEvent::Feedback->value;

    /**
     * Largest accepted request body, in bytes.
     *
     * The whole payload is an event name, a path and at most a referrer. 4 KiB
     * is roughly twice the sum of the longest legitimate values, and the cap is
     * read **before** the body is decoded — §9.3.5 names 404 bursts as an abuse
     * class, and an unauthenticated endpoint that JSON-decodes whatever arrives
     * is a cheaper one to flood than a document.
     */
    public const int MAX_BODY_BYTES = 4096;
}
