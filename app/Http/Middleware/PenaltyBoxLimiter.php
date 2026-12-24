<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Auth\Providers\ReaderThrottle;
use App\Metrics\MetricStore;
use App\Metrics\Sli;
use App\Search\SearchContract;
use App\Serving\CachePolicy;
use App\Serving\PenaltyBox;
use App\Support\LimiterAddress;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 🛑 §8.11.8's penalty box, applied: its call site.
 *
 * > §8.11.8: "404 responses MUST be edge-cacheable with a short TTL, and a
 * > progressive per-source penalty-box limiter MUST apply to 404 bursts **and
 * > search**. Read the Docs' June 2026 DDoS targeted exactly these paths."
 *
 * ## 🛑 Why the call site matters
 *
 * {@see PenaltyBox} is progressive and hashes its source, and without a call
 * site in `app/` it does nothing. Constructing it in a test and calling
 * `record()` sixty times proves the counter counts; it cannot prove a
 * request ever reaches it. Unreached, a flood of distinct 404s is answered
 * by the application at full cost, which is the attack §8.11.8 names by
 * date.
 *
 * It is a recurring defect class: a control an operator can read about,
 * watch in the metrics list (§9.5 publishes "penalty-box trips" as an SLI)
 * and rely on, that does nothing. An unreachable limiter and a weak one
 * look identical from the outside.
 *
 * So this middleware is one class with one job, named in both route groups of
 * the documentation origin, and §17's "500 queries trip the penalty box and
 * return 429 with `Retry-After`" is asserted by **sending 500 requests**.
 *
 * ## 🛑 Why the two classes are checked at different times
 *
 * {@see PenaltyBox} states its own rule: "it gates the *answer*, not the work",
 * because a box consulted before resolution would add a cache read to every
 * ordinary request to defend against a rare one.
 *
 * - **Search** is checked **before** the handler, and that does not break the
 *   rule: this endpoint is in the penalisable class by definition, so the cache
 *   read is not paid by ordinary document requests at all. A search is also the
 *   expensive request — §8.16.6 measures the filtered match at p95 80 ms — so
 *   shedding it before the engine is asked is the whole point of having a
 *   limiter on it.
 * - **404s** can only be recognised **after** the handler, because "this path
 *   does not exist" is the resolver's answer and nothing cheaper knows it. A
 *   penalised source therefore still pays for resolution; what it does not get
 *   is a response worth sending. That is the trade-off §8.11.8 already made by
 *   asking for edge-cacheable 404s in the same sentence — the edge absorbs the
 *   repeats, and this sheds the distinct ones a cache can never help with.
 *
 * ## 🛑 It must run after TrustEdgeProxies and the routes say so
 *
 * The source is `$request->ip()`. On the documentation origin that is the
 * **edge's** address unless {@see TrustEdgeProxies} has run, and on the
 * `web` group alone it would not: no reader request goes there. A
 * per-source limiter keyed on the edge would put every
 * reader on the internet in one bucket and close search for all of them within
 * seconds of ordinary traffic, while looking exactly like a working limiter.
 * `routes/docs.php` names both, in that order, and `SearchEndpointTest`
 * asserts the ordering by sending a forwarded address through the real
 * pipeline.
 *
 * ## 🛑 And after RejectNonCanonicalPath, which comes before both
 *
 * The search check reads the cache before the handler, so it is a cache lookup
 * in §8.9.6's sense, and §8.9.6 puts the canonical-path rejection before any.
 * Run first (S2-17), this middleware would look a non-canonical path that
 * the router still matched as `/_/search` up in the penalty box before it
 * was refused, and a penalised source would get this class's 429 where
 * §8.9.6 says 400. `CanonicalPathOrderingTest` counts the reads.
 */
