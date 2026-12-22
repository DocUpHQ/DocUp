<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Access\ReaderContext;
use App\Auth\Capability;
use App\Auth\OrganisationContext;
use App\Http\Controllers\Serving\SearchController;
use App\Http\Middleware\AuthenticateApiToken;
use App\Http\Middleware\RequireTokenCapability;
use App\Models\ApiToken;
use App\Models\Project;
use App\Search\QueryParser;
use App\Search\SearchContract;
use App\Search\SearchQuery;
use App\Search\SearchReach;
use App\Search\SearchState;
use App\Search\SearchRejection;
use App\Search\SearchPlaces;
use App\Search\SearchOutcome;
use App\Serving\CachePolicy;
use App\Serving\CanonicalLocations;
use App\Serving\RoutingSnapshot;
use App\Serving\RoutingSnapshotLoader;
use App\Serving\SnapshotMount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 🛑 §8.16.10's "public search API".
 *
 * > §8.16.10: "Search MUST support project, collection and version filters,
 * > cross-project search within a collection, **a public search API**, and
 * > search analytics."
 *
 * The same question {@see SearchController}
 * answers, asked by a machine. One {@see SearchQuery}, one `EffectiveAccess`,
 * one {@see QueryParser} — this controller's whole job is to turn a token into
 * a reader and a project into a mount.
 *
 * ## 🛑 Why the project is a route segment and not a parameter
 *
 * `token.can:project.view` is {@see RequireTokenCapability}, and it resolves
 * `{project}` **from the route**. It then checks two separate things: that the
 * token grants the capability, and that the human who minted it holds a role
 * conferring that capability *on this project* — so revoking a role closes the
 * token's access without the token being touched.
 *
 * A `?project=` parameter would have been read by this controller *after* the
 * middleware had already run and found no project to check. The route would
 * look authorised and would not be. Putting the project in the path means the
 * check cannot be bypassed by the shape of the request.
 *
 * ## 🛑 Why the reader is a `members` reader and no more
 *
 * {@see ReaderContext::member()} is §12.3's `members` rung: "a reader whose
 * identity maps to a role assignment or group on this organisation". That is
 * precisely what the middleware has just finished proving, so the rung is
 * **derived from a completed check** rather than asserted here.
 *
 * And no more than that. `member()` carries no satisfied bindings, so a version
 * whose policy names a specific binding — an employee IdP, a customer portal —
 * is not readable through this endpoint. That is correct rather than a
 * limitation to lift later: an API token is not a member of somebody's
 * directory group, and a token that could stand in for one would be a way to
 * read the employee section by asking a machine nicely.
 *
 * ## The snapshot comes from the project's own canonical host
 *
 * Federation needs a routing snapshot and an API request has no serving host.
 * The project's canonical location (§8.10.2) has one, so a `collection:` query
 * through the API reaches exactly the projects a reader on that project's own
 * documentation host would reach — no new rule, and no way for the API to reach
 * further than a browser can.
 *
 * A project no host serves answers an empty list. That is honest rather than a
 * degradation: such a project has no URL a result could be given, which is the
 * same reason {@see SearchReach} takes its mounts from a snapshot
 * at all.
 */
