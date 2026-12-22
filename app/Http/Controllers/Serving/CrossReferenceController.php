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
use App\Http\Middleware\RejectNonCanonicalPath;
use App\Readers\ReaderResolver;
use App\Serving\ArtifactHandoff;
use App\Serving\ManifestReader;
use App\Serving\PublicExistence;
use App\Serving\RoutingSnapshotLoader;
use App\Serving\SnapshotMount;
use App\Serving\SnapshotVersion;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 🛑 §8.7.16's cross-component reference namespace.
 *
 * > "Cross-component links MUST resolve at serve time through
 * > `/_/x/{component_key}/{path}` against the published manifest, 302'd and
 * > edge-cacheable. `objects.inv` and a per-component cross-reference map
 * > MUST be served **directly at a stable path with no redirect**, so Sphinx
 * > intersphinx never depends on redirect-following."
 *
 * Two behaviours, and the split is the requirement's. A human-facing link is
 * a **302** to wherever the component is mounted today, because a mount path
 * is a project's decision and can change without any build changing — which
 * is also what makes the redirect cacheable at the edge and invalidated by
 * the routing epoch rather than by a rebuild. An intersphinx inventory is
 * served **directly**, because Sphinx's fetcher does not follow redirects
 * reliably and a tool that breaks on a 302 breaks silently, a year later,
 * in somebody else's build.
 *
 * 🛑 **The version is the project's default, and that is a known limit.**
 * The URL §8.7.16 specifies carries no version segment, and it cannot: a
 * build emits these hrefs, and §8.7.10 forbids project-scoped input —
 * including the version — from entering a build container. So one
 * `/_/x/glossary/terms.html` has to mean one thing, and the only
 * version-independent answer is the default version's composition. §8.7.17's
 * client-side rewrite is what gets a reader of v1 to v1's glossary; this is
 * the no-JavaScript and AI-agent path, and it lands on the default. Recorded
 * as a proposed amendment to §8.7.16 rather than worked around with a
 * `Referer` sniff, which would make the response uncacheable and so break
 * the clause's other half.
 */
final class CrossReferenceController
{
    /**
     * Sphinx's inventory, and DocUp's own map, both served without a redirect.
     *
     * Named here rather than matched by extension so the set is closed: any
     * other path under `/_/x/{key}/` is a document reference and gets the
     * 302.
     */
    private const DIRECT_PATHS = ['objects.inv', '_xref.json'];

    /**
     * Every response from this controller, and see {@see self::redirect()}
     * for why even the 302 carries it.
     */
    private const NO_STORE = 'no-store';

    /**
     * @param  RoutingSnapshotLoader  $snapshots  the host's routing snapshot, the serving path's
     *                                            one database read (§8.9.1)
     * @param  ManifestReader  $manifests  a version's manifest, and the files it lists
     * @param  ArtifactHandoff  $handoff  hands a file's bytes to the edge, never through PHP
     *                                    (§8.9.8)
     * @param  ReaderResolver  $readers  the reader a request presents
     * @param  ReaderGate  $gate  §8.12.21's gate: load the policy, decide, record
     */
    public function __construct(
        private readonly RoutingSnapshotLoader $snapshots,
        private readonly ManifestReader $manifests,
        private readonly ArtifactHandoff $handoff,
        private readonly ReaderResolver $readers,
        private readonly ReaderGate $gate,
    ) {}

