<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Search;

use App\Access\ReaderContext;
use App\Search\Engines\MysqlVocabulary;
use App\Serving\RoutingSnapshot;
use App\Serving\SnapshotMount;

/**
 * 🛑 The one entry point for a reader's search. Parse, authorise, match,
 * compute URLs.
 *
 * > §8.16.6: "Search MUST be proxied server-side; no browser-readable search
 * > token of any kind MUST be issued."
 *
 * This class is that proxy. Nothing else in DocUp may call a
 * {@see SearchEngine} on a reader's behalf, and `SearchArchitectureTest`
 * asserts it: an engine reached from anywhere else would be an engine reached
 * without {@see SearchScopes} having run, and §8.16.6's "server-side only"
 * would be a convention rather than a structure.
 *
 * ## The order of operations is the security property
 *
 * 1. **Parse.** {@see QueryParser} reduces the reader's string to terms,
 *    phrases and scope *requests*. No filter expression exists at any point.
 * 2. **Authorise.** {@see SearchScopes} asks `EffectiveAccess`, per version,
 *    with `AccessSurface::Search` — which is where §8.12.21's generation gate
 *    fires. The result is a set of build keys.
 * 3. **Match.** The engine receives the parsed query and that set, and can
 *    only narrow it.
 * 4. **Compute.** {@see SearchUrls} turns build-relative hits into URLs from
 *    the manifest (§8.16.5).
 * 5. **Decide each page.** 🛑 Step 2 decides versions, and a path rule names
 *    pages, so {@see SearchScopes::readable()} puts every hit to the gate at
 *    the path its URL names before it becomes a result (§8.12.9, C-02).
 *
 * Step 2 cannot be skipped, because step 3 takes its output as a parameter and
 * both drivers return nothing for an empty one. That is the whole design: the
 * filter is not something a driver remembers to apply, it is the only thing a
 * driver is given.
 *
 * ## 🛑 Step 0, added by §8.16.10: reach
 *
 * {@see SearchReach} decides *which mounts* step 2 is asked about, from the
 * host's own routing snapshot and the parsed scope requests. It runs before
 * authorisation and it cannot substitute for it: every mount it returns is put
 * through the per-version gate loop regardless, so a wider reach cannot produce
 * a wider answer. The cross-project refusal lives in `SearchReach`, with its
 * reasons, for the callers that have no host to resolve a collection against.
 */
