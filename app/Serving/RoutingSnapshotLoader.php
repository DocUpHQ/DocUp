<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Serving;

use App\Auth\OrganisationContext;
use App\Branding\ResolvedFrameAncestors;
use App\Domains\HeaderAllowlist;
use App\Domains\HstsPolicy;
use App\Seo\AiCrawlers;
use App\Support\Uuid;
use Illuminate\Support\Facades\DB;

/**
 * The one place the serving path queries the database (§8.9.1).
 *
 * §8.9.1 requires the resolver to be pure and to take "a pre-loaded routing
 * snapshot". This is what pre-loads it — so every query the serving path makes
 * before authorisation is in this file, and the resolver's purity is a property
 * somebody can verify by reading one constructor.
 *
 * 🛑 The host is the **only** input. §8.9.4: "The project MUST be resolved
 * **solely** from the TLS server name or `Host` header plus the path. No request
 * header MUST act as a project, version or tenant selector, in any environment.
 * This is the GHSA-mp38-vprc-7hf5 class." A loader that accepted anything else
 * would make that requirement a convention rather than a shape.
 *
 * 🛑 **Queried across organisations, deliberately.** Hostname resolution is
 * where tenancy comes *from*, exactly as a bearer token is for the API, so it
 * cannot itself be tenant-scoped. The reader has supplied only a hostname and
 * learns only whether it serves documentation — which is observable from DNS
 * anyway.
 *
 * @phpstan-type ProjectRow object{
 *     id: string,
 *     slug: string,
 *     url_prefix: string|null,
 *     versioning_scheme: string,
 *     routing_epoch: int,
 *     authz_epoch: int,
 *     identity_epoch: int,
 *     permission_epoch: int,
 *     policy_generation: int,
 *     visibility: string,
 *     deny_status: string,
 *     organisation_id: string,
 *     chrome_mode: string,
 *     default_version_id: string|null,
 *     resolved_frame_ancestors: string|null,
 *     analytics_enabled: int,
 *     broken_link_reports_enabled: int,
 *     ai_training_crawlers: string
 * }
 * @phpstan-type VersionRow object{
 *     id: string,
 *     project_id: string,
 *     slug: string,
 *     language: string,
 *     active: int,
 *     listed: int,
 *     published: int,
 *     visibility: string,
 *     kind: string,
 *     published_manifest_id: string|null,
 *     previous_manifest_id: string|null,
 *     soft_landing_until: string|null,
 *     translation_group_id: string|null
 * }
 */
final class RoutingSnapshotLoader
{
    /** @param  OrganisationContext  $context  hostnames are resolved across organisations, as the class comment explains */
    public function __construct(private readonly OrganisationContext $context) {}

    /**
     * Load the snapshot for a hostname, following §8.9.3's order.
     *
     * Returns a snapshot whose `servable` flag is false when the host is known
     * but may not serve, and an empty one when it is unknown — because §8.9.3
     * wants a hard 404 for the second case and §8.10.6 wants nothing served for
     * the first, and the two are different answers to different questions.
     */
    public function load(string $host): RoutingSnapshot
    {
        return $this->loadAll([$host])[$host];
    }

    /**
     * {@see self::load()} for several hostnames, in the same number of queries.
     *
     * An agent's search covers up to 25 projects, each on its own hostname
     * (§8.24.5). Loaded one at a time they cost five queries each, which took
     * longer than the search did (§9.2, §18.33). Each hostname is still
     * decided on its own: `load()` is this with one.
     *
     * @param  list<string>  $hosts
     * @return array<string, RoutingSnapshot> keyed by the hostname as it was given
     */
    public function loadAll(array $hosts): array
    {
        $normalised = [];

        foreach ($hosts as $host) {
            $normalised[$host] = HostMatcher::normalise($host);
        }

        $wanted = array_values(array_unique(array_filter($normalised, is_string(...))));

        return $wanted === []
            ? array_map(static fn (string $host): RoutingSnapshot => RoutingSnapshot::empty($host, HostKind::Custom), array_combine($hosts, $hosts))
            : $this->context->acrossAllOrganisations(function () use ($normalised, $wanted): array {
                /** @var array<string, list<object{id: string, host: string, kind: string, state: string, verified_at: string|null, hsts_max_age: int|string|null, hsts_include_subdomains: bool|int|string, hsts_preload: bool|int|string, shared_origin: bool|int|string}>> $rows */
                $rows = DB::table('domains')
                    ->select('id', 'host', 'kind', 'state', 'verified_at', 'hsts_max_age', 'hsts_include_subdomains', 'hsts_preload', 'shared_origin')
                    ->whereIn('host', $wanted)
                    ->get()
                    ->groupBy(static fn (object $row): string => strtolower((string) $row->host))
                    ->map->all()
                    ->all();

                $answering = [];

                foreach ($rows as $host => $hostRows) {
                    $match = self::answering((string) $host, $hostRows);

                    if ($match !== null) {
                        $answering[(string) $host] = $match;
                    }
                }

                $mounts = $this->mountsByDomain($answering);
                $headers = self::headersByDomain($answering);
                $snapshots = [];

                foreach ($normalised as $given => $host) {
                    $snapshots[(string) $given] = $host === null
                        ? RoutingSnapshot::empty((string) $given, HostKind::Custom)
                        : self::snapshot($host, $rows[$host] ?? [], $answering[$host] ?? null, $mounts, $headers);
                }

                return $snapshots;
            });
    }

