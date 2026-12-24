<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Serving;

use App\Access\AccessSurface;
use App\Access\ReaderGate;
use App\Analytics\AnalyticsContract;
use App\Analytics\AnalyticsEvent;
use App\Analytics\AnalyticsRecorder;
use App\Analytics\AnalyticsRefusal;
use App\Analytics\AnalyticsTarget;
use App\Http\Middleware\RejectNonCanonicalPath;
use App\Readers\ReaderResolver;
use App\Serving\CachePolicy;
use App\Serving\CanonicalPath;
use App\Serving\ManifestReader;
use App\Serving\Resolver;
use App\Serving\RouteKind;
use App\Serving\RoutingSnapshotLoader;
use App\Serving\SnapshotMount;
use App\Serving\SnapshotVersion;
use App\Serving\TransportSecurity;
use App\Versions\PageExistence;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 🛑 §8.17's beacon: `POST /_/analytics`.
 *
 * Two events, one resolution, one authorisation — see {@see AnalyticsContract}
 * for why they share an endpoint, why §8.17.7's broken-link reports and
 * §8.17.5's search queries deliberately arrive elsewhere, and why every
 * outcome is 204.
 *
 * ## 🛑 Why this endpoint authorises at all
 *
 * The obvious reading is that it does not need to: a reader posting a view has
 * already been served the page, so the gate has already said yes once.
 *
 * That reading is wrong, and the reason is that the endpoint takes the path as
 * a **parameter**. A caller who never loaded anything can post
 * `path=/en/private-release-notes/` and watch what comes back. If the response
 * varied — a different status, a different header, a different latency — the
 * endpoint would be an existence oracle for private versions, enumerable one
 * request at a time, and §8.2.2's "404, never 403" would be undone by an
 * analytics feature.
 *
 * So the same {@see ReaderGate} call the document proxy makes, on the same
 * mount, version, language and remainder. 🛑 With {@see AccessSurface::Proxy},
 * not a new surface of its own: the question this endpoint has to ask is
 * literally "may this reader read this document", which is the Proxy question,
 * and inventing a fifth case would grow §12.3's 100% matrix by a column
 * whose every cell is identical to one that already exists.
 *
 * ## 🛑 Why a refusal still returns 204
 *
 * Because the alternative leaks. A reader refused by the gate and a reader on a
 * project with analytics off must be indistinguishable from outside, or the
 * refusal itself answers the question the gate just declined to answer. The
 * decision goes in {@see AnalyticsContract::DECISION_HEADER} for the operator,
 * and §9.3.2's private cache directives go on every response because this one
 * is about a specific reader.
 */