final readonly class SearchQuery
{
    /**
     * §9.2's search budget is p95 < 200 ms at 500k sections, and §8.16.6's
     * measured cost "scales with **match-set size, not result limit**" — so
     * this cap is about the response and the reader, not about the query's
     * cost. Ten is what §8.15.8's combobox shows.
     */
    public const int DEFAULT_LIMIT = 10;

    /** The most results one call will return. */
    public const int MAX_LIMIT = 50;

    /**
     * How many hits the one wider fetch asks for when path rules withheld
     * part of a page of results (§8.12.9, C-02).
     *
     * Four times {@see self::MAX_LIMIT}: enough that a reader with a few
     * protected pages among their matches still gets a full page, and small
     * enough that the second query costs what the first did — the engines'
     * cost is the match set, not the limit (§8.16.6). A reader whose matches
     * are almost all withheld gets fewer results than they asked for, which is
     * the best-effort §8.12.9 promises and the access guide says.
     */
    public const int REFILL_LIMIT = 200;

    /**
     * @param  SearchEngine  $engine  the configured search driver (§8.16.1)
     * @param  QueryParser  $parser  the minimum query syntax (§8.16.12)
     * @param  SearchScopes  $scopes  the visibility filter, applied server-side only (§8.16.6)
     * @param  SearchUrls  $urls  a result's URL, computed at query time (§8.16.5)
     * @param  SearchReach  $reach  which mounts a query may look at (§8.16.10)
     * @param  SearchPlaces  $places  how many searches the default engine runs at once (RM-413)
     * @param  MysqlVocabulary  $vocabulary  the words the default engine cannot look up (RM-422)
     */
    public function __construct(
        private SearchEngine $engine,
        private QueryParser $parser,
        private SearchScopes $scopes,
        private SearchUrls $urls,
        private SearchReach $reach,
        private SearchPlaces $places,
        private MysqlVocabulary $vocabulary,
    ) {}

    /**
     * Search within one resolved project.
     *
     * @param  string  $queryString  exactly as the reader typed it
     * @param  SnapshotMount  $mount  the resolved mount — §12.3's per-host
     *                                `mount_exposure` arrives with it, which is
     *                                why a search is answered against a mount
     *                                and not against a project
     * @param  ReaderContext|null  $reader  null is anonymous
     * @param  RoutingSnapshot|null  $snapshot  the host's snapshot, where the
     *                                          caller has one. 🛑 Required for
     *                                          §8.16.10's cross-project search:
     *                                          without it a `collection:` or
     *                                          foreign `project:` request
     *                                          reaches nothing, because the
     *                                          mounts a result could be given a
     *                                          URL on are the host's and no
     *                                          other source of them is
     *                                          permitted (§8.9.4)
     */
    public function forMount(
        string $queryString,
        SnapshotMount $mount,
        ?ReaderContext $reader = null,
        int $limit = self::DEFAULT_LIMIT,
        ?RoutingSnapshot $snapshot = null,
    ): SearchOutcome {
        $limit = max(1, min(self::MAX_LIMIT, $limit));
        $query = $this->parser->parse($queryString);

        if ($query->isEmpty()) {
            /*
             * 🛑 Before authorisation, and deliberately: a query with nothing
             * to match cannot return anything whoever asked, so answering it
             * here spends no decision and writes no §20.3 record. An empty
             * query from an anonymous reader is not an access event.
             */
            return new SearchOutcome([], SearchState::EmptyQuery, $this->engine->driver());
        }

        $scope = $this->scopes->forMounts(
            $this->reach->forQuery($snapshot, $mount, $query->scopes),
            $reader,
            $query->scopes,
        );

        /*
         * 🛑 Gated **and** empty, which for a single project is the same thing and
         * for a collection is not.
         *
         * §8.12.21 disables one project's search. Where that project is the only
         * one reached, the scope is empty and the reader is told search is
         * unavailable, exactly as before. Where a collection search reached five
         * members and one was gated, there are still four projects' facts to
         * answer from, and reporting `GenerationStale` would mean one stale
         * member silenced the whole collection — a project republishing would
         * take out its neighbours' search, which is precisely the blast radius
         * §8.16.5's shared-build design exists to avoid.
         */
        if ($scope->gateClosed && $scope->isEmpty()) {
            return new SearchOutcome([], SearchState::GenerationStale, $this->engine->driver());
        }

        if ($scope->isEmpty()) {
            /*
             * Not authorised, or never indexed. Distinguished for the operator
             * by {@see SearchGenerations::isIndexed()}, which is one read the
             * denying path can afford because it only runs when there is
             * nothing to search anyway.
             */
            $state = SearchGenerations::forProject($mount->project->id)->isIndexed()
                ? SearchState::NotAuthorised
                : SearchState::NotIndexed;

            return new SearchOutcome([], $state, $this->engine->driver());
        }

        return $this->answer($query, $scope, $reader, $limit);
    }

    /**
     * §8.24.5's agent search: one query over several projects' canonical
     * mounts, for one reader, answered with the same pipeline as
     * {@see self::forMount()} — the §8.12.21 gate, then {@see self::answer()}.
     *
     * One engine query rather than one per project, because §9.2's MCP
     * search budget is the search budget plus 20 ms and a query per project
     * would multiply the FULLTEXT predicate's cost (§18.4) by their number.
     * The query's own `project:` and `collection:` scopes are ignored: the
     * caller has already decided which mounts an agent may search, and a
     * scope in the text must not reach past that.
     *
     * @param  list<SnapshotMount>  $mounts  the projects in scope, already exposed (§8.24.1)
     * @param  string|null  $version  one version's slug, applied to every mount
     */
    public function forMounts(
        string $queryString,
        array $mounts,
        ?ReaderContext $reader,
        int $limit = self::DEFAULT_LIMIT,
        ?string $version = null,
    ): SearchOutcome {
        $limit = max(1, min(self::MAX_LIMIT, $limit));
        $query = $this->parser->parse($queryString);

        if ($query->isEmpty() || $mounts === []) {
            return new SearchOutcome([], SearchState::EmptyQuery, $this->engine->driver());
        }

        $requests = $version === null ? [] : [new ScopeRequest(ScopeKind::Project, '', $version)];
        $scope = $this->scopes->forMounts($mounts, $reader, $requests);

        if ($scope->gateClosed && $scope->isEmpty()) {
            return new SearchOutcome([], SearchState::GenerationStale, $this->engine->driver());
        }

        if ($scope->isEmpty()) {
            return new SearchOutcome([], SearchState::NotAuthorised, $this->engine->driver());
        }

        return $this->answer($query, $scope, $reader, $limit);
    }

    /**
     * What the engine finds in an authorised scope, each hit decided for this
     * reader (§8.12.9), with one refill.
     *
     * 🛑 Shared by {@see self::forMount()} and {@see self::forMounts()}, so
     * that a limit on the engine is a limit on both. Agents' searches had
     * their own copy of this and would have run outside
     * {@see SearchPlaces}: fifty agents could still have stopped MySQL after
     * RM-413 limited everybody else (RM-417).
     */
    private function answer(ParsedQuery $query, AuthorisedScope $scope, ?ReaderContext $reader, int $limit): SearchOutcome
    {
        if (! $this->engine->isReachable()) {
            return new SearchOutcome([], SearchState::EngineUnavailable, $this->engine->driver());
        }

        // Here and not in the engine, so that the excerpts are made from the words that were looked for.
        if ($this->engine->driver() === SearchDriver::MysqlFulltext) {
            $query = $this->vocabulary->searchable($query);
        }

        /*
         * 🛑 A refusal from the engine is an empty result set, never an
         * exception on a reader's path. `SearchRefused`'s own docblock states
         * the reason: §8.16.1 makes the default engine serviceless so that the
         * optional one's outage is survivable, and that promise is kept here or
         * nowhere.
         */
        /*
         * 🛑 Where a path rule may withhold hits, the wider set is asked for
         * the first time, and there is no second query. A second query ran
         * only when a hit had been withheld, so an anonymous reader could time
         * an exact phrase against `limit=1` and learn whether it sat on a
         * protected page (RM-796, B27-11). The engine's cost is the match set,
         * not the limit.
         */
        $first = $scope->pathRules ? max($limit, self::REFILL_LIMIT) : $limit;

        try {
            $hits = $this->hits($query, $scope, $first);
        } catch (SearchRefused $refused) {
            return new SearchOutcome(
                [],
                $refused->rejection === SearchRejection::Busy ? SearchState::Busy : SearchState::EngineUnavailable,
                $this->engine->driver(),
            );
        }

        $candidates = $this->urls->candidates($hits, $scope);
        $readable = $this->scopes->readable($candidates, $reader);

        /*
         * 🛑 One wider fetch, and only when path rules, or a page that is gone
         * since the index was read, cost the reader part of a full page. Nothing withheld means the engines see exactly the
         * query they always did. Withheld hits on a page the engine filled
         * mean there may be readable matches beyond it, so the query runs once
         * more at {@see self::REFILL_LIMIT} and every hit is decided again.
         * Once, not until full: a loop would let a reader with no grant make
         * the engine walk every protected match in the index.
         *
         * A refusal on the second fetch keeps the first answer, which was
         * already decided and is still correct, only shorter.
         */
        if (! $scope->pathRules && count($readable) < $limit && count($readable) < max(count($candidates), count($hits)) && count($hits) >= $limit) {
            try {
                $wider = $this->hits($query, $scope, self::REFILL_LIMIT);
                $candidates = $this->urls->candidates($wider, $scope);
                $readable = $this->scopes->readable($candidates, $reader);
            } catch (SearchRefused) {
                // The first, decided answer stands, busy or not.
            }
        }

        return new SearchOutcome(
            $this->urls->resultsFor($readable, $limit, $query),
            SearchState::Answered,
            $this->engine->driver(),
        );
    }

    /**
     * The engine's hits, in one of {@see SearchPlaces}' places on the default
     * engine.
     *
     * 🛑 Only there. The cost RM-413 limits is InnoDB holding a `MATCH`'s whole
     * match set in the database's memory; Meilisearch is a service of its own
     * with its own limits, and making its searches queue here would slow them
     * for nothing.
     *
     * @return list<DocumentHit>
     *
     * @throws SearchRefused when the engine refuses, or no place came free ({@see SearchRejection::Busy})
     */
    private function hits(ParsedQuery $query, AuthorisedScope $scope, int $limit): array
    {
        if ($this->engine->driver() !== SearchDriver::MysqlFulltext) {
            return $this->engine->search($query, $scope, $limit);
        }

        return $this->places->run(fn (): array => $this->engine->search($query, $scope, $limit));
    }
}
