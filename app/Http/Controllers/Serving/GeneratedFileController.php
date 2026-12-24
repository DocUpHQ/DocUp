<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Serving;

use App\Access\ComponentCeiling;
use App\Access\ReaderGate;
use App\Http\Middleware\RejectNonCanonicalPath;
use App\Seo\GeneratedArtifacts;
use App\Seo\GeneratedStore;
use App\Seo\RobotsTxt;
use App\Serving\ArtifactHandoff;
use App\Serving\CachePolicy;
use App\Serving\DocumentationPolicy;
use App\Serving\ManifestReader;
use App\Serving\PublicExistence;
use App\Serving\RoutingSnapshot;
use App\Serving\RoutingSnapshotLoader;
use App\Serving\SnapshotMount;
use App\Serving\SnapshotVersion;
use App\Serving\TransportSecurity;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * §8.11.6's four generated files, at a domain mount's root.
 *
 * 🛑 **Why these need a route of their own at all.** §7.3's grammar is
 * `host → domain_mount(path_prefix) → project → [url_prefix] →
 * {lang}/{version} → component_mount → file`, so every served document sits
 * under a language and a version. `robots.txt` does not: a crawler asks for
 * it at the root of the host and nothing else will do. It is therefore
 * outside the grammar rather than a special case inside it — the same
 * treatment §7.3 gives `/_/` and `/.well-known/`.
 *
 * 🛑 **"A build-shipped file MUST always win."** The clause cannot be
 * satisfied by route ordering here, because a generator's `robots.txt`
 * lands in its output root and is served at `/{lang}/{version}/robots.txt`
 * — a different URL from the one a crawler asks for. So the precedence is
 * an explicit probe: the default version's file manifest is consulted
 * first, and a shipped file is **handed off by the edge** exactly as any
 * other documentation byte is (§4.3/2), not read and echoed by PHP.
 *
 * 🛑 **`X-Robots-Tag: noindex` as well as `Disallow: /`** on every
 * non-canonical mount. Two mechanisms for one intention, read at different
 * moments: the file stops the fetch, the header stops the indexing of a
 * page fetched before the file was read or reached through a link that
 * never consulted it. §8.11.6 asks for both; the redundancy is the
 * requirement.
 */
final class GeneratedFileController
{
    /**
     * @param  RoutingSnapshotLoader  $snapshots  the host's routing snapshot, the serving path's
     *                                            one database read (§8.9.1)
     * @param  ManifestReader  $manifests  a version's manifest, and the files it lists
     * @param  GeneratedStore  $store  the separate store for generated files (§8.11.6)
     * @param  ArtifactHandoff  $handoff  hands a file's bytes to the edge, never through PHP
     *                                    (§8.9.8)
     * @param  DocumentController  $documents  the document proxy a generated file falls back to
     * @param  ReaderGate  $gate  §8.12.21's gate: load the policy, decide, record
     */
    public function __construct(
        private readonly RoutingSnapshotLoader $snapshots,
        private readonly ManifestReader $manifests,
        private readonly GeneratedStore $store,
        private readonly ArtifactHandoff $handoff,
        private readonly DocumentController $documents,
        private readonly ReaderGate $gate,
    ) {}

    /**
     * 🛑 The filename is read **by name** from the route, never positionally.
     *
     * Laravel passes a route's **domain** parameters before its path
     * parameters, so a controller declaring `string $docupGeneratedFile` on a
     * route under `Route::domain('{docupHostLabel}.'.$apex)` receives the
     * **host label** in it. Both groups that register these routes are
     * domain-scoped — the default subdomain and the custom host — so all four
     * generated files would answer `generated.unknown_file` on every host.
     *
     * Tests that drive `GeneratedArtifacts` and the store directly assert
     * bytes that are correct and never ask over HTTP;
     * `tests/Feature/Seo/GeneratedArtifactsTest` does, on both host shapes.
     */
    public function __invoke(Request $request): Response
    {
        $snapshot = $this->snapshots->load((string) $request->getHost());

        // §8.10.19's HSTS on every response from this host (RM-205): {@see TransportSecurity}.
        return TransportSecurity::apply($request, $snapshot, $this->serve($request, $snapshot));
    }