final readonly class PenaltyBoxLimiter
{
    /**
     * @param  PenaltyBox  $box  the per-source penalty box (§8.11.8)
     * @param  MetricStore  $metrics  the counters kept between scrapes (§15.1)
     */
    public function __construct(
        private PenaltyBox $box,
        private MetricStore $metrics,
    ) {}

    /**
     * Count a source's 404s and searches, and refuse them once it is in the penalty box (§8.11.8).
     *
     * @param  \Closure(Request): Response  $next
     */
    public function handle(Request $request, \Closure $next): Response
    {
        // An IPv6 /64 is one source (RM-626).
        $source = $request->ip() === null ? null : LimiterAddress::of($request->ip());

        if ($source === null) {
            /*
             * No address at all — a unit-test request or a transport that does
             * not have one. There is no source to hold off, so the limiter has
             * nothing to say; it is not an error and it is not a refusal.
             */
            return $next($request);
        }

        // 🛑 Either spelling (RM-622): `/_/search/` reaches the same search, and was neither limited nor counted.
        $isSearch = rtrim($request->getPathInfo(), '/') === SearchContract::PATH;

        if ($isSearch && $this->box->isPenalised($source)) {
            return $this->refuse($source);
        }

        $response = $next($request);

        if (! $isSearch && $response->getStatusCode() !== 404) {
            return $response;
        }

        /*
         * 🛑 A 404 is recorded even when the source is already held, and that
         * is what makes it a penalty box rather than a rate limiter: a source
         * that keeps hammering keeps its penalty running, and the next one,
         * in {@see PenaltyBox::penalise()}, is twice as long.
         *
         * A held search is the exception, refused above before it is
         * recorded, so its `Retry-After` counts down and the penalty lapses
         * when it says (`SearchEndpointTest`'s countdown test). This comment
         * said a refused search was counted too, and it was not (RM-807,
         * B22-13).
         */
        /*
         * Read BEFORE the record, and that is not a reordering for its own
         * sake. `record()` returns true whenever it APPLIES a penalty, which on
         * a sustained flood is every request past the allowance — the doubling
         * in {@see PenaltyBox::penalise()} depends on exactly that. So "did
         * this source just cross over" is answerable only by knowing whether it
         * was already being held off.
         *
         * It costs no extra read on the common path: the refusal condition
         * below used to read the same value AFTER the record, and
         * penalised-after is `was-penalised OR tripped` by construction, since
         * `record()` returns true exactly when it penalises.
         */
        $wasPenalised = $this->box->isPenalised($source);

        $tripped = $this->box->record($source);

        if ($tripped && ! $wasPenalised) {
            /*
             * 🛑 §15.1's "penalty-box trips": the moment a source CROSSES into
             * a penalty, not every penalty applied while it is in one.
             *
             * The distinction is the whole value of the metric. A sustained
             * flood earns a penalty on every request past the allowance, so
             * counting those would measure the flood's size — which the 404
             * counter already does — while counting crossings measures how many
             * distinct sources the limiter has had to hold off. Those answer
             * different questions, and an operator alerting on the second does
             * not want the first.
             *
             * One cache write per crossing, which by construction happens once
             * per source per penalty window: a trip is rare precisely because
             * it works.
             */
            $this->metrics->increment(Sli::PenaltyBoxTrips);
        }

        if ($tripped || $wasPenalised) {
            return $this->refuse($source);
        }

        return $response;
    }

    /**
     * §8.11.8's 429.
     *
     * 🛑 `Retry-After`, which §17 names in the exit criterion, and it is safe to
     * send here for the reason {@see ReaderThrottle} says it
     * is **not** safe on a credential path: there, the header's presence would
     * confirm that the credential being guessed at exists. A penalty box is
     * keyed on the source and says nothing about what exists, so telling an
     * honest client exactly how long to wait costs nothing and is the difference
     * between a crawler that backs off and one that retries in a loop.
     *
     * 🛑 No body. §8.11.8 makes this the response a flood receives, so it stays
     * the cheapest thing the application can emit — the same reasoning
     * `DocumentController::refuse()` records for the bare 404.
     */
    private function refuse(string $source): Response
    {
        $seconds = $this->box->secondsRemaining($source) ?? PenaltyBox::FIRST_PENALTY_SECONDS;

        return new Response('', 429, [
            'Retry-After' => (string) $seconds,
            'X-Content-Type-Options' => 'nosniff',
            ...CachePolicy::forPenalty()->headers(),
        ]);
    }
}