    /**
     * Resolve a cross-component link to where the component is mounted now, at serve time
     * (§8.7.16).
     */
    public function __invoke(
        Request $request,
        string $docupHostLabel,
        string $component,
        string $path = '',
    ): Response {
        $snapshot = $this->snapshots->load((string) $request->getHost());

        if (! $snapshot->servable || $snapshot->mounts === []) {
            return $this->notFound();
        }

        $mount = $snapshot->mounts[0];
        $version = $mount->project->defaultVersion();

        if (! $version instanceof SnapshotVersion || $version->publishedManifestId === null) {
            return $this->notFound();
        }

        /*
         * 🛑 **Every answer below is decided by `EffectiveAccess` first (S1-11,
         * CWE-862).** A host check alone says nothing about who may read: an
         * anonymous visitor to a private project's host could download its Sphinx
         * inventory, which lists every documented object and page title, and the
         * map lists every composed component with its mount path and build
         * identifier, and a build identifier opens `/_/provenance/` (S1-12).
         * §8.12.14 allows no path that bypasses a decision.
         *
         * The reader is established on the `proxy` surface: these are pages of
         * the version, and a grant minted while reading it is the right
         * credential here.
         */
        $reader = $this->readers->establish(
            $request,
            $snapshot->domainId,
            $mount->project,
            AccessSurface::Proxy,
        );

        if ($reader->isDegraded()) {
            return DegradedResponse::for((string) $reader->degradedBinding);
        }

        $map = $this->manifests->crossReferences($version->publishedManifestId);
        $entry = $map[strtolower($component)] ?? null;

        if ($entry === null) {
            /*
             * §8.7.16 records an unresolved reference as a publish-time link
             * issue; at request time the honest answer is simply that the
             * component is not part of this version. 404 rather than a
             * redirect to the version root, because §8.9.6's whole argument
             * is that a URL names one document, and sending every typo to
             * the home page is how a broken link becomes invisible.
             *
             * 🛑 But only to a reader who may read the version. Anybody else
             * gets the refusal the version root gives, so a 404 cannot be told
             * apart from a refusal and the component keys of a private project
             * cannot be enumerated one guess at a time.
             */
            $decision = $this->decide($mount, $version, '', '', $reader->context);

            return $decision->allowed ? $this->notFound() : $this->refused($decision, $mount, $version);
        }

        if ($path === '_xref.json') {
            return $this->map($mount, $version, $map, $reader->context);
        }

        /*
         * `objects.inv` and the 302 are both decided on the component's own
         * path. The inventory describes that component's pages, and the redirect
         * says where the component lives, which is itself information about a
         * private project.
         */
        $decision = $this->decide($mount, $version, $entry['mount_path'], $path, $reader->context);

        if (! $decision->allowed) {
            return $this->refused($decision, $mount, $version);
        }

        // `_xref.json` has returned above, so the direct path left is the inventory.
        if (in_array($path, self::DIRECT_PATHS, true)) {
            return $this->inventory($entry);
        }

        return $this->redirect($mount, $version, $entry['mount_path'], $path);
    }

    /**
     * One decision for one component path, through the one gate.
     *
     * The path is version-relative with no leading slash, which is the
     * resolver's `remainder` form, so a policy's `path_patterns` match here
     * exactly as they match the page. The ceiling is the component's own
     * (§8.7.7's fifth conjunct): a `restricted` component inside a public
     * version keeps its inventory to itself.
     */
    private function decide(
        SnapshotMount $mount,
        SnapshotVersion $version,
        string $mountPath,
        string $path,
        ReaderContext $reader,
    ): AccessDecision {
        $relative = implode('/', array_filter([$mountPath, $path], static fn (string $part): bool => $part !== ''));

        return $this->gate->authorise(
            mount: $mount,
            version: $version,
            language: $version->language,
            path: $relative,
            surface: AccessSurface::Proxy,
            componentCeiling: ComponentCeiling::of($this->manifests->ceilingFor((string) $version->publishedManifestId, $mountPath)),
            reader: $reader,
        );
    }

    /**
     * 🛑 The map, filtered to the components this reader may read (S1-11).
     *
     * §14.2 asks that derived surfaces be "generated from the authorised
     * view", so a reader learns of no component whose root they could not
     * open. One decision per component is the precedent the add-ons endpoint
     * set for listing versions: the question is whether this reader may be
     * told the component exists. When the answer is no for every component,
     * the response is the same refusal a private page gives.
     *
     * @param  array<string, array{mount_path: string, build_id: string|null, objects_inv: bool}>  $map
     */
    private function map(SnapshotMount $mount, SnapshotVersion $version, array $map, ReaderContext $reader): Response
    {
        $visible = [];
        $refusal = null;

        foreach ($map as $key => $component) {
            $decision = $this->decide($mount, $version, $component['mount_path'], '', $reader);

            if ($decision->allowed) {
                $visible[$key] = $component;
            } else {
                $refusal ??= $decision;
            }
        }

        if ($visible === [] && $refusal !== null) {
            return $this->refused($refusal, $mount, $version);
        }

        return response()->json(
            ['schema' => 'docup.xref-map/1', 'components' => $visible],
            200,
            ['Cache-Control' => self::NO_STORE, 'X-Content-Type-Options' => 'nosniff'],
        );
    }