    /** One generated-file request, before the host's HSTS. */
    private function serve(Request $request, RoutingSnapshot $snapshot): Response
    {
        $file = (string) $request->route('docupGeneratedFile');

        if (! in_array($file, GeneratedStore::FILES, true)) {
            return $this->absent('generated.unknown_file');
        }
        $path = RejectNonCanonicalPath::rawPath($request);

        /*
         * The mount is matched on the path prefix alone — there is no
         * version in this URL to resolve — so `/docs/robots.txt` belongs to
         * the `/docs` mount and `/robots.txt` on the same host belongs to
         * whatever is at the root. §8.11.6's "per domain mount" is this
         * line.
         */
        $mount = $this->mountFor($snapshot, $path, $file);

        if ($mount === null) {
            /*
             * 🛑 The prefix names no mount, so this is **not** a generated
             * file at all — it is a documentation path that happens to end
             * in one of the four names, such as
             * `/en/v1/sitemap.xml` shipped by a generator. The route
             * pattern could not tell, because mount prefixes are rows.
             *
             * Delegated rather than 404'd, and that is the difference
             * between this route being a feature and being a hole: a 404
             * here would make these four filenames unservable from any
             * build, for every project, for ever.
             */
            return $this->documents->__invoke($request);
        }

        /*
         * 🛑 §8.12.21, §8.12.23, RM-390: where nothing's existence is public,
         * these files do not exist either. Filtering their links to the
         * anonymous view is not enough, because `llms.txt` is headed with the
         * project's name, and a 200 on any of the four says that a project is
         * at this address when its pages say that nothing is.
         *
         * `robots.txt` too, although a 404 there means "crawl everything":
         * everything here is a 404. A crawler that knew the pages from before
         * the project was made private has to be let in to learn that they are
         * gone, which `Disallow: /` would stop.
         *
         * Delegated, so the answer is the document path's one concealed 404
         * and not a copy of it that could drift.
         */
        if (! PublicExistence::onMount($mount)) {
            return $this->documents->__invoke($request);
        }

        $shipped = $this->buildShippedKey($mount, $file);

        if ($shipped !== null) {
            return $this->handoff->respond($shipped, [
                // 🛑 Named, as DocUp's own copy is (RM-624): left out, the framework labels it text/html.
                'Content-Type' => self::contentTypeOf($file),
                RejectNonCanonicalPath::RESOLVER_HEADER => 'generated.build_shipped',
                'X-Content-Type-Options' => 'nosniff',
                // 🛑 §8.14.15's CSP, as on every file of the build (RM-807, B22-7).
                DocumentationPolicy::HEADER => DocumentationPolicy::for($mount->project->frameAncestors),
                ...$this->noindex($mount),
                ...CachePolicy::forAbsence(
                    projectIsPublic: $mount->project->visibility === 'public',
                    versionIsPublic: true,
                )->headers(),
            ]);
        }

        /*
         * 🛑 §8.12.21, RM-243: DocUp's copy is served only while it is still
         * the authorised view. A project made members-only, a version made
         * private or a new path rule moves `authz_epoch`, and until the
         * rebuild that follows has finished, the copy built before it lists
         * pages an anonymous reader may no longer read. Refused, not served
         * stale: `robots.txt` falls back to its default, without a `Sitemap:`
         * line, and the other three answer as absent.
         */
        if (! $mount->generatedFilesAreCurrent()) {
            if ($file === 'robots.txt') {
                return $this->text(RobotsTxt::render($mount->isIndexable, null), $file, $mount, 'generated.stale');
            }

            return $this->absent('generated.stale');
        }

        $contents = $this->store->get((string) $mount->id, $mount->generatedRevision, $file);

        if ($contents === null) {
            /*
             * 🛑 `robots.txt` is the one file whose absence must be
             * answered rather than reported, because a 404 means "crawl
             * everything". A mount that has never published has no
             * generated set, and so does a serving alias added since the
             * last publish — so the default is computed from the mount's
             * own `is_indexable`, which §8.10.2 derives from the mode and
             * the routing snapshot already carries.
             */
            if ($file === 'robots.txt') {
                return $this->text(
                    RobotsTxt::render($mount->isIndexable, null),
                    $file,
                    $mount,
                    'generated.default_robots',
                );
            }

            return $this->absent('generated.not_written');
        }

        return $this->text($contents, $file, $mount, 'generated.store');
    }

