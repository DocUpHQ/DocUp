<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Serving;

use App\Access\AccessSurface;
use App\Analytics\AnalyticsContract;
use App\Analytics\AnalyticsGate;
use App\Analytics\AnalyticsRecorder;
use App\Analytics\AnalyticsTarget;
use App\Auth\OrganisationContext;
use App\Auth\Providers\DegradedResponse;
use App\Http\Middleware\PenaltyBoxLimiter;
use App\Metrics\SwallowedErrors;
use App\Metrics\SwallowSite;
use App\Readers\ReaderResolver;
use App\Search\AuthorisedScope;
use App\Search\QueryParser;
use App\Search\ScopeRequest;
use App\Search\SearchContract;
use App\Search\SearchOutcome;
use App\Search\SearchPlaces;
use App\Search\SearchQuery;
use App\Search\SearchReach;
use App\Search\SearchState;
use App\Serving\CachePolicy;
use App\Serving\CanonicalPath;
use App\Serving\Resolver;
use App\Serving\RoutingSnapshotLoader;
use App\Serving\SnapshotMount;
use App\Serving\TransportSecurity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 🛑 §8.16.10's reader-facing search, at {@see SearchContract::PATH}.
 *
 * > §8.16.10: "Search MUST support project, collection and version filters,
 * > cross-project search within a collection, a public search API, and search
 * > analytics. Query strings MUST round-trip escaped, injected filter
 * > parameters MUST be ignored, and the penalty-box limiter MUST return 429
 * > under abuse."
 *
 * {@see SearchQuery} is the proxy §8.16.6 requires, over the index and
 * its engines. This is the endpoint, and it is thin on purpose: it
 * resolves, establishes the reader, and hands three values to
 * `SearchQuery`, where every decision that matters is made.
 *
 * ## 🛑 Three parameters are read, and that is the injected-filter defence
 *
 * `q`, `path` and `limit`. Nothing else is read — no `filter`, no `fq`, no
 * `scope`, no `project`, no `version`. §8.16.12 is explicit: "Filter
 * expressions MUST NOT be accepted from the client in any form; scope filters
 * are parsed from the query string and re-derived server-side against the
 * authorised view." So the scope filters arrive **inside `q`**, where
 * {@see QueryParser} reduces them to {@see ScopeRequest}s that
 * `EffectiveAccess` then has to agree with.
 *
 * That is why "an injected `filter` parameter is ignored" is not a validation
 * rule here: there is no code that could read one. A rule that rejected
 * `filter` would be a list somebody has to keep complete; a method that reads
 * three named parameters cannot be incomplete.
 *
 * 🛑 A fourth parameter has **meaning** on this endpoint without being read
 * here: {@see AnalyticsContract::CONSENT}, §8.17.1's consent
 * assertion, which {@see AnalyticsGate} reads off the request
 * when the search-query rollup is written. It is deliberately not read in this
 * class — that would be a second consent check, and §4.3/7 gives the gate the
 * only one — and it is deliberately not able to change the answer: it is
 * consulted after the results exist, by a call whose return value this
 * controller discards. A test asserts the result set is byte-identical with the
 * parameter present, absent and set to any other value, because "a parameter
 * that cannot affect the answer" is a claim worth failing a build over rather
 * than a sentence in a comment.
 *
 * ## 🛑 Why an unauthorised reader gets 200 and an empty list
 *
 * Unlike {@see AddonsController}, this endpoint does not refuse with the
 * project's §8.12.23 status. A result set is already the shape that cannot
 * disclose: {@see AuthorisedScope} records that an anonymous reader
 * on a private project, a gated project, an unindexed project and a `project:`
 * filter naming something unreadable all produce the same empty list, and
 * §8.12.23's reasoning for 404-over-403 is exactly that the denying case must
 * look like the ordinary one. A 404 here would say "this project exists and you
 * may not search it", which is more than the document itself admits.
 *
 * 🛑 So an address that serves nothing answers the same empty list (RM-390).
 * It used to answer 404, and beside a private project's 200 that was the
 * disclosure the paragraph above rules out: the two told an anonymous caller
 * which private projects exist.
 *
 * 🛑 The one other answer is a busy search: a 503 with `Retry-After` when
 * every place for a search on the default engine was taken (RM-413,
 * {@see SearchPlaces}). It discloses nothing, because a search only waits for
 * a place once the reader's scope holds something they may search: a reader
 * who may search nothing here gets the empty list however busy the
 * installation is.
 *
 * ## The two things this class does that `SearchQuery` cannot
 *
 * 1. **Resolve.** §8.9.4 permits the project to come from the request's own host
 *    and path and from nothing else, so the path arrives as a parameter and is
 *    re-canonicalised rather than trusted — the same obligation
 *    {@see AddonsController} carries, for the same reason.
 * 2. **Hand over the snapshot**, which is what makes §8.16.10's cross-project
 *    search possible at all: {@see SearchReach} takes its mounts
 *    from the host's own routing snapshot, because a project not mounted here
 *    has no URL a result could be given.
 *
 * The limiter is {@see PenaltyBoxLimiter}, named in the route group rather than
 * called here, because §8.11.8 gives one limiter to two response classes and
 * the 404 half has no controller of its own.
 */
