<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Serving;

use App\Access\AccessSurface;
use App\Access\ComponentCeiling;
use App\Access\DecisionLog;
use App\Access\ReaderContext;
use App\Access\ReaderGate;
use App\Addons\AddonsContext;
use App\Addons\AddonsPayload;
use App\Artifacts\ArtifactIngestor;
use App\Auth\OrganisationContext;
use App\Auth\Providers\DegradedResponse;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Readers\ReaderResolver;
use App\Seo\GeneratedArtifacts;
use App\Serving\CachePolicy;
use App\Serving\CanonicalLocation;
use App\Serving\CanonicalLocations;
use App\Serving\CanonicalPath;
use App\Serving\ManifestReader;
use App\Serving\PublicExistence;
use App\Serving\RejectionReason;
use App\Serving\Resolver;
use App\Serving\RouteKind;
use App\Serving\RouteOutcome;
use App\Serving\RoutingSnapshotLoader;
use App\Serving\SnapshotMount;
use App\Serving\SnapshotVersion;
use App\Serving\TranslationNotice;
use App\Serving\Translations;
use App\Serving\TransportSecurity;
use App\Versions\PageExistence;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 🛑 §8.15.2's `GET /_/addons`.
 *
 * > "All request-scoped data MUST come from `GET /_/addons`, resolved from the
 * > **request's** host and path, authorised identically to the HTML, with
 * > `Vary: Cookie`."
 *
 * Three obligations, and each one is a defect if it is missed.
 *
 * ## 1. Resolved from the request's host and path
 *
 * The host is the request's own. The **path** cannot be: this endpoint's URI is
 * `/_/addons`, and what the runtime needs described is the document it was
 * loaded by. So the document's path arrives as a `path` query parameter — and
 * 🛑 it is treated as reader input from the first line, because it decides which
 * version's data is returned.
 *
 * It is canonicalised through {@see CanonicalPath} and resolved through the one
 * {@see Resolver}, exactly as {@see DocumentController} resolves a document.
 * §8.9.4's rule holds throughout: the project comes from the host and the path
 * and from nothing else, and no request header selects anything.
 *
 * 🛑 A parameter that decides an authorisation subject must be unambiguous.
 * The value arrives in an ordinary browser query string, and the
 * path is re-canonicalised rather than trusted, because a reader who
 * could get `..` past this would be naming a version the resolver never agreed
 * to.
 *
 * ## 2. Authorised identically to the HTML
 *
 * The same {@see ReaderGate} call the document proxy makes, on the same mount,
 * version, language and remainder, with {@see AccessSurface::Addons}. A refusal
 * carries §8.12.23's status for the project rather than a 403 — §8.2.2's "404,
 * never 403" holds here because the existence of a private version is part of
 * what is being protected.
 *
 * 🛑 **And the flyout is filtered version by version**, because §8.12.9 makes
 * the flyout one of the surfaces that must be "generated from the **authorised**
 * view": a reader who may read `v1` and not `v2` must not learn that `v2`
 * exists. That is one gate call per listed version, which is the cost of the
 * guarantee and is why {@see AddonsContext} is assembled once.
 *
 * ## 3. `Vary: Cookie`
 *
 * Because the answer depends on the reader's grant. Applied through
 * {@see CachePolicy::forAddons()}, which is the only place in the product that
 * decides a cache directive (§9.3.2).
 */