    /**
     * The storage key of a build-shipped copy, or null.
     *
     * 🛑 The **default version's** build, and only the mount's primary
     * component. A generator ships one `robots.txt` for its own output; a
     * composed project with four components could ship four, and picking
     * among them would be DocUp inventing a precedence nobody asked for.
     * The primary mount is the project's own root (§8.7.6 makes it the one
     * that owns `/`), so its copy is the project's answer.
     *
     * 🛑 **And only when an anonymous reader may read that component (L-10,
     * §8.12.14, §8.12.21).** These routes come before the document controller,
     * so nothing else decides for them: without this, a private MkDocs
     * project's `/sitemap.xml` lists every page URL to anyone, and an llms
     * plugin's `/llms-full.txt` gives anyone the full text. The question is the
     * one {@see GeneratedArtifacts} asks of DocUp's own copy, plus the
     * component's §8.7.7 ceiling, because the shipped bytes are that
     * component's. When the answer is no, the caller falls back to DocUp's
     * copy, which is already filtered to the anonymous view. An authorised
     * reader still reaches the build's own file through the document path,
     * at `/{lang}/{version}/sitemap.xml`, where the reader is decided on.
     * The answer is the same for every reader, so the response stays
     * reader-independent and its cache directive stays honest.
     *
     * The default version is the servable one, as the empty-path redirect
     * finds it: an inactive version's shipped file is no more served here
     * than its pages are.
     */
    private function buildShippedKey(SnapshotMount $mount, string $file): ?string
    {
        $version = $mount->defaultVersion();

        if (! $version instanceof SnapshotVersion || $version->publishedManifestId === null) {
            return null;
        }

        /*
         * 🛑 Under `html/`, which is where a build's file is (RM-204
         * P38-F1). Every manifest entry sits under one of §8.4.5's format
         * directories and the ingestor refuses a top-level one, so a bare
         * `sitemap.xml` can never be found in a build, and DocUp's own copy
         * would always win, against §8.11.6. The HTML
         * tree is the one a generator writes these files into: MkDocs puts
         * `sitemap.xml` beside `index.html`, as Sphinx and the llms plugins do.
         */
        $shipped = 'html/'.$file;

        foreach ($this->manifests->mounts($version->publishedManifestId) as $componentMount) {
            if ($componentMount['build_id'] === null || ! $componentMount['is_primary']) {
                continue;
            }

            if (! isset($this->manifests->files($componentMount['build_id'])[$shipped])) {
                continue;
            }

            if (! $this->anonymousMayRead($mount, $version, $componentMount['mount_path'])) {
                return null;
            }

            return $this->manifests->storageKeyFor($componentMount['build_id'], $shipped);
        }

        return null;
    }

    /**
     * 🛑 The decision, through the one gate and never re-derived here.
     *
     * Unlogged, for the reason {@see ReaderGate::anonymousMayRead()} gives:
     * the question is about the anonymous view, whoever is asking, and §20.3's
     * log records decisions about the reader who asked.
     */
    private function anonymousMayRead(SnapshotMount $mount, SnapshotVersion $version, string $mountPath): bool
    {
        return $this->gate->anonymousMayRead(
            projectId: $mount->project->id,
            projectVisibility: $mount->project->visibility,
            versionVisibility: $version->visibility,
            mountExposure: $mount->mountExposure,
            versionSlug: $version->slug,
            authzEpoch: $mount->project->authzEpoch,
            language: $version->language,
            componentCeiling: ComponentCeiling::of($this->manifests->ceilingFor((string) $version->publishedManifestId, $mountPath)),
        );
    }

    /**
     * The mount whose root this file is, or null when the path is not a mount root.
     *
     * 🛑 Matched exactly as the resolver's first step matches a domain mount,
     * by {@see RoutingSnapshot::matchFor()}: the longest stored prefix on a
     * segment boundary of the path without its leading slash. This used to
     * compare the raw path's `/docs` with the stored `docs`, which never
     * matched, so a prefixed mount's four files all went to the document path
     * and answered 404 (RM-259). Only the root mount, whose prefix is empty,
     * worked.
     *
     * The file has to be the whole remainder. `/en/v1/sitemap.xml` on a root
     * mount leaves `en/v1/sitemap.xml`, which is a build's file at its own
     * URL and belongs to the document path.
     *
     * A redirect-mode mount has no files of its own (§8.10.2). Its requests
     * go to the document path too, which answers them with the mount's 301,
     * as it answers its pages.
     */
    private function mountFor(RoutingSnapshot $snapshot, string $path, string $file): ?SnapshotMount
    {
        $match = $snapshot->matchFor($path);

        if ($match === null || $match->remainder !== $file || $match->mount->mode === 'redirect') {
            return null;
        }

        return $match->mount;
    }

    /** @return array<string, string> */
    private function noindex(SnapshotMount $mount): array
    {
        return $mount->isIndexable ? [] : ['X-Robots-Tag' => 'noindex'];
    }

    /** One of the four names' media type, for the build's copy and DocUp's alike. */
    private static function contentTypeOf(string $file): string
    {
        return $file === 'sitemap.xml' ? 'application/xml; charset=utf-8' : 'text/plain; charset=utf-8';
    }

    private function text(string $contents, string $file, SnapshotMount $mount, string $rule): Response
    {
        return response($contents, 200, [
            'Content-Type' => self::contentTypeOf($file),
            RejectNonCanonicalPath::RESOLVER_HEADER => $rule,
            'X-Content-Type-Options' => 'nosniff',
            ...$this->noindex($mount),
            ...CachePolicy::forAbsence(
                projectIsPublic: $mount->project->visibility === 'public',
                versionIsPublic: true,
            )->headers(),
        ]);
    }

    private function absent(string $rule): Response
    {
        return response('', 404, [
            RejectNonCanonicalPath::RESOLVER_HEADER => $rule,
            'X-Content-Type-Options' => 'nosniff',
            ...CachePolicy::forAbsence()->headers(),
        ]);
    }
}