final readonly class AnalyticsBeaconController
{
    /** Longest accepted `path` parameter — as {@see AddonsController}'s. */
    private const int MAX_PATH_BYTES = 2048;

    /**
     * @param  RoutingSnapshotLoader  $snapshots  the host's routing snapshot, the serving path's
     *                                            one database read (§8.9.1)
     * @param  Resolver  $resolver  the one mount matcher (§4.3/7)
     * @param  ManifestReader  $manifests  a version's manifest, and the files it lists
     * @param  ReaderGate  $gate  §8.12.21's gate: load the policy, decide, record
     * @param  ReaderResolver  $readers  the reader a request presents
     * @param  AnalyticsRecorder  $recorder  the one write path for analytics (§8.17)
     * @param  PageExistence  $pages  whether the published build holds the page (RM-620)
     */
    public function __construct(
        private RoutingSnapshotLoader $snapshots,
        private Resolver $resolver,
        private ManifestReader $manifests,
        private ReaderGate $gate,
        private ReaderResolver $readers,
        private AnalyticsRecorder $recorder,
        private PageExistence $pages,
    ) {}

    /**
     * Record a page view, or a reader's feedback on a page, from the reader chrome. Every outcome
     * is 204 (§8.17).
     */
    public function __invoke(Request $request): Response
    {
        /*
         * 🛑 The size cap is first, before the body is decoded and before the
         * host is resolved. §9.3.5 names 404 bursts as a rate-limited abuse
         * class and this endpoint is cheaper to call than a document; a
         * megabyte of JSON refused after a snapshot load is a megabyte of JSON
         * that cost a snapshot load.
         */
        if ((int) $request->header('Content-Length', '0') > AnalyticsContract::MAX_BODY_BYTES) {
            return $this->answer(null, 413);
        }

        /*
         * 🛑 And again on the body actually received, because the check above
         * trusts a header the client chooses to send. A chunked request omits
         * `Content-Length` entirely - `(int) null` is 0, which is under every
         * cap - so the declared-size check alone was a cap any caller could
         * skip by not declaring a size.
         *
         * Still before `input()`, so nothing has been JSON-decoded yet: this
         * reads the raw body, where decoding it would allocate the parsed
         * structure as well. The outer bound on what can reach here at all is
         * the server's own `post_max_size` and the edge's body limit; this is
         * the application saying what IT will accept, which is the number
         * 🛑 §9.3.5's abuse budget is written in terms of.
         */
        if (strlen($request->getContent()) > AnalyticsContract::MAX_BODY_BYTES) {
            return $this->answer(null, 413);
        }

        /*
         * 🛑 Only from the document's own origin (RM-670, §8.17.1). The chrome
         * sends the beacon same-origin; another site could make every visiting
         * reader's browser post one, with no preflight, and record views and
         * feedback in readers' names who consented to nothing. An absent header
         * is refused for the reason AnalyticsContract::FETCH_SITE gives.
         */
        if (trim((string) $request->header(AnalyticsContract::FETCH_SITE)) !== AnalyticsContract::FETCH_SITE_OWN_ORIGIN) {
            return $this->answer(null);
        }

        $raw = $request->input(AnalyticsContract::EVENT);
        $event = is_string($raw) ? AnalyticsEvent::tryFrom($raw) : null;

        if (! $event instanceof AnalyticsEvent) {
            /*
             * See {@see AnalyticsContract::EVENT_VIEW}'s note for why an
             * unknown event is 400 and not a silent 204.
             */
            return $this->answer(null, 400);
        }

        /*
         * 🛑 The path's shape is judged before the host is resolved, as the
         * event's is. Judged after, an unknown host answered 204 and a
         * private project's host 400, so one malformed beacon per guess
         * listed the installation's private project names (RM-807, B21-0).
         */
        $path = $this->pathFrom($request);

        if ($path === null) {
            return $this->answer(null, 400);
        }

        $snapshot = $this->snapshots->load((string) $request->getHost());

        TransportSecurity::remember($request, $snapshot); // §8.10.19, applied on the way out (RM-807, B22-11)

        if (! $snapshot->servable || $snapshot->domainId === null || $snapshot->mounts === []) {
            return $this->answer(null);
        }

        $route = $this->resolver->resolveRoute($snapshot, $path);

        /*
         * 🛑 Only a RESOLVED route is recorded, and an unresolved one
         * returns exactly what a gate refusal returns below: 204, no decision
         * header, nothing written. That identity is the oracle defence, and it
         * was a defect before it was a comment.
         *
         * An earlier draft fell back to the host's own mount table when the
         * path resolved to nothing, so that a 404 could be recorded as a broken
         * link. It was a leftover from a client-side broken-link design that
         * §8.17.7's server-side capture replaced
         * ({@see DocumentController::refuse()}), and its effect was that
         * `/en/no-such/` came back carrying `X-DocUp-Analytics: recorded` while
         * `/en/private/` came back with no header at all — so an anonymous
         * caller could tell a version that exists and is hidden from one that
         * does not exist, by reading a header added for the operator's
         * convenience. `BeaconTest`'s oracle test compares the two responses
         * in full and fails if they ever diverge again.
         *
         * Nothing is lost by refusing the unresolved case: the chrome runtime
         * only runs on a document that rendered, so a beacon naming a path that
         * resolves to no version is a stale URL or a forged request, and
         * neither is a page view.
         */
        if (
            $route->kind !== RouteKind::Resolved
            || ! $route->mount instanceof SnapshotMount
            || ! $route->version instanceof SnapshotVersion
        ) {
            return $this->answer(null);
        }

        $mount = $route->mount;

        $reader = $this->readers->establish(
            $request,
            $snapshot->domainId,
            $mount->project,
            AccessSurface::Proxy,
        );

        /*
         * 🛑 §8.15.2's "authorised identically to the HTML", applied here
         * for the oracle reason in the class note. The same gate, the same
         * **five** inputs, the same surface — the fifth being §8.7.7's
         * ceiling, which this fix added and whose absence is noted on it.
         */
        $decision = $this->gate->authorise(
            mount: $mount,
            version: $route->version,
            language: $route->language,
            path: $route->remainder,
            surface: AccessSurface::Proxy,
            /*
             * 🛑 §8.7.7's ceiling, which is the fifth input and the one that
             * only exists once a mount has matched.
             *
             * The comment above says "the same four inputs". It was four, and
             * that was the defect: a reader refused the **page** of a
             * `restricted` component could still post a page view for it and
             * read `X-DocUp-Analytics: recorded` back — an oracle of exactly
             * the kind the class note is about, and a write into the
             * operator's analytics on behalf of somebody who never saw the
             * page. {@see ManifestReader::ceilingForPath()} does the matching,
             * and answers null where no component owns the path, which leaves
             * this endpoint's behaviour on a 404 path unchanged.
             */
            componentCeiling: $this->manifests->ceilingForPath(
                $route->version->publishedManifestId,
                $route->remainder,
            ),
            reader: $reader->context,
        );

        if (! $decision->allowed) {
            return $this->answer(null);
        }

        /*
         * 🛑 Only for a page the published build holds (RM-620, §9.3.5). The
         * resolver knows nothing of the build's files, so every invented path
         * under a real version became its own row, for as long as a script
         * kept posting. The answer is the same bare 204 as any other refusal.
         */
        if (! $this->pages->inManifest($route->version->publishedManifestId, PageExistence::manifestPathFor($route->remainder))) {
            return $this->answer(null);
        }

        $target = AnalyticsTarget::fromSnapshot($mount->project);

        /*
         * 🛑 Exhaustive over {@see AnalyticsEvent} with no `default` arm, on
         * purpose: a third event added to that enum becomes a static-analysis
         * error here rather than being silently recorded as whichever arm the
         * default happened to be. The enum's own docblock records that an
         * earlier draft had the default and what it would have cost.
         */
        $refusal = match ($event) {
            AnalyticsEvent::View => $this->recorder->pageView(
                $request,
                $target,
                $snapshot->domainId,
                $path,
            ),

            AnalyticsEvent::Feedback => $this->recorder->feedback(
                $request,
                $target,
                $path,
                $request->boolean(AnalyticsContract::HELPFUL),
            ),
        };

        return $this->answer($refusal);
    }

    /**
     * 204 — or the one status that is not about a reader at all.
     *
     * 🛑 400 and 413 are the two exceptions to "always 204", and neither leaks:
     * both are decided before anything is resolved, so they say something about
     * the **request's shape** and nothing about any project, version or reader.
     */
    private function answer(?AnalyticsRefusal $refusal, int $status = 204): Response
    {
        $headers = [
            'X-Content-Type-Options' => 'nosniff',
            /*
             * 🛑 §9.3.2: private, on both axes, with no cache tag. This
             * response is about one reader on one path and there is no
             * circumstance in which an intermediary may keep it.
             */
            ...CachePolicy::forAbsence(projectIsPublic: false, versionIsPublic: false)->headers(),
        ];

        if ($refusal instanceof AnalyticsRefusal) {
            $headers[AnalyticsContract::DECISION_HEADER] = $refusal->value;
        }

        return response('', $status, $headers);
    }

    /**
     * The `path` parameter, canonicalised.
     *
     * 🛑 §8.9.6's canonical form applied to reader input rather than assumed,
     * for the reason {@see AddonsController::pathFrom()} gives: the
     * {@see RejectNonCanonicalPath} middleware ran against
     * `/_/analytics` and not against this parameter, so the check happens here
     * or the parameter is a hole beside a locked door.
     *
     * 🛑 Null for an absent parameter here, where the addons payload defaults
     * to `/`. A page view of "whichever page is at the root" is not a page view
     * of a known page, and silently attributing an unlabelled beacon to the
     * root would put traffic on a path nobody visited.
     */
    private function pathFrom(Request $request): ?string
    {
        $raw = $request->input(AnalyticsContract::PATH_PARAMETER);

        if (! is_string($raw) || $raw === '' || strlen($raw) > self::MAX_PATH_BYTES) {
            return null;
        }

        /*
         * Only the path component, so a runtime that sent `location.href`
         * instead of `location.pathname` does not have its query string read as
         * path segments.
         */
        $path = parse_url($raw, PHP_URL_PATH);

        if (! is_string($path) || $path === '' || ! str_starts_with($path, '/')) {
            return null;
        }

        return CanonicalPath::isCanonical($path) ? $path : null;
    }
}