final readonly class AddonsController
{
    /**
     * The longest document path this endpoint will consider.
     *
     * §7.3 paths are already bounded by the ingestor's own 900-byte limit
     * ({@see ArtifactIngestor}); a generous multiple of that is
     * still far below anything that costs time. The cap exists so that a
     * megabyte query string is refused **before** any resolution rather than
     * after — §9.3.5 names 404 bursts as an abuse class, and this endpoint is
     * cheaper to call than a document.
     */
    private const int MAX_PATH_BYTES = 2048;

    /**
     * @param  RoutingSnapshotLoader  $snapshots  the host's routing snapshot, the serving path's
     *                                            one database read (§8.9.1)
     * @param  Resolver  $resolver  the one mount matcher (§4.3/7)
     * @param  ManifestReader  $manifests  a version's manifest, and the files it lists
     * @param  ReaderGate  $gate  §8.12.21's gate: load the policy, decide, record
     * @param  ReaderResolver  $readers  the reader a request presents
     * @param  AddonsPayload  $payload  the addons payload, assembled (§8.15.2)
     * @param  PageExistence  $pages  whether a page exists in another version (§8.6.11)
     * @param  Translations  $translations  where a page exists across its translation group
     *                                      (§8.6.12)
     * @param  CanonicalLocations  $canonical  a project's canonical mount (§8.10.3)
     * @param  OrganisationContext  $organisations  scopes each read to one organisation
     */
    public function __construct(
        private RoutingSnapshotLoader $snapshots,
        private Resolver $resolver,
        private ManifestReader $manifests,
        private ReaderGate $gate,
        private ReaderResolver $readers,
        private AddonsPayload $payload,
        private PageExistence $pages,
        private Translations $translations,
        private CanonicalLocations $canonical,
        private OrganisationContext $organisations,
    ) {}

    /**
     * The request-scoped data the reader chrome shows, for the request's own host and path
     * (§8.15.2).
     */
    public function __invoke(Request $request): Response
    {
        /*
         * 🛑 The path's shape is judged before the host is resolved, as the
         * search endpoint does. Judged after, an unknown host answered 404
         * and a private project's host 400, so one malformed path per guess
         * listed the installation's private project names (RM-807, B21-0).
         */
        $path = $this->pathFrom($request);

        if ($path === null) {
            return $this->refuse(400, 'addons.path_not_canonical');
        }

        $snapshot = $this->snapshots->load((string) $request->getHost());

        TransportSecurity::remember($request, $snapshot); // §8.10.19, applied on the way out (RM-807, B22-11)

        if (! $snapshot->servable || $snapshot->domainId === null || $snapshot->mounts === []) {
            return $this->refuse(404);
        }

        $route = $this->resolver->resolveRoute($snapshot, $path);

        /*
         * The mount from the resolution where there was one, and from the
         * host's own mount table where the path resolved to nothing — a reader
         * on a 404 page still gets chrome, and chrome still needs the project's
         * theme.
         */
        $mount = $route->mount ?? $snapshot->matchFor($path)?->mount;

        if (! $mount instanceof SnapshotMount) {
            return $this->refuse(404);
        }

        /*
         * 🛑 `withoutGlobalScopes`, like every other serving-path read of a
         * project row. §8.2.1's tenant scope comes *from* the hostname here
         * (see {@see RoutingSnapshotLoader}), so a scoped query would have no
         * tenant to scope to and would return nothing.
         */
        $project = Project::withoutGlobalScopes()->whereKey($mount->project->id)->first();

        if (! $project instanceof Project) {
            return $this->refuse(404);
        }

        $reader = $this->readers->establish(
            $request,
            $snapshot->domainId,
            $mount->project,
            AccessSurface::Addons,
        );

        /*
         * 🛑 §8.12.19 on the chrome payload too (RM-483): it lists versions
         * and an announcement, and with a sign-in method degraded it answered
         * as the public, the fallback §8.12.19 forbids.
         */
        if ($reader->isDegraded()) {
            return DegradedResponse::for((string) $reader->degradedBinding);
        }

        $version = $route->kind === RouteKind::Resolved ? $route->version : null;

        /*
         * 🛑 Null until a decision is actually made, and the header is omitted
         * rather than filled with a placeholder. `X-DocUp-Decision` carries an
         * `AccessDecision`'s own vocabulary everywhere else it appears
         * ({@see ReaderGate::headers()}),
         * and a made-up value on a path that reached no decision would be a
         * string an operator's alerting could match and nothing could explain.
         */
        $decisionHeader = null;

        if ($version instanceof SnapshotVersion) {
            /*
             * 🛑 §8.15.2's "authorised identically to the HTML": the same gate,
             * the same **five** inputs, on the same surface the payload is for.
             *
             * It said four until this fix, and the missing one was §8.7.7's
             * ceiling — the input that only exists once a mount has matched.
             * "Identically to the HTML" is a claim this file makes about
             * itself, so a payload that carried the nav, the flyout and the
             * canonical locations of a page the document path refuses made the
             * claim false. {@see ManifestReader::ceilingForPath()} is how it
             * is kept, and it answers null where no component owns the path —
             * so the branded-404 payload of a project with nothing published
             * is unaffected.
             *
             * 🛑 **This decides the page being read, and only that page.**
             * {@see self::authorisedVersions()} and
             * {@see self::mayDescribeProject()} ask "may this reader be told
             * this version exists", at the version root and with the root's
             * ceiling. The pages the payload *names* — this page in the other
             * versions, and every entry of the navigation tree — are decided
             * one by one at their own paths, by {@see self::readablePages()}
             * and `AddonsPayload::navigation()` (§8.12.9, C-02).
             */
            $decision = $this->gate->authorise(
                mount: $mount,
                version: $version,
                language: $route->language,
                path: $route->remainder,
                surface: AccessSurface::Addons,
                componentCeiling: $this->manifests->ceilingForPath(
                    $version->publishedManifestId,
                    $route->remainder,
                ),
                reader: $reader->context,
            );

            if ($decision->allowed) {
                $decisionHeader = $decision->header();
            } elseif ($decision->status !== 404 || PublicExistence::of($mount, $version)) {
                // §8.12.23's status, from the decision: never `deny_status`
                // read off the row, which ignores who is asking (RM-240).
                return $this->refuse($decision->status, 'addons.denied');
            } else {
                /*
                 * 🛑 RM-240: S2-08's rule, on the payload's door. A refused
                 * version whose existence is private answers as a version
                 * that does not exist — the request goes on unresolved, and
                 * gets what an unknown slug gets: the project's payload for a
                 * reader who may see the project, the unknown host's 404 for
                 * one who may not. Refusing it `addons.denied` enumerated a
                 * public project's private versions, 404 against the unknown
                 * slug's 200.
                 *
                 * The route is replaced as well as the version, because the
                 * flyout and the notifications read the route's remainder,
                 * and a concealed request must build nothing an unknown slug
                 * would not. The reason is not lost: the gate logged it.
                 */
                $version = null;
                $route = RouteOutcome::rejected('version.no_match', RejectionReason::VersionNotFound);
            }
        }

        if (! $version instanceof SnapshotVersion) {
            $refusal = $this->refusalToDescribe($mount, $reader->context);

            if ($refusal instanceof Response) {
                return $refusal;
            }
        }

        // One write for every version decided (RM-302).
        $rows = DecisionLog::together(fn (): array => $this->authorisedVersions($mount, $reader->context));
        $remainder = $version instanceof SnapshotVersion ? $route->remainder : '';
        $pageExists = $this->readablePages(
            $mount,
            $version,
            $rows,
            $remainder,
            $this->pageExistence($rows, $remainder),
            $reader->context,
        );

        $context = new AddonsContext(
            project: $project,
            mount: $mount,
            version: $version,
            route: $route,
            hostKind: $snapshot->kind,
            rows: $rows,
            pageExists: $pageExists,
            notice: $this->noticeFor($mount, $version, $remainder, $pageExists, $reader->context),
            origin: $request->getSchemeAndHttpHost(),
            reader: $reader->context,
            defaultReadable: $this->defaultReadable($mount, $rows, $reader->context),
        );

        /*
         * 🛑 The tenant is DECLARED before the payload is assembled, and the
         * reason is in App\Branding\Themes::forMount(): it reads `DomainMount`
         * through the model so §8.2.1's global scope applies, "so that a mount
         * from another tenant must not contribute a layer". Nothing had
         * resolved a theme on a documentation request before this endpoint, so
         * the serving path had never needed a context — and the symptom of its
         * absence was a 500 on every payload, found by the scope doing exactly
         * what it exists for.
         *
         * Scoped to the organisation the host resolved to, never spanning all
         * of them: the narrower posture is available here because the snapshot
         * already decided the tenant, and §8.9.4 forbids re-deriving it from
         * anything else.
         */
        $body = $this->organisations->withinOrganisation(
            (string) $mount->project->organisationId,
            fn (): array => $this->payload->for($context),
        );

        return new JsonResponse(
            $body,
            200,
            [
                /*
                 * 🛑 §9.3.2 through {@see CachePolicy}, the one place in the
                 * product that decides cacheability — the architecture test
                 * looks there and nowhere else. `forAddons()` is
                 * `private, no-store` with `Vary: Cookie`, which is §8.15.2's
                 * requirement and §7.3's rule for this namespace together.
                 */
                ...CachePolicy::forAddons()->headers(),
                'X-Content-Type-Options' => 'nosniff',
                DocumentController::NOTICE_HEADER => 'addons.payload',
                ...($decisionHeader === null ? [] : [ReaderGate::DECISION_HEADER => $decisionHeader]),
            ],
        );
    }

    /**
     * The document path, canonicalised, or null when it is not one.
     *
     * 🛑 An absent parameter is a **valid** request and means the host root —
     * §8.9.7's empty path. A runtime loaded on a version-root document sends
     * `/`, and an `api_only` consumer asking for nothing in particular gets the
     * same answer.
     */
    private function pathFrom(Request $request): ?string
    {
        $raw = $request->query('path');

        if ($raw === null) {
            return '/';
        }

        if (! is_string($raw) || $raw === '') {
            return '/';
        }

        if (strlen($raw) > self::MAX_PATH_BYTES) {
            return null;
        }

        /*
         * Only the path component. A runtime that sent the whole URL — because
         * `location.pathname` became `location.href` in somebody's edit — must
         * not have its query string read as path segments.
         */
        $path = parse_url($raw, PHP_URL_PATH);

        if (! is_string($path) || $path === '' || ! str_starts_with($path, '/')) {
            return null;
        }

        /*
         * 🛑 §8.9.6's canonical form, applied to reader input rather than
         * assumed. {@see \App\Http\Middleware\RejectNonCanonicalPath} ran
         * against `/_/addons` and not against this parameter, so the check
         * happens here or the parameter is a hole beside a locked door.
         */
        return CanonicalPath::isCanonical($path) ? $path : null;
    }

    /**
     * Every listed version this reader may be told about, keyed by hex id.
     *
     * 🛑 §8.12.9's "flyout … filtered", one gate call per version. The cheap
     * alternative — filtering on the `visibility` column — is wrong for the
     * reason {@see GeneratedArtifacts} records: §8.2.10 makes the
     * project's visibility dominate the version's, and a `mount_exposure`
     * override narrows per domain, so a column check would advertise a public
     * version of a `members` project.
     *
     * @return array<string, ProjectVersion>
     */
    private function authorisedVersions(SnapshotMount $mount, ReaderContext $reader): array
    {
        /** @var list<ProjectVersion> $candidates */
        $candidates = ProjectVersion::withoutGlobalScopes()
            ->where('project_id', $mount->project->id)
            ->where('active', true)
            ->where('listed', true)
            ->where('published', true)
            ->whereNotNull('published_manifest_id')
            ->get()
            ->all();

        $this->manifests->prepare(array_map(static fn (ProjectVersion $row): ?string => $row->published_manifest_id, $candidates));

        $rows = [];

        foreach ($candidates as $row) {
            $version = $this->snapshotVersionFor($mount, $row);

            if (! $version instanceof SnapshotVersion) {
                continue;
            }

            $decision = $this->gate->authorise(
                mount: $mount,
                version: $version,
                language: $version->language,
                /*
                 * The version root rather than the page being read. The question
                 * is "may this reader be told this version exists"; whether they
                 * may be sent to this page in it is a second question, asked by
                 * readablePages() at the page's own path (§8.12.9, C-02).
                 */
                path: '',
                surface: AccessSurface::Addons,
                /*
                 * 🛑 The version root's component, because the root is the
                 * path being asked about (B-02). Until then this
                 * call passed no ceiling, so a version whose primary component
                 * is `restricted` was listed to readers it refuses page by page.
                 */
                componentCeiling: $this->manifests->ceilingForPath($version->publishedManifestId, ''),
                reader: $reader,
            );

            if ($decision->allowed) {
                $rows[bin2hex($row->id)] = $row;
            }
        }

        return $rows;
    }

    /**
     * §8.6.11's answer for every version in the list.
     *
     * @param  array<string, ProjectVersion>  $rows
     * @return array<string, bool>
     */
    private function pageExistence(array $rows, string $remainder): array
    {
        if ($remainder === '') {
            /*
             * The version root, which every published version has by definition
             * — that is what a non-null `published_manifest_id` means. So no
             * manifest is read at all. §9.2's budget is the reason: a reader
             * landing on a version root is the common case, and the common case
             * must not cost one manifest read per version in the flyout.
             */
            return array_map(static fn (ProjectVersion $row): bool => true, $rows);
        }

        /*
         * 🛑 §8.9.7's mapping, not the raw remainder. Asking the manifest for
         * `html/guide/` finds nothing in a tree that holds
         * `html/guide/index.html` — see PageExistence::manifestPathFor().
         */
        return $this->pages->across(array_values($rows), PageExistence::manifestPathFor($remainder));
    }

    /**
     * 🛑 §8.12.9: a version's copy of this page is offered only to a reader
     * who may read it there (C-02).
     *
     * The flyout, and the banner that points at the default version, link
     * "this page, in that version" wherever {@see self::pageExistence()}
     * found it. Each version in the list was decided at its root, and a rule
     * scoped to a version and a path — `/internal` in `v2` only — never
     * matches a root. So a reader allowed this page in `v1` was handed its URL
     * in `v2`, which told them the page is there and closed to them. Each
     * other version's copy is now decided at the remainder, the way the
     * request for its URL will be, and a copy this reader may not read is
     * reported absent: the link falls back to that version's root, exactly as
     * it does for a page the version does not have.
     *
     * The version being read is left as it is. Its request was allowed a
     * moment ago, and a second answer about it could only disagree with the
     * first — and turn the page into a missing one for §8.6.13's notice.
     *
     * @param  array<string, ProjectVersion>  $rows
     * @param  array<string, bool>  $pageExists  {@see self::pageExistence()}'s answer
     * @return array<string, bool> the same answer, with refused copies false
     */
    private function readablePages(
        SnapshotMount $mount,
        ?SnapshotVersion $current,
        array $rows,
        string $remainder,
        array $pageExists,
        ReaderContext $reader,
    ): array {
        if ($remainder === '') {
            // Version roots, which authorisedVersions() has already decided.
            return $pageExists;
        }

        foreach ($rows as $key => $row) {
            if (! ($pageExists[$key] ?? false) || $current?->id === $row->id) {
                continue;
            }

            $version = $this->snapshotVersionFor($mount, $row);

            if (! $version instanceof SnapshotVersion) {
                $pageExists[$key] = false;

                continue;
            }

            $manifestId = $version->publishedManifestId;

            $pageExists[$key] = $this->gate->mayReadEach(
                mount: $mount,
                version: $version,
                language: $version->language,
                paths: [ReaderGate::linkTo($remainder)],
                surface: AccessSurface::Addons,
                componentCeiling: fn (string $path): ComponentCeiling => $this->manifests->ceilingForPath($manifestId, $path),
                reader: $reader,
            )[ReaderGate::linkTo($remainder)] ?? false;
        }

        return $pageExists;
    }

    /**
     * §8.6.13's notice, built from the same collaborators the document uses.
     *
     * 🛑 **{@see Translations} and {@see CanonicalLocations}, not a second
     * reading of the manifest.** {@see DocumentController} builds this notice
     * for the response header from these two classes; building it here from the
     * same two is what lets
     * `PayloadContractTest::test_the_translation_notice_matches_the_document_header()`
     * assert that the payload and the header say the same thing about the same
     * path. A banner that disagreed with the header would be two answers to
     * "what happened", and
     * §8.6.13's whole subject is a reader being told the truth about a missing
     * translation.
     *
     * 🛑 **One case, not two.** The payload also used to announce a language
     * the project does not publish, listing every servable version's language
     * — private ones included — before any reader was authorised. S2-08 took
     * that banner off the document path, where the case is an unknown slug,
     * and RM-240 takes it off here: the two must not disagree, and the payload
     * must not answer what the document conceals.
     *
     * 🛑 And it offers only the translations this reader may open (RM-242),
     * decided by {@see self::siblingsReadableBy()}.
     *
     * @param  array<string, bool>  $pageExists
     */
    private function noticeFor(
        SnapshotMount $mount,
        ?SnapshotVersion $version,
        string $remainder,
        array $pageExists,
        ReaderContext $reader,
    ): ?TranslationNotice {
        /*
         * The language exists, the version resolved, and the page is not in it.
         * `$pageExists` holds the manifest's answer for every version in the
         * flyout including this one, so the miss costs nothing extra.
         */
        if ($version === null || $remainder === '' || ($pageExists[bin2hex($version->id)] ?? true)) {
            return null;
        }

        $location = $this->canonical->for($mount->project->id, $mount->project->routingEpoch);

        if (! $location instanceof CanonicalLocation) {
            return null;
        }

        $elsewhere = [];

        foreach ($this->translations->pagesFor(
            $mount->project,
            $version,
            $remainder,
            $location,
            $this->siblingsReadableBy($mount, $reader),
        ) as $page) {
            if ($page['language'] === $version->language) {
                /*
                 * The page exists in the language being served and the manifest
                 * lookup missed — a disagreement between two readings of one
                 * manifest rather than a translation gap. Reported as nothing,
                 * which is what {@see DocumentController} does with it too:
                 * inventing a translation banner would hide the disagreement.
                 */
                return null;
            }

            $elsewhere[] = ['language' => $page['language'], 'href' => $location->origin.$page['path']];
        }

        return $elsewhere === []
            ? null
            : new TranslationNotice(TranslationNotice::PAGE_UNTRANSLATED, $version->language, $elsewhere);
    }

    /**
     * Whether this reader may be told anything about the project at all,
     * answered as the refusal to send when they may not; null when they may.
     *
     * Used only where the path resolved to no version. The project's default
     * version stands in: a reader allowed to read the version the project points
     * new readers at (§8.6.14) is one allowed to know the project exists.
     *
     * 🛑 **A refusal is told apart from an unknown host only where the
     * project's existence is public (RM-240).** A refused project that is
     * private, or reached only through a private default version, answers
     * exactly as a host with no project. Any other refusal carries the
     * decision's own status — never `deny_status` read off the row, which
     * ignores who asks: §8.12.23 gives a 403 to a reader who has signed in,
     * and a project set to 403 answered an anonymous caller 403, which said
     * the name exists.
     */
    private function refusalToDescribe(SnapshotMount $mount, ReaderContext $reader): ?Response
    {
        $default = $mount->defaultVersion();

        if (! $default instanceof SnapshotVersion) {
            /*
             * No servable default version, so nothing to decide against. The
             * payload then carries only the installation theme and an empty
             * flyout, which is what a reader of a branded 404 on a project
             * with nothing published should see — when the project is public.
             *
             * 🛑 A private one answers as an unknown host, as its document
             * path does (`version.no_default`, S2-08). The body would leak
             * nothing; the 200 where an unknown host gets a 404 is the name.
             */
            return $mount->project->visibility === 'public' ? null : $this->refuse(404);
        }

        $decision = $this->gate->authorise(
            mount: $mount,
            version: $default,
            language: $default->language,
            path: '',
            surface: AccessSurface::Addons,
            // The version root's component, for the reason given above.
            componentCeiling: $this->manifests->ceilingForPath($default->publishedManifestId, ''),
            reader: $reader,
        );

        if ($decision->allowed) {
            return null;
        }

        return $decision->status === 404 && ! PublicExistence::of($mount, $default)
            ? $this->refuse(404)
            : $this->refuse($decision->status, 'addons.denied');
    }

    /**
     * 🛑 Which of this page's translations the notice may offer (RM-242).
     *
     * Each is decided as {@see self::readablePages()} decides another
     * version's copy of the page: by the gate, at the remainder, with that
     * version's component ceiling. The payload is private to its reader
     * ({@see CachePolicy::forAddons()}), so the reader is the one asked.
     *
     * @return \Closure(SnapshotVersion, string): bool
     */
    private function siblingsReadableBy(SnapshotMount $mount, ReaderContext $reader): \Closure
    {
        return fn (SnapshotVersion $sibling, string $within): bool => $this->gate->mayReadEach(
            mount: $mount,
            version: $sibling,
            language: $sibling->language,
            paths: [ReaderGate::linkTo($within)],
            surface: AccessSurface::Addons,
            componentCeiling: fn (string $path): ComponentCeiling => $this->manifests->ceilingForPath(
                $sibling->publishedManifestId,
                $path,
            ),
            reader: $reader,
        )[ReaderGate::linkTo($within)] ?? false;
    }

    /** The snapshot's view of a row, when the mount exposes it. */
    /**
     * Whether this reader may be told the mount's default version exists
     * (RM-655, §8.12.9): one of the versions the flyout lists, or, for an
     * unlisted default, the same gate question asked about it alone.
     *
     * @param  array<string, ProjectVersion>  $rows  the versions already decided
     */
    private function defaultReadable(SnapshotMount $mount, array $rows, ReaderContext $reader): bool
    {
        $default = $mount->defaultVersion();

        if (! $default instanceof SnapshotVersion || ! $mount->exposes($default->slug)) {
            return false;
        }

        if (isset($rows[bin2hex($default->id)])) {
            return true;
        }

        return $this->gate->authorise(
            mount: $mount,
            version: $default,
            language: $default->language,
            path: '',
            surface: AccessSurface::Addons,
            componentCeiling: $this->manifests->ceilingForPath($default->publishedManifestId, ''),
            reader: $reader,
        )->allowed;
    }

    private function snapshotVersionFor(SnapshotMount $mount, ProjectVersion $row): ?SnapshotVersion
    {
        foreach ($mount->project->versions as $version) {
            if ($version->id === $row->id && $mount->exposes($version->slug)) {
                return $version;
            }
        }

        return null;
    }

    /**
     * A refusal, with no body and no cache entry.
     *
     * 🛑 No body, because there is nothing a refused reader may be told. The
     * status is the project's §8.12.23 preference where one applies and 404
     * otherwise, and {@see DocumentController::NOTICE_HEADER} names the rule
     * that refused — which is what an operator debugging a missing flyout needs
     * and is observable from outside without disclosing anything.
     */
    private function refuse(int $status, string $notice = 'addons.not_found'): Response
    {
        return new Response('', $status, [
            ...CachePolicy::forAddons()->headers(),
            'X-Content-Type-Options' => 'nosniff',
            DocumentController::NOTICE_HEADER => $notice,
        ]);
    }
}
