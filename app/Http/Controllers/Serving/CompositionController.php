<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Serving;

use App\Access\AccessDecision;
use App\Access\AccessSurface;
use App\Access\ComponentCeiling;
use App\Access\ReaderContext;
use App\Access\ReaderGate;
use App\Auth\Providers\DegradedResponse;
use App\Composition\CompositionSummary;
use App\Http\Middleware\RejectNonCanonicalPath;
use App\Models\Build;
use App\Operations\StoredFormats;
use App\Readers\EstablishedReader;
use App\Readers\ReaderResolver;
use App\Serving\CachePolicy;
use App\Serving\ManifestReader;
use App\Serving\PublicExistence;
use App\Serving\RoutingSnapshot;
use App\Serving\RoutingSnapshotLoader;
use App\Serving\SnapshotMount;
use App\Serving\SnapshotVersion;
use App\Serving\TransportSecurity;
use App\Support\Uuid;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * 🛑 §8.7.21's reproducibility affordance: `GET /_/composition`.
 *
 * > "The system MUST expose the resolved composition of every published
 * > version — each component, resolved ref, commit, build id and build time
 * > — at `/_/composition` and through API v3. This is the reproducibility
 * > affordance and the auditor's answer to 'what was on this URL on
 * > 2026-03-04?'."
 *
 * 🛑 **Answered from the published manifest, not from the mount rows.** The
 * distinction is the whole point of the endpoint and is why it is not the
 * same question {@see CompositionSummary} answers for the
 * dashboard. A mount row says what the project is configured to serve
 * *now*; the manifest says what it *did* serve, and §10.4 makes a manifest
 * immutable so that answer cannot drift. An auditor asking about 4 March
 * needs the second one.
 *
 * ## 🛑 Every component is decided through §12.3's one function (RM-254)
 *
 * The document names each component's key, mount path, ref, commit and
 * build: which repositories feed a manual, which is §8.2.2's concern. So a
 * component is listed only to a reader who may read its root, decided by
 * {@see ReaderGate::mayReadEach()} under the component's own §8.7.7 ceiling,
 * as the cross-reference map decides its entries. A version with no component
 * the reader may read is absent, indistinguishable from one that does not
 * exist.
 *
 * This used to be a test of the visibility columns, project and version both
 * `public`, which sees two of the kernel's conjuncts and misses the rest. A
 * restricted component in a public version, a mount whose exposure narrows
 * the version, and a reader policy that turns anonymous readers away were all
 * listed to anyone who could reach the host, while an authorised reader of a
 * `members` version was shown nothing.
 *
 * 🛑 **Every mount on the host, each decided through itself.** The endpoint
 * has no path, so it cannot say which mount a reader means. It used to answer
 * for whichever `domain_mounts` row the database returned first, so a host
 * shared by two projects described one of them, unpredictably. Each version
 * entry now names its project and the mount it is served under, and a mount's
 * exposure and version scope apply to its entries as they apply to its pages
 * (§10.5).
 *
 * 🛑 **Versions come from the routing snapshot**, which leaves a preview
 * version out of a documentation host (§8.20.1). The direct query this
 * replaced did not, so a public preview's composition was listed on the
 * customer's own domain.
 *
 * 🛑 **A reader who may read nothing here gets the refusal a page gives.** The
 * host's default version decides it, as it decides `/_/provenance/` and
 * `/_/x/` when they have nothing to describe, so a private project's
 * composition answers as its pages do: a challenge where a page would
 * challenge, a 404 where a page would conceal. An empty list would tell a
 * reader who could sign in nothing about signing in.
 */
final class CompositionController
{
    /**
     * A ceiling on how many versions one response examines, across all the
     * host's mounts.
     *
     * A project with four hundred versions would otherwise produce a
     * megabyte of JSON built from four hundred manifest reads, on an
     * endpoint nothing rate-limits yet. Newest first, so the bound truncates
     * the archive rather than the present, and shared between the mounts in
     * turn, so one project's archive cannot crowd another project out of the
     * answer. A document that left versions out says so in `truncated`.
     */
    private const MAX_VERSIONS = 100;

