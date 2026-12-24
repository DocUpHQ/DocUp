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
use App\Artifacts\ArtifactStore;
use App\Auth\AccessLevel;
use App\Auth\Providers\DegradedResponse;
use App\Http\Middleware\RejectNonCanonicalPath;
use App\Models\Build;
use App\Models\Component;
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
use Symfony\Component\HttpFoundation\Response;

/**
 * `GET /_/provenance/{build}` (§8.5.24).
 *
 * > "The system MUST record `provenance.json` per build — plan digest, image
 * > digest, tool versions, source SHAs, actor — served at
 * > `/_/provenance/{build}`."
 *
 * 🛑 **404 for everything that is not a published build of a project served
 * at this host**, and the host check is the part that matters. There is no
 * ambient tenant on this route — it carries no resolver middleware and no
 * session — so the tenancy question is answered explicitly: the request's
 * host must map to a domain, that domain must mount a project, and the build
 * must belong to a version of that project. Reading the build first and
 * trusting a global scope would have been the version of this that works in
 * development, where one organisation exists.
 *
 * 🛑 §8.2.2: cross-tenant access answers **404, never 403**, because a 403
 * confirms the row exists. The same reasoning covers a build that exists but
 * has not published: its existence is information about work in progress.
 *
 * 🛑 `private, no-store`, never a cache tag. A provenance document names
 * commit SHAs and an actor, and §9.3.2 forbids private content from entering
 * a shared cache. It is read by auditors and supply-chain tooling, not on a
 * hot path, so there is nothing to optimise away.
 *
 * 🛑 **And it is a document of its version, so it is read only by a reader who
 * may read that version (S1-12, CWE-862).** A host check alone would give
 * anyone the source repository, commit and builder of any published build
 * of a private project, hidden and restricted versions included. Build
 * identifiers are UUIDv7 and hard to guess, but a cross-reference map can
 * list them (S1-11). §8.12.14 allows no path that bypasses a decision, so
 * this one takes the same decision as a page of the build's component.
 */
final class ProvenanceController
{
    /**
     * @param  ArtifactStore  $store  where artifact trees are kept
     * @param  RoutingSnapshotLoader  $snapshots  the host's routing snapshot, the serving path's
     *                                            one database read (§8.9.1)
     * @param  ManifestReader  $manifests  a version's manifest, and the files it lists
     * @param  ReaderResolver  $readers  the reader a request presents
     * @param  ReaderGate  $gate  §8.12.21's gate: load the policy, decide, record
     */
    public function __construct(
        private readonly ArtifactStore $store,
        private readonly RoutingSnapshotLoader $snapshots,
        private readonly ManifestReader $manifests,
        private readonly ReaderResolver $readers,
        private readonly ReaderGate $gate,
    ) {}