    /**
     * The row that answers for a hostname, in §8.9.3's order, and as what kind.
     *
     * @param  list<object{id: string, kind: string, state: string, verified_at: string|null}>  $rows  the hostname's `domains` rows
     * @return array{0: \stdClass, 1: HostKind}|null
     */
    private static function answering(string $host, array $rows): ?array
    {
        $candidates = HostMatcher::candidates(
            $host,
            self::apex(config('docup.origins.docs')),
            self::apex(config('docup.origins.preview')),
        );

        foreach ($candidates as $candidate) {
            foreach ($rows as $row) {
                if (HostKind::ofRow((string) $row->kind) === $candidate->kind && self::isServable($row)) {
                    /** @var \stdClass $row */
                    return [$row, $candidate->kind];
                }
            }
        }

        return null;
    }

    /**
     * One hostname's snapshot, from the rows already read.
     *
     * @param  list<object{kind: string}>  $rows  the hostname's `domains` rows
     * @param  array{0: \stdClass, 1: HostKind}|null  $answering  the one that serves
     * @param  array<string, list<SnapshotMount>>  $mounts  by domain id
     * @param  array<string, list<array{0: string, 1: string}>>  $headers  by domain id
     */
    private static function snapshot(string $host, array $rows, ?array $answering, array $mounts, array $headers = []): RoutingSnapshot
    {
        if ($rows === []) {
            // §8.9.3's hard 404. Nothing on this installation answers here.
            return RoutingSnapshot::empty($host, HostKind::Custom);
        }

        if ($answering === null) {
            /*
             * A row exists and none of it may serve: unverified, or suspended.
             * §8.10.6 — "Suspended and unverified hosts MUST be neither served
             * nor certified" — so the host is known and answers nothing, which
             * is a different fact from "unknown" and is reported as one.
             */
            return new RoutingSnapshot(
                host: $host,
                kind: HostKind::ofRow((string) $rows[0]->kind) ?? HostKind::Custom,
                servable: false,
                mounts: [],
            );
        }

        [$row, $kind] = $answering;

        return new RoutingSnapshot(
            host: $host,
            kind: $kind,
            servable: true,
            mounts: $mounts[(string) $row->id] ?? [],
            /*
             * 🛑 The row that actually answered. §8.12.11 binds a
             * grant's audience to this identifier, so taking it
             * from anywhere but the matched row would let one
             * domain's grant verify on another's.
             */
            domainId: (string) $row->id,
            /*
             * 🛑 Never `includeSubDomains` or `preload` on a shared hostname
             * (RM-598): one that became shared after its policy was set would
             * otherwise decide HTTPS for the other tenant's hostnames.
             */
            transportSecurity: HstsPolicy::headerFor(
                $row->hsts_max_age === null ? null : (int) $row->hsts_max_age,
                (bool) $row->hsts_include_subdomains && ! (bool) $row->shared_origin,
                (bool) $row->hsts_preload && ! (bool) $row->shared_origin,
            ),
            responseHeaders: $headers[(string) $row->id] ?? [],
        );
    }