    /**
     * @param  RoutingSnapshotLoader  $snapshots  the host's routing snapshot, the serving path's
     *                                            one database read (§8.9.1)
     * @param  ManifestReader  $manifests  each component's §8.7.7 ceiling, from the
     *                                     published manifest
     * @param  ReaderResolver  $readers  the reader a request presents
     * @param  ReaderGate  $gate  §8.12.21's gate, which assembles §12.3's inputs
     */
    public function __construct(
        private readonly RoutingSnapshotLoader $snapshots,
        private readonly ManifestReader $manifests,
        private readonly ReaderResolver $readers,
        private readonly ReaderGate $gate,
    ) {}

    /**
     * The resolved composition of every version on this host that the reader may read: each
     * component and the commit it came from (§8.7.21).
     *
     * 🛑 The route is declared inside a `Route::domain('{docupHostLabel}.…')`
     * group and the router passes route parameters positionally, so the label
     * is named here to keep the signature honest. It is never read: §8.9.4
     * forbids resolving a project from anything but the host and path.
     */
    public function __invoke(Request $request, string $docupHostLabel): Response
    {
        $snapshot = $this->snapshots->load((string) $request->getHost());
        TransportSecurity::remember($request, $snapshot); // §8.10.19, applied on the way out (RM-807, B22-11)

        if (! $snapshot->servable || $snapshot->mounts === []) {
            return $this->notFound();
        }

        $readers = [];
        $queues = [];

        foreach ($snapshot->mounts as $index => $mount) {
            $project = $mount->project;

            /*
             * One reader per project, because a reader is established against
             * a project: its grants, sessions and roles are that project's.
             * Two mounts of one project share it.
             */
            $reader = $readers[$project->id] ??= $this->readers->establish(
                $request,
                $snapshot->domainId,
                $project,
                AccessSurface::Proxy,
            );

            // §8.12.19: a provider that cannot be checked refuses, with its name.
            if ($reader->isDegraded()) {
                return DegradedResponse::for((string) $reader->degradedBinding);
            }

            $queues[$index] = $this->versionsOf($mount);
        }

        /*
         * 🛑 The bound is shared between the mounts, a version from each in
         * turn. It was spent mount by mount, so 120 versions on the first
         * left a second project out of the answer altogether, and nothing
         * said so: an auditor read "not served here" from an incomplete
         * record (RM-807, B21-11).
         */
        $chosen = [];
        $left = array_sum(array_map('count', $queues));

        for ($depth = 0; count($chosen) < self::MAX_VERSIONS && count($chosen) < $left; $depth++) {
            foreach ($queues as $index => $versions) {
                if (isset($versions[$depth]) && count($chosen) < self::MAX_VERSIONS) {
                    $chosen[] = [$snapshot->mounts[$index], $versions[$depth]];
                }
            }
        }

        $this->manifests->prepare(array_map(static fn (array $pair): ?string => $pair[1]->publishedManifestId, $chosen));
        $described = [];

        foreach ($chosen as [$mount, $version]) {
            $entry = $this->describe($mount, $version, $readers[$mount->project->id]->context);

            if ($entry !== null) {
                $described[] = $entry;
            }
        }

        if ($described === []) {
            return $this->nothingToDescribe($snapshot, $readers);
        }

        return $this->document($described, truncated: count($chosen) < $left);
    }

    /**
     * The versions a mount serves from a published manifest, newest first.
     *
     * Servable is the document path's own test, `active` included: an inactive
     * version answers no URL, so it is not what was on one. The mount's version
     * scope applies as it does to a page (§10.5). Identifiers are UUIDv7, so
     * their bytes sort by creation time.
     *
     * @return list<SnapshotVersion>
     */
    private function versionsOf(SnapshotMount $mount): array
    {
        $versions = array_values(array_filter(
            $mount->project->versions,
            static fn (SnapshotVersion $version): bool => $version->isServable() && $mount->exposes($version->slug),
        ));

        usort($versions, static fn (SnapshotVersion $a, SnapshotVersion $b): int => strcmp($b->id, $a->id));

        return $versions;
    }

