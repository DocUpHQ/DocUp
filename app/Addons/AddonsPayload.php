<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Addons;

use App\Access\AccessSurface;
use App\Access\ComponentCeiling;
use App\Access\ReaderGate;
use App\Analytics\AnalyticsContract;
use App\Analytics\AnalyticsGate;
use App\Artifacts\ChromeInjector;
use App\Artifacts\InjectionCoverage;
use App\Artifacts\OpenApiRenderers;
use App\Branding\ApiOnlyChrome;
use App\Branding\DeliveredTheme;
use App\Branding\ThemeDelivery;
use App\Branding\ThemeTarget;
use App\Collections\CollectionIndex;
use App\Collections\CollectionMember;
use App\Models\Build;
use App\Projects\ApiReferenceSettings;
use App\Search\SearchContract;
use App\Search\SearchGenerations;
use App\Search\SearchState;
use App\Serving\ApiReferencePages;
use App\Serving\CanonicalLocations;
use App\Serving\ManifestReader;
use App\Serving\OfflineFormat;
use App\Serving\Resolver;
use App\Serving\SnapshotVersion;
use App\Serving\VersionUrl;
use App\Support\Uuid;

/**
 * 🛑 §8.15.2's payload, assembled.
 *
 * > "All request-scoped data MUST come from `GET /_/addons`, resolved from the
 * > **request's** host and path, authorised identically to the HTML, with
 * > `Vary: Cookie`: branding tokens, version list and sort, flyout
 * > configuration, notifications, search configuration, merged navigation,
 * > cross-reference map, canonical URL and analytics opt-in."
 *
 * Nine named fields plus §8.15.11's offline formats. Each is a key here, and
 * `PayloadContractTest::test_the_payload_carries_every_field_the_requirement_names()`
 * asserts the set — so a field removed by a refactor fails a test rather than
 * silently leaving a feature with no data.
 *
 * ## 🛑 Why the theme payload is nested rather than merged
 *
 * `theme` is {@see DeliveredTheme::toPayload()} verbatim, which
 * **is** §8.14.14's `api_only` contract and carries its own `contract` version.
 * Merging its keys into this envelope would make the reference example
 * (`resources/themes/api-only-reference.json`) a fragment of a larger document
 * rather than a document, and would tie the two version numbers together —
 * which {@see AddonsContract} explains is exactly what must not happen, because
 * a new banner and a new branding token are changes for different consumers.
 */