final readonly class SearchController
{
    /**
     * The longest document path this endpoint will consider.
     *
     * The same bound {@see AddonsController} applies, for the same reason: a
     * megabyte query string is refused before any resolution rather than after.
     */
    private const int MAX_PATH_BYTES = 2048;

    /**
     * @param  RoutingSnapshotLoader  $snapshots  the host's routing snapshot, the serving path's
     *                                            one database read (§8.9.1)
     * @param  Resolver  $resolver  the one mount matcher (§4.3/7)
     * @param  ReaderResolver  $readers  the reader a request presents
     * @param  SearchQuery  $search  a reader's search: parse, authorise, match
     * @param  OrganisationContext  $organisations  scopes each read to one organisation
     * @param  AnalyticsRecorder  $analytics  the one write path for analytics (§8.17)
     */
    public function __construct(
        private RoutingSnapshotLoader $snapshots,
        private Resolver $resolver,
        private ReaderResolver $readers,
        private SearchQuery $search,
        private OrganisationContext $organisations,
        private AnalyticsRecorder $analytics,
    ) {}

    /** Search the documentation the reader may read (§8.16.10). */
    public function __invoke(Request $request): Response
    {
        $snapshot = $this->snapshots->load((string) $request->getHost());
        TransportSecurity::remember($request, $snapshot); // §8.10.19, applied on the way out (RM-807, B22-11)

        $path = $this->pathFrom($request);

        // About the request's syntax, so decided before anything that exists is consulted (§8.9.6).
        if ($path === null) {
            return $this->refuseThePath();
        }

        $query = $this->queryFrom($request);

        if (! $snapshot->servable || $snapshot->domainId === null || $snapshot->mounts === []) {
            return $this->respond($query, []);
        }

        $route = $this->resolver->resolveRoute($snapshot, $path);
        $mount = $route->mount ?? $snapshot->matchFor($path)?->mount;

        if (! $mount instanceof SnapshotMount) {
            return $this->respond($query, []);
        }

        $reader = $this->readers->establish(
            $request,
            $snapshot->domainId,
            $mount->project,
            AccessSurface::Search,
        );

        /*
         * 🛑 §8.12.19 on this surface too (RM-483): with a sign-in method
         * degraded nobody's identity can be checked, and answering as the
         * public is the fallback §8.12.19 forbids.
         */
        if ($reader->isDegraded()) {
            return DegradedResponse::for((string) $reader->degradedBinding);
        }

        /*
         * 🛑 The tenant is declared before the query, for the reason
         * {@see AddonsController} records: `SearchScopes` reads
         * `search_mount_scopes` across organisations with an explicit predicate,
         * but the collection lookup in `SearchReach` and the manifest reads in
         * `SearchUrls` go through models that §8.2.1's global scope applies to.
         * Scoped to the organisation the host resolved to and no wider, because
         * the snapshot already decided the tenant and §8.9.4 forbids
         * re-deriving it.
         */
        $outcome = $this->organisations->withinOrganisation(
            (string) $mount->project->organisationId,
            fn () => $this->search->forMount(
                $query,
                $mount,
                $reader->context,
                $this->limitFrom($request),
                $snapshot,
            ),
        );

        if ($outcome->state === SearchState::Busy) {
            return $this->busy($query);
        }

        /*
         * 🛑 §8.17.5's search-query rollup, recorded **here** and not by the
         * browser.
         *
         * The server already holds both the query and the result count, and
         * §8.17.5 requires "query redaction before storage" — which is only
         * meaningfully true if the raw string never leaves the process that
         * already had it. A client-reported search event would be a second,
         * forgeable source for a column this product promises is redacted.
         *
         * 🛑 Only when the search actually ran. `SearchState::Answered` is the
         * one case where an empty result set means "nothing matched"; every
         * other state means the search was refused, gated or unavailable, and
         * recording those as zero-result queries would make the operator's
         * most useful signal — "readers search for this and find nothing" —
         * indistinguishable from "search has been off for a week".
         *
         * The refusal value is discarded: this endpoint's response belongs to
         * the reader's search, not to the operator's measurement, and a header
         * about analytics on a search response would be noise on the hot path.
         */
        if ($outcome->state === SearchState::Answered) {
            try {
                $this->analytics->searchQuery(
                    $request,
                    AnalyticsTarget::fromSnapshot($mount->project),
                    $query,
                    count($outcome->results),
                );
            } catch (\Throwable $e) {
                /*
                 * 🛑 Reported, never raised, for the same reason as the
                 * broken-link write in {@see \App\Http\Controllers\Serving\DocumentController}:
                 * measurement sits here on the path of a reader's answer, and
                 * a search that becomes a 500 because the `search_queries`
                 * rollup deadlocked, filled or was mid-migration would be an
                 * observability feature taking away the response it exists to
                 * observe. The results are already computed at this point; an
                 * upsert on a counter table must not be able to discard them.
                 *
                 * This call site was unguarded until review found it, while
                 * the 404 one was guarded and its comment claimed to be "the
                 * only place in §8.17 where measurement sits on the path of a
                 * reader's answer". The guard was right and the uniqueness
                 * claim was wrong - an invariant asserted in a comment at one
                 * of its two sites, which is how the second one came to be
                 * written without it.
                 *
                 * Reported and not a silent swallow: counted on `/metrics`
                 * and logged, throttled (RM-238), so an operator whose query
                 * list stopped filling can then find out why.
                 */
                SwallowedErrors::report(SwallowSite::AnalyticsSearchQuery, $e);
            }
        }

        return $this->respond($query, $outcome->toPayload()['results']);
    }

    /**
     * What the reader typed, bounded.
     *
     * 🛑 Bounded **here** as well as in {@see QueryParser::parse()}, because
     * this value is echoed: the parser truncates what it parses and keeps the
     * original on `ParsedQuery::$raw`, so without this cap the response would
     * carry back however many megabytes a client sent. Truncation rather than a
     * 400, under §8.16.12's degradation rule — a reader who pasted a document
     * into a search box wants results, not a validation message.
     */
    private function queryFrom(Request $request): string
    {
        $raw = $request->query(SearchContract::QUERY);

        if (! is_string($raw)) {
            return '';
        }

        /*
         * 🛑 Made valid UTF-8 before it is measured or echoed. `q=%FF`, or an
         * old Latin-1 link such as `q=caf%E9`, reached the JSON encoder raw
         * and was answered 500 on every documentation host (RM-808, B22-9).
         */
        $raw = mb_scrub($raw, 'UTF-8');

        return mb_strlen($raw) > QueryParser::MAX_QUERY_LENGTH
            ? mb_substr($raw, 0, QueryParser::MAX_QUERY_LENGTH)
            : $raw;
    }

    /**
     * How many results to return.
     *
     * Clamped by {@see SearchQuery} itself rather than validated here, so the
     * cap is one number in one place; a non-numeric value is the default rather
     * than an error, for the degradation reason above.
     */
    private function limitFrom(Request $request): int
    {
        $raw = $request->query(SearchContract::LIMIT);

        return is_numeric($raw) ? (int) $raw : SearchQuery::DEFAULT_LIMIT;
    }

    /**
     * The document path, canonicalised, or null when it is not one.
     *
     * An absent parameter means the host root, exactly as
     * {@see AddonsController::pathFrom()} treats it: a runtime loaded on a
     * version root sends `/`, and a caller asking for nothing in particular
     * gets the project the host's own mount table resolves.
     */
    private function pathFrom(Request $request): ?string
    {
        $raw = $request->query(SearchContract::PATH_PARAMETER);

        if (! is_string($raw) || $raw === '') {
            return '/';
        }

        if (strlen($raw) > self::MAX_PATH_BYTES) {
            return null;
        }

        $path = parse_url($raw, PHP_URL_PATH);

        if (! is_string($path) || $path === '' || ! str_starts_with($path, '/')) {
            return null;
        }

        /*
         * 🛑 §8.9.6's canonical form, applied to reader input rather than
         * assumed — `RejectNonCanonicalPath` ran against `/_/search` and not
         * against this parameter, so the check happens here or the parameter is
         * a hole beside a locked door.
         */
        return CanonicalPath::isCanonical($path) ? $path : null;
    }

    /**
     * The answer.
     *
     * 🛑 `JSON_HEX_TAG` and friends, which is how §17's "a `<script>` query
     * round-trips escaped" is satisfied **by encoding rather than by
     * sanitising**. The query and the highlight segments both carry text the
     * reader typed, and escaping it at the point of display would put the
     * obligation on every consumer — the chrome runtime, an `api_only`
     * integration, a future email digest — any one of which can forget. Hex
     * encoding `<`, `>`, `&`, `'` and `"` in the JSON itself means the bytes
     * `<script` never appear in the response at all, so the escaping holds even
     * where the body is pasted somewhere it should not be.
     *
     * 🛑 The cache directive comes from {@see CachePolicy::forSearch()} and not
     * from here, because §9.3.2's architecture test looks in exactly one place
     * for a cacheability decision and a controller writing its own is a second
     * place that has to stay right forever.
     *
     * @param  string  $query  what the reader typed, bounded by {@see self::queryFrom()}
     * @param  list<array<string, mixed>>  $results  as {@see SearchOutcome::toPayload()} shapes them
     */
    private function respond(string $query, array $results): Response
    {
        return new JsonResponse(
            [
                /*
                 * 🛑 Echoed back, and {@see \App\Search\ParsedQuery::$raw} says it
                 * is kept "for §8.16.10's round-trip assertion and for nothing
                 * else". There is a second, operational reason to send it: a
                 * search-as-you-type client has several requests in flight at once
                 * and they do not come back in order, so a response that does not
                 * say which query it answers can only be applied by guessing. The
                 * runtime drops any response whose `query` is not the current one.
                 *
                 * It is safe because of how it is encoded, not because of what it
                 * contains: the note above.
                 */
                'query' => $query,
                'version' => SearchContract::VERSION,
                'results' => $results,
            ],
            200,
            [
                ...CachePolicy::forSearch()->headers(),
                'X-Content-Type-Options' => 'nosniff',
                DocumentController::NOTICE_HEADER => 'search.answered',
            ],
            options: JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT,
        );
    }

    /**
     * Every place for a search was taken (RM-413): a 503 with `Retry-After`.
     *
     * 🛑 Not the empty list every other state answers with. An empty list
     * says "nothing matched", which is false here, and the runtime would show
     * it as "0 results". The body keeps the list's shape, with no results, so
     * a client that reads only `results` still gets an empty list and not an
     * error it cannot parse.
     */
    private function busy(string $query): Response
    {
        return new JsonResponse(
            [
                'query' => $query,
                'version' => SearchContract::VERSION,
                'results' => [],
            ],
            503,
            [
                ...CachePolicy::forSearch()->headers(),
                'Retry-After' => (string) SearchPlaces::RETRY_AFTER_SECONDS,
                'X-Content-Type-Options' => 'nosniff',
                DocumentController::NOTICE_HEADER => 'search.busy',
            ],
            options: JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT,
        );
    }

    /**
     * The one refusal: a `path` parameter that is not a path, with no body.
     *
     * 🛑 Not a denial of the *search*, and said of nothing that exists. See
     * the class note on why every other request is answered with a list.
     */
    private function refuseThePath(): Response
    {
        return new Response('', 400, [
            ...CachePolicy::forSearch()->headers(),
            'X-Content-Type-Options' => 'nosniff',
            DocumentController::NOTICE_HEADER => 'search.path_not_canonical',
        ]);
    }
}