    /**
     * One version's resolved composition, from its immutable manifest, holding only the
     * components this reader may read; null when there are none.
     *
     * @return array<string, mixed>|null
     */
    private function describe(SnapshotMount $mount, SnapshotVersion $version, ReaderContext $reader): ?array
    {
        $manifestId = (string) $version->publishedManifestId;

        $row = DB::table('project_version_manifests')
            ->where('id', $manifestId)
            ->first(['revision', 'mounts_json', 'created_at']);

        $mounts = [];

        if ($row !== null && is_string($row->mounts_json)) {
            $decoded = json_decode($row->mounts_json, true);
            $decoded = is_array($decoded) ? $decoded : [];
            StoredFormats::assertReadable('version-manifest', $decoded);
            $mounts = is_array($decoded['mounts'] ?? null) ? $decoded['mounts'] : [];
        }

        $readable = $this->readable($mount, $version, $manifestId, $mounts, $reader);

        if ($readable === []) {
            return null;
        }

        $buildTimes = $this->buildTimesFor(array_column($readable, 'mount'));
        $components = [];

        foreach ($readable as ['path' => $path, 'mount' => $component]) {
            $buildId = is_string($component['build_id'] ?? null) ? $component['build_id'] : null;

            $components[] = [
                'component' => $component['component_key'] ?? null,
                'mount_path' => $path,
                'is_primary' => ($component['is_primary'] ?? false) === true,
                'selector' => $component['selector_kind'] ?? null,
                'resolution' => $component['resolution'] ?? null,
                'ref' => $component['resolved_ref'] ?? null,
                'commit' => $component['commit_sha'] ?? null,
                'build' => $buildId,
                'built_at' => $buildId === null ? null : ($buildTimes[$buildId] ?? null),
            ];
        }

        return [
            'project' => $mount->project->slug,
            'mount' => $mount->pathPrefix,
            'version' => $version->slug,
            'language' => $version->language,
            'manifest_revision' => $row->revision ?? null,
            'published_at' => $row->created_at ?? null,
            'components' => $components,
        ];
    }

    /**
     * 🛑 The manifest's mounts this reader may read, each decided at its own root.
     *
     * Through {@see ReaderGate::mayReadEach()}, which decides a link exactly as
     * a request for it would be decided, and logs nothing: §20.3's log records
     * reader requests, and a listing of a hundred versions would bury the
     * denials the log exists to keep. The ceiling is the component's own,
     * read from the same published manifest the document path reads.
     *
     * A mount whose path is not a string cannot be decided, so it is left out:
     * a manifest that a restore truncated is no reason to list a component.
     *
     * @param  string  $manifestId  raw 16 bytes
     * @param  array<array-key, mixed>  $mounts  as `mounts_json` stores them
     * @return list<array{path: string, mount: array<array-key, mixed>}> in manifest order
     */
    private function readable(
        SnapshotMount $mount,
        SnapshotVersion $version,
        string $manifestId,
        array $mounts,
        ReaderContext $reader,
    ): array {
        $candidates = [];
        $paths = [];

        foreach ($mounts as $candidate) {
            $path = is_array($candidate) ? ($candidate['mount_path'] ?? null) : null;

            if (is_array($candidate) && is_string($path)) {
                $candidates[] = $candidate;
                $paths[] = $path;
            }
        }

        if ($paths === []) {
            return [];
        }

        $allowed = $this->gate->mayReadEach(
            mount: $mount,
            version: $version,
            language: $version->language,
            paths: $paths,
            surface: AccessSurface::Proxy,
            componentCeiling: fn (string $path): ComponentCeiling => $this->manifests->ceilingForPath($manifestId, $path),
            reader: $reader,
        );

        /*
         * 🛑 Looked up by the path as given, never read back from the keys:
         * PHP turns a key such as `2024` into an integer.
         */
        $readable = [];

        foreach ($candidates as $index => $candidate) {
            if ($allowed[$paths[$index]] ?? false) {
                $readable[] = ['path' => $paths[$index], 'mount' => $candidate];
            }
        }

        return $readable;
    }