    /**
     * §8.10.22's enabled per-domain response headers, for the answering
     * domains only, by domain id (RM-816).
     *
     * 🛑 Re-checked against the allowlist as it is read, not only as it was
     * written: a row that predates a narrowing of the list, or was written
     * by hand, is not sent.
     *
     * @param  array<string, array{0: \stdClass, 1: HostKind}>  $answering
     * @return array<string, list<array{0: string, 1: string}>>
     */
    private static function headersByDomain(array $answering): array
    {
        $ids = array_values(array_map(static fn (array $match): string => (string) $match[0]->id, $answering));

        if ($ids === []) {
            return [];
        }

        $headers = [];

        /** @var iterable<object{domain_id: string, name: string, value: string}> $rows */
        $rows = DB::table('http_header_policies')
            ->select('domain_id', 'name', 'value')
            ->whereIn('domain_id', $ids)
            ->where('enabled', true)
            ->orderBy('name')
            ->get();

        foreach ($rows as $row) {
            if (HeaderAllowlist::permits((string) $row->name)) {
                $headers[(string) $row->domain_id][] = [strtolower((string) $row->name), (string) $row->value];
            }
        }

        return $headers;
    }

    /**
     * Every answering domain's mounts.
     *
     * 🛑 The kind travels with the load, because §8.20.1's containment is
     * decided here: a preview version is not put into a documentation host's
     * snapshot at all. So preview hosts are loaded apart from the rest, and
     * one kind's versions are never in reach of the other's.
     *
     * @param  array<string, array{0: \stdClass, 1: HostKind}>  $answering
     * @return array<string, list<SnapshotMount>> by domain id
     */
    private function mountsByDomain(array $answering): array
    {
        $previews = [];
        $documentation = [];

        foreach ($answering as [$row, $kind]) {
            if ($kind === HostKind::Preview) {
                $previews[] = (string) $row->id;
            } else {
                $documentation[] = (string) $row->id;
            }
        }

        return $this->mountsFor($documentation, allowPreviews: false)
            + $this->mountsFor($previews, allowPreviews: true);
    }

    /**
     * Whether a `domains` row may serve a byte.
     *
     * 🛑 §8.10.4: "Proof of domain control MUST precede any certificate issuance
     * or **any byte served for a custom hostname**." A default subdomain and a
     * preview host sit under an apex the installation itself controls, so there
     * is nothing to prove and nothing to wait for — but a custom or apex domain
     * serves nothing until `verified_at` is set, whatever its state column says.
     *
     * Both conditions, not either: a verified row that was later suspended must
     * also stop serving, which is the second half of §8.10.6's state machine.
     *
     * @param  object{kind: string, state: string, verified_at: string|null}  $row
     */
    private static function isServable(object $row): bool
    {
        return self::canServe($row->kind, $row->state, $row->verified_at);
    }

    /**
     * The same question, for a caller holding columns rather than a row.
     *
     * 🛑 Public so {@see CanonicalLocations} can ask it. §8.11.6's `hreflang`
     * alternates and §8.11.9's canonical link both name a host this loader
     * may never be asked about — they are the one case where the canonical
     * mount is somewhere else — and a second copy of §8.10.6's predicate is
     * how one of them starts publishing a host the other refuses to serve.
     */
    public static function canServe(string $kind, string $state, ?string $verifiedAt): bool
    {
        if ($state === 'suspended') {
            return false;
        }

        $needsProof = in_array($kind, ['custom', 'apex'], true);

        if ($needsProof && $verifiedAt === null) {
            return false;
        }

        // `pending` is pre-proof. An installation-owned host may serve while
        // pending, because its proof is ownership of the apex.
        return ! ($needsProof && $state === 'pending');
    }