    /**
     * 🛑 The route is declared inside a `Route::domain('{docupHostLabel}.…')`
     * group, so the host label is the **first** route parameter and Laravel
     * passes route parameters positionally. A signature of
     * `show(Request, string $build)` therefore receives the host label in
     * `$build` — which parsed as "not a UUID" and answered 404 for every
     * request, including the correct ones. Naming the label explicitly is
     * what binds `$build` to the right value.
     *
     * The label itself is never read: §8.9.4 forbids resolving a project from
     * anything but the host and path, and the routing snapshot is loaded for
     * the whole host.
     */
    public function show(Request $request, string $docupHostLabel, string $build): Response
    {
        $snapshot = $this->snapshots->load((string) $request->getHost());
        TransportSecurity::remember($request, $snapshot); // §8.10.19, applied on the way out (RM-807, B22-11)

        if (! $snapshot->servable || $snapshot->mounts === []) {
            return $this->notFound();
        }

        $id = Uuid::tryToBytes($build);

        /*
         * Without global scopes, then checked against the host. The scope
         * needs an organisation context this route has no way to establish,
         * and silently returning nothing would make every provenance request
         * a 404 for a reason nobody could find.
         */
        $record = $id === null ? null : Build::withoutGlobalScopes()->whereKey($id)->first();

        /*
         * 🛑 The tenancy check: the build's own version, as this host's
         * routing snapshot serves it. A project this host does not mount has
         * no version here, so a build reachable from any host, which would
         * make the endpoint a cross-tenant oracle for commit SHAs, finds
         * nothing. The snapshot also leaves out a preview version on a
         * documentation host (§8.20.1), so a preview's provenance stays on the
         * preview host as its pages do.
         */
        $versionId = $record instanceof Build && $record->state === 'published'
            ? $record->getRawOriginal('project_version_id')
            : null;
        $served = is_string($versionId) ? $this->servingMounts($snapshot, $versionId) : [];

        $mount = $served[0][0] ?? $snapshot->mounts[0];

        $reader = $this->readers->establish(
            $request,
            $snapshot->domainId,
            $mount->project,
            AccessSurface::Proxy,
        );

        // §8.12.19: a provider that cannot be checked refuses, with its name.
        if ($reader->isDegraded()) {
            return DegradedResponse::for((string) $reader->degradedBinding);
        }

        if (! $record instanceof Build || $served === []) {
            /*
             * 🛑 Nothing to describe, and the answer is the one a missing page
             * gives. A reader who may read the host's default version is told
             * 404. Anybody else gets that version's refusal, so a probe
             * cannot tell a private project's builds from builds that do not
             * exist.
             */
            $version = $mount->defaultVersion();

            if (! $version instanceof SnapshotVersion) {
                return $this->notFound();
            }

            $decision = $this->decide($mount, $version, '', $reader->context);

            return $decision->allowed ? $this->notFound() : $this->refused($decision, $mount, $version);
        }

        /*
         * 🛑 One decision for every mount of the project on this host, and all
         * of them must allow. Provenance has no path on the host, so it
         * cannot say which mount it is read through, and a mount's exposure
         * narrows per mount (§10.5). Serving it to a reader that only the
         * widest mount admits would make the narrower mount decorative. One
         * project mounted twice on one host is rare, so this is one decision
         * in practice.
         */
        foreach ($served as [$servingMount, $version]) {
            $decision = $this->decide(
                $servingMount,
                $version,
                $this->componentMountPath($version, $record),
                $reader->context,
            );

            if (! $decision->allowed) {
                return $this->refused($decision, $servingMount, $version);
            }
        }

        $document = $this->store->get($this->store->prefixFor((string) $id).'/provenance.json');

        if ($document === null) {
            return $this->notFound();
        }

        return response($document, 200, [
            'Content-Type' => 'application/json',
            ...CachePolicy::forReaderData()->headers(),
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Every mount on this host that serves the build's version, with the
     * snapshot's copy of that version.
     *
     * @param  string  $versionId  raw 16 bytes
     * @return list<array{0: SnapshotMount, 1: SnapshotVersion}>
     */
    private function servingMounts(RoutingSnapshot $snapshot, string $versionId): array
    {
        $served = [];

        foreach ($snapshot->mounts as $mount) {
            foreach ($mount->project->versions as $version) {
                if ($version->id === $versionId) {
                    $served[] = [$mount, $version];
                }
            }
        }

        return $served;
    }

    /**
     * Where the build's component is mounted in its version today, or null.
     *
     * A provenance document describes one component's build, so it is
     * decided at that component's root and under that component's §8.7.7
     * ceiling, like a page of it. The component rather than the build is
     * looked up, so an earlier build of a component that is still mounted
     * gets the same answer as the current one.
     *
     * Null when the version has no published manifest or the component is no
     * longer part of it. There is then no ceiling to read, and
     * {@see self::decide()} fails closed.
     */
    private function componentMountPath(SnapshotVersion $version, Build $record): ?string
    {
        if ($version->publishedManifestId === null) {
            return null;
        }

        $key = Component::withoutGlobalScopes()
            ->whereKey($record->getRawOriginal('component_id'))
            ->value('key');

        if (! is_string($key)) {
            return null;
        }

        return $this->manifests->crossReferences($version->publishedManifestId)[$key]['mount_path'] ?? null;
    }

    /**
     * One decision through the one gate (§12.3).
     *
     * @param  string|null  $mountPath  the component's mount path, or null
     *                                  for a component the published manifest
     *                                  no longer carries, which is decided at
     *                                  the version root under the strictest
     *                                  ceiling there is
     */
    private function decide(
        SnapshotMount $mount,
        SnapshotVersion $version,
        ?string $mountPath,
        ReaderContext $reader,
    ): AccessDecision {
        return $this->gate->authorise(
            mount: $mount,
            version: $version,
            language: $version->language,
            path: $mountPath ?? '',
            surface: AccessSurface::Proxy,
            componentCeiling: ComponentCeiling::of($mountPath === null || $version->publishedManifestId === null
                ? AccessLevel::Restricted
                : $this->manifests->ceilingFor($version->publishedManifestId, $mountPath)),
            reader: $reader,
        );
    }

    /**
     * The decision's own status and headers, as the document proxy answers.
     *
     * The body is empty, which is §8.12.24's rule for every refusal that is
     * not a plain 404.
     */
    private function refused(AccessDecision $decision, SnapshotMount $mount, SnapshotVersion $version): Response
    {
        /*
         * 🛑 A refusal of something whose existence is private is this
         * endpoint's own absence, byte for byte (§8.12.23, RM-390), as
         * `/_/composition`'s is (RM-260). An unknown host gets that absence, so
         * a refusal that named its reason would tell an anonymous caller which
         * private projects exist.
         */
        if ($decision->status === 404 && ! PublicExistence::of($mount, $version)) {
            return $this->notFound();
        }

        return response('', $decision->status, [
            ...CachePolicy::forReaderData()->headers(),
            'X-Content-Type-Options' => 'nosniff',
            RejectNonCanonicalPath::RESOLVER_HEADER => 'access.'.$decision->reason->value,
            ...ReaderGate::headers($decision),
        ]);
    }

    /** Private, like the refusal it stands in for (§9.3.2). */
    private function notFound(): JsonResponse
    {
        return response()->json(['error' => 'not_found'], 404, [
            ...CachePolicy::forReaderData()->headers(),
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