final readonly class AddonsPayload
{
    /**
     * The keys a navigation node may carry a link under.
     *
     * `href` is what §8.7.6's spliced tree carries; `url` is what a
     * hand-written or imported tree may use instead, and what
     * `GeneratedArtifacts` already reads. 🛑 Both are decided: a key left out
     * here is a link a consumer may follow that nothing has judged.
     */
    private const array LINK_KEYS = ['href', 'url'];

    /** The keys a navigation node may carry its children under, for the same reason. */
    private const array CHILD_KEYS = ['children', 'items'];

    /**
     * @param  Flyout  $flyout  the version flyout (§8.15)
     * @param  Notifications  $notifications  the banners a request should show (§8.15.6)
     * @param  CrossReferenceMap  $crossReferences  the version's cross-reference map (§8.7.17)
     * @param  ManifestReader  $manifests  a version's manifest, and the files it lists
     * @param  CanonicalLocations  $canonical  a project's canonical mount (§8.10.3)
     * @param  PublishedBuild  $published  which build a version actually publishes
     * @param  ReaderGate  $gate  §8.12.21's gate: load the policy, decide, record
     * @param  CollectionIndex  $collections  §8.2.5's collection, as an anonymous reader sees it
     */
    public function __construct(
        private Flyout $flyout,
        private Notifications $notifications,
        private CrossReferenceMap $crossReferences,
        private ManifestReader $manifests,
        private CanonicalLocations $canonical,
        private PublishedBuild $published,
        private ReaderGate $gate,
        private CollectionIndex $collections,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function for(AddonsContext $context): array
    {
        $project = $context->project;
        $version = $context->version;
        $manifestId = $version?->publishedManifestId;

        /*
         * 🛑 All four of §8.14.1's rungs, because the request resolved all four.
         *
         * This is what makes §17's exit criterion "changing a branding token
         * changes the rendered chrome with the **same build id**" true. Nothing
         * about the theme comes from the artifact: §8.15.1 permits only the
         * build id in the injected markup, so the artifact cannot carry a
         * stylesheet reference and a token edit has nothing to invalidate.
         *
         * The mount and version rungs matter here and nowhere else in the
         * product so far — a domain-mount override is §8.14.1's deepest rung and
         * the version overlay is what carries `banner.text` (§8.14.1 confines it
         * to three tokens). A payload resolved for the project alone would make
         * both unreachable for a reader, which is the only consumer they have.
         */
        $delivered = ThemeDelivery::make(
            organisationId: $project->organisation_id,
            projectId: $project->id,
        )->deliver(new ThemeTarget(
            organisationId: $project->organisation_id,
            projectId: $project->id,
            mountId: $context->mount->id === '' ? null : $context->mount->id,
            versionId: $version?->id,
        ));

        return [
            'contract' => AddonsContract::VERSION,

            /*
             * 🛑 §8.15.7's mode, as **applied**. The project's own column is
             * what it asked for; a build whose artifact could not be injected
             * serves `api_only` whatever the project chose (§8.15.4), and the
             * runtime has to know which — it is loaded by the injected script,
             * so on an `api_only` build it is not running at all, and on an
             * `off` project it must take no action even though the historical
             * artifact still carries the tags.
             */
            'chrome_mode' => $this->appliedChromeMode($context),

            /*
             * The build id, echoed so the runtime can assert that the payload
             * describes the document it was loaded by. A mismatch means the
             * reader is looking at a cached page from before a publish, which
             * is a thing the runtime should be able to notice rather than
             * render stale chrome over.
             */
            // RM-658: the build serving this path, which on a composed version may not be the primary's.
            'build' => $this->published->idAt($manifestId, $context->route->remainder),
            'injector_version' => ChromeInjector::VERSION,

            'project' => [
                'slug' => (string) $project->slug,
                'name' => (string) $project->name,
            ],

            'version' => $version === null ? null : [
                'slug' => $version->slug,
                'language' => $version->language,
                'kind' => (string) ($context->versionRow()->kind ?? 'channel'),
                'root' => VersionUrl::root($context->mount, $context->mount->versioningScheme(), $version),
            ],

            /*
             * 🛑 §9.5.3: the chrome's own words, in the documentation's
             * language (RM-20 D1-06). Additive under §8.1.11, so
             * the envelope's version does not move; a consumer that ignores
             * the key keeps the runtime's English.
             */
            'strings' => ChromeStrings::for($version?->language),

            /*
             * §8.15.2's "canonical URL". From {@see CanonicalLocations}, which
             * is §8.10.2's `canonical_for_project_id` — the same answer the
             * `Link rel=canonical` header carries, so chrome and the header
             * cannot name two different canonical hosts.
             */
            'canonical' => $this->canonicalUrl($context),

            /*
             * §8.15.2's "branding tokens" — and all of §8.14.14's contract,
             * nested verbatim. Named `branding` rather than `theme` because the
             * document it carries has its own `theme` key, and
             * `payload.theme.theme.tokens` is the kind of shape that gets
             * mis-read by whoever writes the second consumer.
             */
            'branding' => $delivered->toPayload(),
            'branding_contract' => ApiOnlyChrome::VERSION,

            // §8.15.2's "version list and sort" plus "flyout configuration".
            'flyout' => [
                'configuration' => $this->flyout->configuration($project),
                'versions' => $this->flyout->versions($context),
                'collection' => $this->collection($context),
            ],

            // §8.15.2's "notifications" — §8.15.6's three, plus §8.6.13's.
            'notifications' => array_map(
                static fn (Banner $banner): array => $banner->toArray(),
                $this->notifications->for($context),
            ),

            // §8.15.2's "search configuration"; §8.15.12's takeover.
            'search' => $this->search($context),

            /*
             * §8.15.2's "merged navigation" — §8.7.6's spliced tree, read from
             * the version manifest where the publish path put it. Empty for a
             * generator that ships no nav fragment, which is most of them: the
             * chrome's navigation is §8.14.3's structured links, and this is the
             * documentation's own tree for a consumer that wants to render it.
             *
             * 🛑 With every page this reader may not read taken out
             * (§8.12.9, C-02) — see {@see self::navigation()}.
             */
            'navigation' => $this->navigation($context),

            // §8.15.2's "cross-reference map" — §8.7.17.
            'cross_references' => $this->crossReferences->for($context),

            // §8.15.11's offline formats, so the flyout needs no second round trip.
            'downloads' => $this->mayDownload($context) ? $this->flyout->downloads($context, $this->availableFormats($manifestId)) : [],

            // §8.15.2's "analytics opt-in".
            'analytics' => $this->analytics($context),

            // §8.23.4: how the reference loader draws the references on this page.
            'openapi' => $this->openApi($context),
        ];
    }

    /**
     * 🛑 §8.23.4's settings for the API references of the build serving this
     * path, or null when it has none.
     *
     * > "It loads one stable loader, `/_/openapi/loader.js`, which reads the
     * > reference's renderer and settings from the request-scoped chrome
     * > payload (§8.15) and loads that renderer."
     *
     * The build is the one the request's own path resolves to, through the
     * same mount match the serving path uses, so a reference in a mounted
     * component takes that component's settings. Authorised as the rest of the
     * payload is (§8.15.2): a reader who may not read the page reaches none
     * of this.
     *
     * @return array{references: array<string, array{renderer: string, try_it_out_origins: list<string>}>, renderers: array<string, array{version: string, script: string, style: string|null}>}|null
     */
    private function openApi(AddonsContext $context): ?array
    {
        $manifestId = $context->version?->publishedManifestId;

        if ($manifestId === null) {
            return null;
        }

        $match = app(Resolver::class)->resolveMount($this->manifests->mounts($manifestId), $context->route->remainder);

        if ($match === null || $match->buildId === null) {
            return null;
        }

        $build = app(ApiReferencePages::class)->forBuild($match->buildId);

        if ($build['names'] === []) {
            return null;
        }

        $settings = app(ApiReferenceSettings::class);
        $references = [];

        foreach ($build['names'] as $name) {
            $references[$name] = $settings->resolve($context->project->id, $build['component_id'], $name);
        }

        return ['references' => $references, 'renderers' => OpenApiRenderers::installed()];
    }

    /**
     * §8.15.4's applied mode for the build actually being served.
     *
     * A project on `api_only` or `off` chose that, and §8.15.4 does not let a
     * build override a deliberate choice. A project on `injected` whose build
     * could not be injected serves `api_only`, and `builds.chrome_mode_applied`
     * is where the publish path recorded that decision — read rather than
     * recomputed, because recomputing it would need the coverage record and
     * would be a second implementation of {@see InjectionCoverage}.
     */
    private function appliedChromeMode(AddonsContext $context): string
    {
        $mode = (string) $context->project->chrome_mode;

        if ($mode !== 'injected') {
            return $mode;
        }

        // RM-658: the build serving this path; a page under another mount fell back or not by its own build.
        $buildId = $this->published->idAt($context->version?->publishedManifestId, $context->route->remainder);
        $build = $buildId === null ? null : Build::withoutGlobalScopes()
            ->whereKey(Uuid::tryToBytes($buildId) ?? str_repeat("\xff", 16))
            ->first();

        return $build->chrome_mode_applied ?? 'injected';
    }

    /**
     * §8.15.2's "search configuration".
     *
     * 🛑 `enabled` is **computed**, because it may only say true when the endpoint
     * and §9.3.5's penalty-box limiter both exist: one without the other would be a
     * control that does nothing. They are
     * `App\Http\Controllers\Serving\SearchController` and
     * `App\Http\Middleware\PenaltyBoxLimiter`.
     *
     * 🛑 **And the truth is per project, not per installation.** The value is
     * whether there is an index to search: a live generation
     * ({@see SearchGenerations::isIndexed()}) that does not lag the project's
     * policy generation ({@see SearchGenerations::lagsPolicy()} — §8.12.21
     * disables search rather than serving it stale). A flag that said `true`
     * for an unindexed project would offer the reader a search box that can
     * only ever return nothing, which is indistinguishable from a broken one;
     * §8.15.8's combobox says "search is unavailable" for `false`, which is
     * accurate and is what the reader needs to know.
     *
     * 🛑 What is **not** consulted is the engine driver's own reachability
     * probe. It is a network call on the Meilisearch driver, and this payload is
     * fetched on every documentation page view — so asking would put a
     * per-pageview round trip to an optional service on the serving path, and
     * §8.16.1 makes that service optional precisely so its outage is
     * survivable. An unreachable engine is handled where it is cheap to handle:
     * the query returns {@see SearchState::EngineUnavailable} and an empty
     * list.
     *
     * 🛑 The probe is named in prose and not with a `{@see}`, deliberately.
     * §8.16.6 confines the engine abstraction to the query path, the indexer
     * and the operator surfaces, and `SearchArchitectureTest` enforces that on
     * the file's **text** rather than its imports — correctly, because a
     * docblock reference is how the dependency gets added back by somebody
     * following a link. The addons payload may know whether search is
     * available; it may not know what search is made of.
     *
     * The cost of the honest value is one indexed read of the project's own
     * row, which {@see SearchGenerations} already justifies against §9.2's
     * budget for the search path itself.
     *
     * @return array{enabled: bool, endpoint: string|null, takeover: bool, selector: string}
     */
    private function search(AddonsContext $context): array
    {
        $project = $context->project;

        $generations = SearchGenerations::forProject($project->id);
        $available = $generations->isIndexed() && ! $generations->lagsPolicy();

        return [
            'enabled' => $available,
            /*
             * 🛑 Null when search is unavailable, rather than the path with a
             * false flag beside it. Two fields that can disagree are two
             * fields somebody will read the wrong one of — and the one that
             * would be read is the endpoint, because it is the one that makes
             * a request possible.
             */
            'endpoint' => $available ? SearchContract::PATH : null,

            /*
             * 🛑 §8.15.12: the takeover "MUST leave the generator's own search
             * working untouched when `chrome_mode` is `off` or takeover is
             * disabled". Both halves are expressed here, so the runtime has one
             * boolean to read and cannot implement half the rule.
             *
             * And it leaves it alone when DocUp has no answer to give. The
             * generator's search works; a dialog that says search is not
             * configured would stand in front of it (RM-476).
             */
            'takeover' => $available
                && $this->appliedChromeMode($context) !== 'off'
                && (bool) $project->addons_search_takeover,

            // §8.15.12's own default, applied when the project has not chosen.
            'selector' => $this->selectorFor($project->addons_search_selector),
        ];
    }

    /**
     * §8.15.12's selector, defaulted.
     *
     * The requirement states the default in full — "defaulting to
     * `input[type='search'], [role='search'] input`" — so it is a literal here
     * rather than a configuration value: an installation-wide override would
     * make the documented default untrue for exactly the operator reading the
     * documentation.
     */
    private function selectorFor(?string $stored): string
    {
        $stored = $stored === null ? '' : trim($stored);

        return $stored === '' ? "input[type='search'], [role='search'] input" : $stored;
    }

    /**
     * §8.15.2's "analytics opt-in", §8.15.6's beacon, and §8.17.1's consent hook.
     *
     * 🛑 **Three conditions, all of which must hold before the runtime sends
     * anything**, and they are resolved here rather than in the browser so that
     * a project with analytics off ships a payload in which the feature does
     * not appear to exist:
     *
     * 1. `analytics.enabled` — the installation, SPEC 8.17.1's "off by
     *    default". The operator is the controller under ePrivacy.
     * 2. `projects.analytics_enabled` — the project, also off by default,
     *    carried in the routing snapshot.
     * 3. The consent signal, in the browser, which is the one the server cannot
     *    evaluate — see {@see AnalyticsGate} for why consent is
     *    necessarily enforced where consent lives.
     *
     * 🛑 **`endpoint` is null unless the first two hold**, and the runtime
     * treats a null endpoint as "no analytics" with no further checks. That is
     * deliberate belt and braces: a future runtime edit that got the consent
     * logic wrong still cannot send a beacon for a project that has not opted
     * in, because there is nowhere to send it.
     *
     * 🛑 **What the payload does NOT carry**: no visitor identifier, no salt,
     * no project id, no retention figure and no k-threshold. Everything a
     * reader's browser receives here is operator configuration that the
     * operator has chosen to make public by enabling the feature, plus one
     * relative URL.
     *
     * @return array{enabled: bool, endpoint: string|null, consent: array{mode: string, signal: string|null}}
     */
    private function analytics(AddonsContext $context): array
    {
        $enabled = config('analytics.enabled') === true
            && $context->mount->project->analyticsEnabled;

        /*
         * 🛑 Reported even when analytics is off, and that is not a leak: it
         * is this installation's consent posture, which is the same for every
         * project and is documented in `docs/operator/docs/analytics.md`
         * anyway. It is here so the runtime's behaviour does not change shape
         * when a project is switched on — a payload that gained a key would be
         * a payload an older cached runtime did not know to read.
         */
        $mode = config('analytics.consent.mode') === 'assumed' ? 'assumed' : 'required';

        /*
         * 🛑 Narrowed, not cast. `config()` returns `mixed`, and SPEC 9.4 puts
         * this namespace at level 9 so that a `mixed` cannot be coerced into a
         * payload every reader downloads. The coercion is what makes it a bug
         * rather than a style point: an operator who set
         * `DOCUP_ANALYTICS_CONSENT_SIGNAL` to something that is not a string
         * would ship the literal `Array` as the name of the global the runtime
         * resolves, and `window['Array']` is a function rather than `=== true`,
         * so the runtime would silently never record. Narrowing to `''` reaches
         * the same refusal by the route the runtime documents - its
         * `hasAnalyticsConsent` rejects an empty signal name outright - rather
         * than by accident.
         */
        $configured = config('analytics.consent.signal');
        $signal = is_string($configured) ? $configured : '';

        return [
            'enabled' => $enabled,
            'endpoint' => $enabled ? AnalyticsContract::PATH : null,
            'consent' => [
                'mode' => $mode,

                /*
                 * Null in `assumed` mode rather than a name the runtime would
                 * read and ignore. A signal name present beside a mode that
                 * does not consult it is the kind of payload that makes
                 * somebody add the check back in the wrong place.
                 */
                'signal' => $mode === 'required' && $signal !== '' ? $signal : null,
            ],
        ];
    }

    /** The absolute canonical URL for the page being read, or null. */
    private function canonicalUrl(AddonsContext $context): ?string
    {
        $location = $this->canonical->for(
            $context->mount->project->id,
            $context->mount->project->routingEpoch,
        );

        if ($location === null || $context->version === null) {
            return null;
        }

        $mount = $location->mountFor($context->mount->project);

        return $location->origin.VersionUrl::document(
            $mount,
            $mount->versioningScheme(),
            $context->version,
            $context->route->remainder,
        );
    }

    /**
     * 🛑 §8.2.5's collection, for the flyout: its parent and members, each
     * one an anonymous reader may open, or null outside a collection.
     *
     * The decision is {@see CollectionIndex}'s, which asks `EffectiveAccess`
     * for every member at its default version (RM-495). A member list that
     * followed the signed-in reader would tell them which private projects
     * share the collection, so it does not.
     *
     * @return array{slug: string, name: string, members: list<array{alias: string, name: string, href: string, parent: bool, current: bool}>}|null
     */
    private function collection(AddonsContext $context): ?array
    {
        $collection = $this->collections->forProject($context->project->id);

        if ($collection === null) {
            return null;
        }

        return [
            'slug' => $collection['slug'],
            'name' => $collection['name'],
            'members' => array_map(static fn (CollectionMember $member): array => [
                'alias' => $member->alias,
                'name' => $member->name,
                'href' => $member->href,
                'parent' => $member->isParent,
                'current' => $member->projectSlug === (string) $context->project->slug,
            ], $collection['members']),
        ];
    }

    /**
     * Whether this reader may download the version's offline formats.
     *
     * 🛑 Asked as the download endpoint asks it: the download surface, the
     * version root, and the root mount's ceiling, because a PDF is the whole
     * version in one file. The flyout listed the formats to any reader of the
     * page, so a reader admitted to `/guide/` alone saw links that answered
     * 404 and learned that a whole-version document existed (RM-795, B29-11;
     * §8.12.9, §8.15.11). Not recorded: this is a listing, not a download.
     */
    private function mayDownload(AddonsContext $context): bool
    {
        $version = $context->version;
        $manifestId = $version?->publishedManifestId;

        if (! $version instanceof SnapshotVersion || $manifestId === null) {
            return false;
        }

        $readable = $this->gate->mayReadEach(
            mount: $context->mount,
            version: $version,
            language: $context->route->language,
            paths: ['/'],
            surface: AccessSurface::Download,
            componentCeiling: fn (string $path): ComponentCeiling => ComponentCeiling::of($this->manifests->ceilingFor($manifestId, '')),
            reader: $context->reader,
        );

        return ($readable['/'] ?? false) === true;
    }

    /**
     * 🛑 §8.12.9: the navigation tree, holding only pages this reader may read.
     *
     * > "Path-scoped rules MUST be documented as **best-effort**: search,
     * > sitemap, `llms.txt`, flyout and manifests are filtered […]"
     *
     * The request was authorised for the page being read, and the tree names
     * every page of the version. Sent whole, it would hand a reader allowed one page
     * the title and URL of each page a `/internal` rule refuses them (C-02). So every
     * link in it is decided at its own
     * path, for this reader, with the ceiling of the component that answers it
     * — one batch through {@see ReaderGate::mayReadEach()}, which resolves each
     * link the way the client will before it decides.
     *
     * What a refusal removes is the page, not the tree: a node whose link is
     * refused goes, label and all, and its readable children take its place;
     * a section with nothing under it goes too, because its label is all that
     * would remain of what it held. 🛑 That includes a label that never held
     * anything (RM-296): versions published before a component without a menu
     * was given a link carry its name alone, and a name nothing judged could be
     * a `restricted` component's.
     *
     * @return list<array<array-key, mixed>>
     */
    private function navigation(AddonsContext $context): array
    {
        $version = $context->version;
        $manifestId = $version?->publishedManifestId;

        if (! $version instanceof SnapshotVersion || $manifestId === null) {
            return [];
        }

        $nodes = $this->manifests->navigation($manifestId);
        $links = self::linksIn($nodes);

        $readable = $links === [] ? [] : $this->gate->mayReadEach(
            mount: $context->mount,
            version: $version,
            /*
             * The language of the URL being read, which is the language every
             * relative link in the tree resolves under.
             */
            language: $context->route->language,
            paths: $links,
            surface: AccessSurface::Addons,
            componentCeiling: fn (string $path): ComponentCeiling => $this->manifests->ceilingForPath($manifestId, $path),
            reader: $context->reader,
        );

        return self::prune($nodes, $readable);
    }

    /**
     * Every link in a navigation tree, at any depth.
     *
     * @param  array<array-key, mixed>  $nodes
     * @return list<string>
     */
    private static function linksIn(array $nodes): array
    {
        $links = [];

        foreach ($nodes as $node) {
            if (! is_array($node)) {
                continue;
            }

            foreach (self::LINK_KEYS as $key) {
                $link = $node[$key] ?? null;

                if (is_string($link)) {
                    $links[] = $link;
                }
            }

            foreach (self::CHILD_KEYS as $key) {
                $children = $node[$key] ?? null;

                if (is_array($children)) {
                    array_push($links, ...self::linksIn($children));
                }
            }
        }

        return array_values(array_unique($links));
    }

    /**
     * The tree with every refused page taken out.
     *
     * 🛑 A node is kept only when **every** link it carries was decided
     * readable. A link that is not a string was never decided, so it counts
     * as refused rather than passed through for a consumer to coerce into a
     * URL; and a node that is not an array is not a node.
     *
     * @param  array<array-key, mixed>  $nodes
     * @param  array<string, bool>  $readable  {@see ReaderGate::mayReadEach()}'s
     *                                         answer, keyed by link
     * @return list<array<array-key, mixed>>
     */
    private static function prune(array $nodes, array $readable): array
    {
        $kept = [];

        foreach ($nodes as $node) {
            if (! is_array($node)) {
                continue;
            }

            $linked = false;
            $allowed = true;

            foreach (self::LINK_KEYS as $key) {
                if (! array_key_exists($key, $node)) {
                    continue;
                }

                $linked = true;
                $link = $node[$key];

                if (! is_string($link) || ! ($readable[$link] ?? false)) {
                    $allowed = false;
                }
            }

            $children = [];

            foreach (self::CHILD_KEYS as $key) {
                if (! array_key_exists($key, $node)) {
                    continue;
                }

                $under = $node[$key];
                $pruned = is_array($under) ? self::prune($under, $readable) : [];
                $node[$key] = $pruned;
                array_push($children, ...$pruned);
            }

            if (! $allowed) {
                // The page goes; whatever under it this reader may read stays.
                array_push($kept, ...$children);

                continue;
            }

            if (! $linked && $children === []) {
                // A label with nothing to open: emptied by the rule, or never judged.
                continue;
            }

            $kept[] = $node;
        }

        return $kept;
    }

    /**
     * The offline formats the published build emitted (§8.15.11).
     *
     * Asked of the file manifest rather than of `build_outputs`, because that is
     * what `App\Http\Controllers\Serving\DownloadController` asks — and a
     * flyout offering a download the downloads endpoint would 404 is worse than
     * one offering none.
     *
     * @param  string|null  $manifestId  raw 16 bytes
     * @return list<string>
     */
    private function availableFormats(?string $manifestId): array
    {
        if ($manifestId === null) {
            return [];
        }

        $primary = null;

        foreach ($this->manifests->mounts($manifestId) as $mount) {
            // §8.7.19: only the primary mount may emit offline formats.
            if ($mount['is_primary'] && $mount['build_id'] !== null) {
                $primary = $mount['build_id'];

                break;
            }
        }

        if ($primary === null) {
            return [];
        }

        $files = $this->manifests->files($primary);
        $formats = [];

        foreach (OfflineFormat::cases() as $format) {
            if (array_key_exists($format->manifestPath(), $files)) {
                $formats[] = $format->value;
            }
        }

        return $formats;
    }
}