    /**
     * Every mount on each domain, with its project and that project's versions.
     *
     * One query per table rather than one join, and deliberately: a join
     * across mounts, projects and versions multiplies rows by the version
     * count, so a project with four hundred versions would return four hundred
     * copies of its own row for every mount. A query per table is both less
     * data and easier to read.
     *
     * @param  list<string>  $domainIds  raw 16 bytes each
     * @param  bool  $allowPreviews  true only for preview hosts (§8.20.1)
     * @return array<string, list<SnapshotMount>> by domain id
     */
    private function mountsFor(array $domainIds, bool $allowPreviews): array
    {
        $mountRows = $domainIds === [] ? [] : $this->mountRows($domainIds);

        if ($mountRows === []) {
            return [];
        }

        $projectIds = array_values(array_unique(array_map(
            static fn (object $row): string => (string) $row->project_id,
            $mountRows,
        )));

        $projects = $this->projectRows($projectIds);
        $versions = $this->versionsByProject($projectIds, $allowPreviews);
        $formerSlugs = $this->formerSlugs($projectIds);

        $mounts = [];

        foreach ($mountRows as $row) {
            $projectId = (string) $row->project_id;
            $project = $projects[$projectId] ?? null;

            if ($project === null) {
                // A soft-deleted project. Its mounts serve nothing rather than
                // 500ing, which is the right answer during the §8.22.6 recovery
                // window: the rows are still there and the content is not.
                continue;
            }

            $mounts[(string) $row->domain_id][] = new SnapshotMount(
                id: (string) $row->id,
                pathPrefix: (string) $row->path_prefix,
                mode: (string) $row->mode,
                mountExposure: (string) $row->mount_exposure,
                isIndexable: (bool) $row->is_indexable,
                project: new SnapshotProject(
                    id: $projectId,
                    slug: (string) $project->slug,
                    urlPrefix: $project->url_prefix === null ? null : (string) $project->url_prefix,
                    versioningScheme: (string) $project->versioning_scheme,
                    routingEpoch: (int) $project->routing_epoch,
                    visibility: (string) $project->visibility,
                    chromeMode: (string) $project->chrome_mode,
                    organisationId: (string) $project->organisation_id,
                    authzEpoch: (int) $project->authz_epoch,
                    identityEpoch: (int) $project->identity_epoch,
                    permissionEpoch: (int) $project->permission_epoch,
                    policyGeneration: (int) $project->policy_generation,
                    denyStatus: (int) $project->deny_status,
                    defaultVersionId: $project->default_version_id === null
                        ? null
                        : (string) $project->default_version_id,
                    frameAncestors: $project->resolved_frame_ancestors === null
                        ? ResolvedFrameAncestors::DEFAULT
                        : (string) $project->resolved_frame_ancestors,
                    analyticsEnabled: (bool) $project->analytics_enabled,
                    brokenLinkReportsEnabled: (bool) $project->broken_link_reports_enabled,
                    tdmReservation: AiCrawlers::reservesTdm((string) $project->ai_training_crawlers),
                    versions: $versions[$projectId] ?? [],
                    formerSlugs: $formerSlugs[$projectId] ?? [],
                ),
                versioningSchemeOverride: $row->versioning_scheme_override === null
                    ? null
                    : (string) $row->versioning_scheme_override,
                versionScope: self::decodeScope($row->version_scope),
                generatedRevision: (int) $row->generated_revision,
                generatedAuthzEpoch: (int) $row->generated_authz_epoch,
            );
        }

        return $mounts;
    }

    /**
     * The domains' mounts, each domain's in their `position` order.
     *
     * @param  list<string>  $domainIds  raw 16 bytes each
     * @return array<int, \stdClass>
     */
    private function mountRows(array $domainIds): array
    {
        /*
         * Columns named explicitly rather than `select *`, so the shape
         * annotation below is a claim about what this query returns rather than
         * about what the table happens to contain. A column added to
         * `domain_mounts` by a later phase then does not silently widen what
         * the serving path reads.
         *
         * @var list<object{
         *     id: string,
         *     domain_id: string,
         *     project_id: string,
         *     path_prefix: string,
         *     mode: string,
         *     mount_exposure: string,
         *     is_indexable: int,
         *     versioning_scheme_override: string|null,
         *     version_scope: string|null
         * }> $mountRows
         */
        $mountRows = DB::table('domain_mounts')
            ->select([
                'id',
                'domain_id',
                'project_id',
                'path_prefix',
                'mode',
                'mount_exposure',
                'is_indexable',
                'versioning_scheme_override',
                'version_scope',
                // §8.11.6's generated-artefact revision, carried in the
                // snapshot because `robots.txt` is what a crawler asks for
                // first and most.
                'generated_revision',
                // RM-243: the epoch that revision was built under, so a copy
                // built from an older view of who may read is never served.
                'generated_authz_epoch',
            ])
            ->whereIn('domain_id', $domainIds)
            // RM-621: a fixed order. Every mount is written at position 0, so
            // the order the database returned decided which project a shared
            // host's cross-reference answered for.
            ->orderBy('position')
            ->orderBy('path_prefix')
            ->orderBy('id')
            ->get()
            ->all();

        return $mountRows;
    }