final readonly class ProjectSearchController
{
    /**
     * @param  RoutingSnapshotLoader  $snapshots  the host's routing snapshot, the serving path's
     *                                            one database read (§8.9.1)
     * @param  CanonicalLocations  $canonical  a project's canonical mount (§8.10.3)
     * @param  SearchQuery  $search  a reader's search: parse, authorise, match
     * @param  OrganisationContext  $organisations  scopes each read to one organisation
     */
    public function __construct(
        private RoutingSnapshotLoader $snapshots,
        private CanonicalLocations $canonical,
        private SearchQuery $search,
        private OrganisationContext $organisations,
    ) {}

    /**
     * 🛑 `string $project`, resolved here rather than by route binding.
     *
     * `bootstrap/app.php` keeps `SubstituteBindings` off the API routes
     * deliberately, "because the publish controller resolves its own models (so
     * that one 404 covers every out-of-reach case, per §8.2.2)". The same
     * applies here: another tenant's project, a project this token cannot view
     * and a slug that does not exist must all answer the same 404, and a
     * binding that 404'd on its own would have produced a *different* body for
     * the third case. A `Project` type hint would also have been silently
     * satisfied by an empty model from the container — authorising a search
     * against a project with no id.
     */
    public function __invoke(Request $request, string $project): JsonResponse
    {
        $resolved = (new Project)->resolveRouteBinding($project);

        if (! $resolved instanceof Project) {
            return new JsonResponse(['error' => 'not_found'], 404);
        }

        $project = $resolved;
        $query = $this->queryFrom($request);
        [$snapshot, $mount] = $this->locate($project);

        $outcome = $mount instanceof SnapshotMount
            ? $this->organisations->withinOrganisation(
                (string) $project->organisation_id,
                fn (): SearchOutcome => $this->search->forMount(
                    $query,
                    $mount,
                    $this->readerFor($request),
                    $this->limitFrom($request),
                    $snapshot,
                ),
            )
            : null;

        /*
         * RM-413: every place for a search was taken. A 503 the client can
         * retry, never an empty list that says nothing matched.
         */
        if ($outcome?->state === SearchState::Busy) {
            return new JsonResponse(
                ['error' => SearchRejection::Busy->value, 'message' => SearchRejection::Busy->reason()],
                503,
                [...CachePolicy::forSearch()->headers(), 'Retry-After' => (string) SearchPlaces::RETRY_AFTER_SECONDS],
            );
        }

        $results = $outcome?->toPayload()['results'] ?? [];

        return $this->respond([
            'query' => $query,
            'version' => SearchContract::VERSION,
            'project' => (string) $project->slug,
            'results' => $results,
        ]);
    }

    /**
     * The reader this token stands for.
     *
     * 🛑 The subject is the token's own id and not the holder's user id. §20.3's
     * decision log records who asked, and "this token" is the answer an
     * operator can act on: a token is revocable, a person is not. The holder is
     * reachable from the token row when an investigation needs them.
     */
    private function readerFor(Request $request): ReaderContext
    {
        $token = $request->attributes->get(AuthenticateApiToken::ATTRIBUTE);

        /*
         * 🛑 Not a fallback. `api.token` and `token.can:project.view` both ran
         * before this controller and both refuse without a token, so this
         * branch is unreachable — and it throws rather than degrading to
         * anonymous, because a silent downgrade would turn a routing mistake
         * into results that are merely *narrower* than they should be. Nobody
         * reports missing results as a security bug, so nobody would find it.
         */
        if (! $token instanceof ApiToken) {
            throw new \LogicException(
                'The search API requires api.token and '.Capability::ProjectView->value.'.',
            );
        }

        return ReaderContext::member('token:'.(string) $token->uuid);
    }

    /**
     * The project's mount on its own canonical host, with that host's snapshot.
     *
     * 🛑 Both or neither, returned together. {@see SearchReach}
     * needs the snapshot the mount came from — a mount from one host beside a
     * snapshot from another would reach projects that do not mount the project
     * being searched — so returning them as a pair makes the mismatch
     * unexpressible rather than merely unlikely.
     *
     * @return array{0: RoutingSnapshot|null, 1: SnapshotMount|null}
     */
    private function locate(Project $project): array
    {
        $location = $this->canonical->for((string) $project->id, (int) $project->routing_epoch);

        if ($location === null) {
            return [null, null];
        }

        $host = parse_url($location->origin, PHP_URL_HOST);

        if (! is_string($host) || $host === '') {
            return [null, null];
        }

        $loaded = $this->snapshots->load($host);

        if (! $loaded->servable) {
            return [null, null];
        }

        /*
         * 🛑 The mount is matched out of the real snapshot rather than
         * synthesised from the canonical location.
         * `CanonicalLocation::mountFor()` builds a stand-in good enough for URL
         * building, but a stand-in has no mount id, no exposure and no version
         * scope — and §8.16.6 reads all three when it authorises. Searching
         * against a fabricated mount would authorise against a mount nobody
         * serves.
         */
        $match = $loaded->matchFor('/'.trim($location->pathPrefix, '/'));

        if ($match === null || $match->mount->project->id !== $project->id) {
            return [null, null];
        }

        return [$loaded, $match->mount];
    }

    /**
     * What the caller asked for, bounded.
     *
     * The same cap and the same reason as the reader's endpoint: the value is
     * echoed back, so without a bound here the response would carry back
     * however many megabytes a client sent.
     */
    private function queryFrom(Request $request): string
    {
        $raw = $request->query(SearchContract::QUERY);

        if (! is_string($raw)) {
            return '';
        }

        return mb_strlen($raw) > QueryParser::MAX_QUERY_LENGTH
            ? mb_substr($raw, 0, QueryParser::MAX_QUERY_LENGTH)
            : $raw;
    }

    /** Clamped by {@see SearchQuery}, so the cap stays one number in one place. */
    private function limitFrom(Request $request): int
    {
        $raw = $request->query(SearchContract::LIMIT);

        return is_numeric($raw) ? (int) $raw : SearchQuery::DEFAULT_LIMIT;
    }

    /**
     * 🛑 The same encoding and the same cache directive as the reader's
     * endpoint, for the same two reasons.
     *
     * `JSON_HEX_TAG` and friends: §17's "a `<script>` query round-trips
     * escaped" is a property of the response bytes, and an API consumer that
     * renders a result in a web page is exactly the consumer who would
     * otherwise be handed the escaping obligation.
     *
     * `private, no-store` from {@see CachePolicy::forSearch()}: the answer
     * depends on the token, so a shared cache holding one would serve one
     * tenant's results to another.
     *
     * @param  array<string, mixed>  $body
     */
    private function respond(array $body): JsonResponse
    {
        return new JsonResponse(
            $body,
            200,
            CachePolicy::forSearch()->headers(),
            options: JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT,
        );
    }
}