    /**
     * A refusal shaped like the document proxy's: the decision's own status
     * (§8.12.23 chooses between 401, 403 and 404, and this class never
     * overrides it), its decision header and, where it may challenge, its
     * `WWW-Authenticate`. A private project's `/_/x/` paths therefore answer
     * exactly as its pages do.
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
            'Cache-Control' => self::NO_STORE,
            'X-Content-Type-Options' => 'nosniff',
            RejectNonCanonicalPath::RESOLVER_HEADER => 'access.'.$decision->reason->value,
            ...ReaderGate::headers($decision),
        ]);
    }

    /**
     * 🛑 The direct half: no redirect, because intersphinx must not need one.
     *
     * `objects.inv` is a build artifact, so it goes through the same §8.9.8
     * handoff every document uses: the application names a path and never
     * reads a byte. Only ever reached after the reader's decision. `_xref.json`
     * is the other direct path, answered by {@see self::map()}.
     *
     * @param  array{mount_path: string, build_id: string|null, objects_inv: bool}  $entry
     */
    private function inventory(array $entry): Response
    {
        if (! $entry['objects_inv'] || $entry['build_id'] === null) {
            return $this->notFound();
        }

        $files = $this->manifests->files($entry['build_id']);
        $file = $files['html/objects.inv'] ?? null;

        if ($file === null) {
            return $this->notFound();
        }

        return $this->handoff->respond(
            $this->manifests->storageKeyFor($entry['build_id'], 'html/objects.inv'),
            [
                /*
                 * `application/octet-stream` rather than the manifest's
                 * guess. `objects.inv` is a zlib-compressed binary behind a
                 * plain-text header, and a type that invited a browser to
                 * render it would hand a reader mojibake — intersphinx reads
                 * bytes and does not care.
                 */
                'Content-Type' => 'application/octet-stream',
                'Cache-Control' => self::NO_STORE,
                'X-Content-Type-Options' => 'nosniff',
                'ETag' => '"'.substr($file['sha256'], 0, 32).'"',
            ],
        );
    }

    /**
     * The 302 half: where this component is mounted in the default version.
     */
    private function redirect(
        SnapshotMount $mount,
        SnapshotVersion $version,
        string $mountPath,
        string $path,
    ): Response {
        $parts = array_values(array_filter([
            $mount->pathPrefix,
            $mount->project->urlPrefix ?? '',
            $mount->versioningScheme() === 'lang_and_version' ? $version->language : '',
            $mount->versioningScheme() === 'single_version' ? '' : $version->slug,
            $mountPath,
            $path,
        ], static fn (string $part): bool => $part !== ''));

        return response('', 302, [
            'Location' => '/'.implode('/', $parts),

            /*
             * 🛑 **`no-store`, and §8.7.16 asks for "edge-cacheable".** The
             * two requirements disagree and §7.3 is the stricter of the
             * two: "Nothing under `/_/` is publicly cacheable", stated
             * without exception and applying to this path by construction.
             *
             * Following §7.3 is also the safe reading: whether a component is
             * mounted on a project is information, and a shared cache holding
             * that answer would hold it for readers who may not be entitled to
             * it. §8.7.16's cacheability would need §7.3 to carve this namespace
             * out explicitly, around the authorisation decision.
             */
            'Cache-Control' => self::NO_STORE,
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function notFound(): Response
    {
        return response('', 404, [
            'Cache-Control' => self::NO_STORE,
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