    /**
     * The mounted projects that are not deleted, keyed by raw id. A mount
     * whose project is missing here serves nothing (see mountsFor()).
     *
     * @param  list<string>  $projectIds  raw 16 bytes each
     * @return array<string, ProjectRow>
     */
    private function projectRows(array $projectIds): array
    {
        /** @var array<string, ProjectRow> $projects */
        $projects = DB::table('projects')
            ->select([
                'id',
                'slug',
                'organisation_id',
                'url_prefix',
                'versioning_scheme',
                'routing_epoch',
                /*
                 * 🛑 §12's three authorisation facts, in the snapshot rather
                 * than queried per request. §8.9.1 requires the resolver to run
                 * "with no database queries", and §8.12.14 forbids a public
                 * fast path that skips the decision — so every request makes a
                 * decision, and the inputs to it have to be here or the
                 * decision costs a query.
                 *
                 * `authz_epoch` is also the policy cache's key, so carrying it
                 * is what makes a policy edit take effect on the next request
                 * without a purge (§8.12.15).
                 *
                 * `permission_epoch` is the grant's third term
                 * (RM-79). The minter and the verifier both read it from here,
                 * so a dashboard role change is seen on the next request
                 * without a query of its own.
                 */
                'authz_epoch',
                'identity_epoch',
                'permission_epoch',
                'policy_generation',
                'visibility',
                'deny_status',
                'chrome_mode',
                'default_version_id',

                /*
                 * 🛑 §8.14.16's `frame-ancestors`, already resolved. §8.14.15's
                 * documentation CSP carries it on every document response, and
                 * a theme resolution per request is unavailable under §9.2 —
                 * see App\Branding\ResolvedFrameAncestors. One more column on
                 * a query that already runs costs nothing.
                 */
                'resolved_frame_ancestors',

                /*
                 * 🛑 §8.17's two switches, by the same argument as the one
                 * above and one that is sharper: §9.3.5 names 404 bursts as a
                 * rate-limited abuse class, and §8.17.7's broken-link capture
                 * sits on exactly that path. Loading a `Project` model per
                 * refused 404 to read a boolean would be a query an
                 * unauthenticated flood controls — so the booleans ride along
                 * on a query that already runs, and a project with analytics
                 * off costs nothing at all.
                 */
                'analytics_enabled',
                'broken_link_reports_enabled',
                // §8.24.17's training choice, for the TDMRep header.
                'ai_training_crawlers',
            ])
            ->whereIn('id', $projectIds)
            ->whereNull('deleted_at')
            ->get()
            ->keyBy(static fn (object $row): string => (string) $row->id)
            ->all();

        return $projects;
    }

    /**
     * The mounted projects' versions, keyed by the project's raw id.
     *
     * @param  list<string>  $projectIds  raw 16 bytes each
     * @param  bool  $allowPreviews  true only on a preview host (§8.20.1)
     * @return array<string, list<SnapshotVersion>>
     */
    private function versionsByProject(array $projectIds, bool $allowPreviews): array
    {
        /** @var array<string, list<SnapshotVersion>> $versions */
        $versions = [];

        /** @var list<VersionRow> $versionRows */
        $versionRows = DB::table('project_versions')
            ->select([
                'id',
                'project_id',
                'slug',
                'language',
                'active',
                'listed',
                'published',
                'visibility',
                // §8.20.1's preview kind. Selected here because the serving
                // path must know it without a second query: the cache
                // directive and the robots header both depend on it.
                'kind',
                'published_manifest_id',
                'previous_manifest_id',
                'soft_landing_until',
                // §8.6.12's group, loaded with the version rather than
                // queried when a switcher asks: §8.9.1 wants resolution with
                // no database queries, and the language switcher is rendered
                // from the same snapshot the document was resolved against.
                'translation_group_id',
            ])
            ->whereIn('project_id', $projectIds)
            ->whereNull('deleted_at')
            ->get()
            ->all();

        foreach ($versionRows as $row) {
            /*
             * 🛑 §8.20.1's containment, and the reason it is here rather
             * than in the resolver.
             *
             * A preview version belongs to an ordinary project, so without
             * this line `docs.customer.com/en/pr-41/` resolves — a pull
             * request's documentation, possibly from a fork and certainly
             * unreviewed, served on the customer's own branded domain. That
             * is what §8.20.2's "never attachable to a custom domain" is
             * protecting against, and no write path has to be involved for it
             * to happen: mounting the *project* is enough.
             *
             * Excluded from the snapshot rather than rejected during
             * resolution for two reasons. `Resolver` is frozen at the end of
             * P04 (§17.4) and a behavioural change there needs an ADR. More
             * importantly, the snapshot is what every other consumer reads
             * too — search scoping, the version switcher, `sitemap.xml`,
             * `hreflang`, the flyout — so a version that is absent from it is
             * contained in all of them at once, by construction, instead of
             * in each of them by a check somebody has to remember.
             */
            if (! $allowPreviews && (string) $row->kind === 'preview') {
                continue;
            }

            $versions[(string) $row->project_id][] = new SnapshotVersion(
                id: (string) $row->id,
                slug: (string) $row->slug,
                language: (string) $row->language,
                active: (bool) $row->active,
                listed: (bool) $row->listed,
                published: (bool) $row->published,
                visibility: (string) $row->visibility,
                publishedManifestId: $row->published_manifest_id === null
                    ? null
                    : (string) $row->published_manifest_id,
                previousManifestId: $row->previous_manifest_id === null
                    ? null
                    : (string) $row->previous_manifest_id,
                softLandingExpiresAt: $row->soft_landing_until === null
                    ? null
                    : (strtotime((string) $row->soft_landing_until) ?: null),
                translationGroupId: $row->translation_group_id === null
                    ? null
                    : (string) $row->translation_group_id,
                kind: (string) $row->kind,
            );
        }

        return $versions;
    }