    /**
     * The answer when no version has a component this reader may read: what the host's
     * default version root would answer.
     *
     * 🛑 An empty list only for a reader that version admits. Anybody else gets
     * the version's own refusal, so `/_/composition` tells a reader who may not
     * read a private project nothing its pages would not. Where the version's
     * existence is private, that refusal is this endpoint's own absence, the
     * answer an unknown host gets. With no default version there is nothing
     * published to decide by, which is a 404.
     *
     * @param  array<string, EstablishedReader>  $readers  by project id, as established above
     */
    private function nothingToDescribe(RoutingSnapshot $snapshot, array $readers): Response
    {
        $mount = $snapshot->mounts[0];
        $version = $mount->defaultVersion();
        $reader = $readers[$mount->project->id] ?? null;

        if (! $version instanceof SnapshotVersion || ! $reader instanceof EstablishedReader) {
            return $this->notFound();
        }

        $decision = $this->gate->authorise(
            mount: $mount,
            version: $version,
            language: $version->language,
            path: '',
            surface: AccessSurface::Proxy,
            componentCeiling: $this->manifests->ceilingForPath($version->publishedManifestId, ''),
            reader: $reader->context,
        );

        if ($decision->allowed) {
            return $this->document([]);
        }

        /*
         * 🛑 A refusal of a name whose existence is private is this endpoint's
         * own absence, byte for byte (S2-08, §8.2.2, §8.12.23), as the document
         * path's is its built-in 404 and `/_/addons`' is its unknown-host
         * payload. The test is that path's, {@see PublicExistence::of()}.
         *
         * The refusal used to be answered as it is below: an empty 404 that
         * named `access.version_visibility`. An unknown host gets the JSON
         * `not_found`, so the difference told an anonymous caller which
         * private project slugs exist under the documentation apex (RM-260).
         */
        if ($decision->status === 404 && ! PublicExistence::of($mount, $version)) {
            return $this->notFound();
        }

        return $this->refused($decision);
    }

    /**
     * @param  list<array<string, mixed>>  $versions
     * @param  bool  $truncated  whether versions were left out at the bound, {@see self::MAX_VERSIONS}
     */
    private function document(array $versions, bool $truncated = false): JsonResponse
    {
        return response()->json(
            ['schema' => 'docup.composition/1', 'versions' => $versions, 'truncated' => $truncated],
            200,
            [...CachePolicy::forReaderData()->headers(), 'X-Content-Type-Options' => 'nosniff'],
        );
    }

    /**
     * `finished_at` per build id, in one query.
     *
     * 🛑 Null-tolerant: §8.8.9's sweep may have removed a build row whose
     * manifest is still the published one, and §10.4 is explicit that a
     * manifest outlives the builds it names. An auditor reading a
     * five-year-old composition gets the commit SHA — which is the answer
     * that matters — and a null build time.
     *
     * @param  list<array<array-key, mixed>>  $mounts
     * @return array<string, string>
     */
    private function buildTimesFor(array $mounts): array
    {
        $ids = [];

        foreach ($mounts as $mount) {
            if (is_string($mount['build_id'] ?? null)) {
                $bytes = Uuid::tryToBytes($mount['build_id']);

                if ($bytes !== null) {
                    $ids[] = $bytes;
                }
            }
        }

        if ($ids === []) {
            return [];
        }

        $times = [];

        foreach (Build::withoutGlobalScopes()->whereIn('id', $ids)->get() as $build) {
            $finished = $build->finished_at;

            if ($finished !== null) {
                $times[Uuid::toText($build->id)] = $finished->toIso8601String();
            }
        }

        return $times;
    }

    /**
     * The decision's own status and headers, as the document proxy answers, with the
     * empty body §8.12.24 gives every refusal that is not a plain 404.
     */
    private function refused(AccessDecision $decision): Response
    {
        return response('', $decision->status, [
            ...CachePolicy::forReaderData()->headers(),
            'X-Content-Type-Options' => 'nosniff',
            RejectNonCanonicalPath::RESOLVER_HEADER => 'access.'.$decision->reason->value,
            ...ReaderGate::headers($decision),
        ]);
    }

    private function notFound(): JsonResponse
    {
        return response()->json(['error' => 'not_found'], 404, [
            ...CachePolicy::forReaderData()->headers(),
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