    /**
     * §8.6.6's 301 table, loaded with the versions rather than looked
     * up on a miss. §8.9.1 requires resolution with no queries, and a
     * history lookup only on a 404 would put a query behind every probe
     * for a path that does not exist — which §8.11.8 says attackers send
     * in volume.
     *
     * @param  list<string>  $projectIds  raw 16 bytes each
     * @return array<string, array<string, string>> each project's former
     *                                              `language:slug`, to the version it named
     */
    private function formerSlugs(array $projectIds): array
    {
        $formerSlugs = [];

        foreach (
            DB::table('project_version_slug_history')
                ->select(['project_id', 'language', 'slug', 'project_version_id'])
                ->whereIn('project_id', $projectIds)
                ->get() as $historyRow
        ) {
            $formerSlugs[(string) $historyRow->project_id][
                (string) $historyRow->language.':'.(string) $historyRow->slug
            ] = (string) $historyRow->project_version_id;
        }

        return $formerSlugs;
    }

    /**
     * §10.5's `version_scope`, as a list of slugs or null for every version.
     *
     * Malformed JSON resolves to null — "every version" — rather than to an
     * empty allowlist. The alternative fails closed and would be defensible,
     * but it would take a project offline because of a bad write to a
     * presentation column, and §10.5 makes null the documented "no restriction"
     * value. A scope that must restrict is validated at write time, by `Domains::mount()`.
     *
     * @return list<string>|null
     */
    private static function decodeScope(mixed $raw): ?array
    {
        if (! is_string($raw) || $raw === '') {
            return null;
        }

        $decoded = json_decode($raw, true);

        if (! is_array($decoded)) {
            return null;
        }

        $slugs = array_values(array_filter($decoded, 'is_string'));

        return $slugs === [] ? null : $slugs;
    }

    /**
     * The apex, from an origin that may carry a scheme.
     *
     * `DOCUP_DOCS_APEX` is documented as a bare hostname, but §8.1.4's boot
     * assertion accepts a URL too, and a loader that silently failed to match
     * because the configured value had `https://` on it would be a
     * misconfiguration with no symptom other than every host 404ing.
     */
    private static function apex(mixed $origin): ?string
    {
        if (! is_string($origin) || $origin === '') {
            return null;
        }

        $host = parse_url($origin, PHP_URL_HOST);

        return is_string($host) ? $host : $origin;
    }

    /**
     * The cache key for a host's snapshot.
     *
     * Not used by {@see self::load()} itself, and no caller caches a snapshot
     * today: §8.9.10 is AMENDED (2026-12-12, RM-116 B-25) to an
     * uncached resolution, the snapshot loaded per request. The epoch is
     * inside the snapshot being loaded, so a snapshot cached under a key
     * derived from its own contents could never be invalidated; a cache that
     * returns must key on the host and expire, as this key does.
     */
    public static function cacheKey(string $host): string
    {
        return 'routing:host:'.hash('sha256', $host);
    }

    /** Raw key bytes as canonical text, for a log line or a header. */
    public static function identify(string $rawId): string
    {
        return Uuid::toText($rawId);
    }
}
