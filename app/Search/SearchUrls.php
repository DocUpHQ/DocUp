<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Search;

use App\Serving\CanonicalPath;
use App\Serving\ManifestReader;
use App\Serving\VersionUrl;
use App\Versions\VersioningScheme;

/**
 * 🛑 §8.16.5's URL, computed at query time.
 *
 * > §8.16.5: "Search documents MUST be keyed to `build_id` and a path
 * > **relative to the build**, never to an absolute URL, with result URLs
 * > computed at query time from the manifest's mount table. A reused build is
 * > then indexed **once** and is searchable from every project that mounts it."
 *
 * This class is the second half of that sentence. A hit knows its build and its
 * build-relative path; a {@see ScopeFact} knows which project version mounts
 * that build, at what path, in which language. Putting the two together gives a
 * URL — and because one hit can have several facts, exit criterion 5's reused
 * build produces one result **per mounting project**, each with its own correct
 * URL, out of one document.
 *
 * ## 🛑 The mount path comes from the manifest, every time
 *
 * Not from a column on the scope row. §8.8.3's manifest is the authority for
 * what a version publishes and it is immutable, so `ManifestReader` caches it
 * for ever and the lookup is an array read. Copying the mount path onto a scope
 * row would have been one less join and a second source for one fact: a version
 * that republished with a component moved from `/` to `/api/` would then serve
 * search results pointing at the old path, and the link would 404 while the
 * page existed.
 *
 * ## 🛑 Why the URL is origin-relative, federation included
 *
 * A documentation search answers on the documentation host, so `/en/latest/…`
 * is complete and correct, and it is what §8.15's chrome runtime can follow
 * without knowing anything about domains.
 *
 * §8.16.10's federation might seem to need absolute URLs across hosts. **It
 * does not, and the reason is worth recording because it is what keeps this
 * class simple.**
 * {@see SearchReach} takes its candidate mounts from the request's
 * own routing snapshot — a project this host does not mount has no URL a result
 * could be given — so every project a query can reach is, by construction,
 * mounted on the host the reader is already on. An origin-relative URL is
 * therefore complete for a federated result too; it needs one thing more than a
 * local one, which is the project's own mount prefix on this host, and that
 * arrives on {@see ScopeFact::$mountPrefix}.
 *
 * The rejected alternative was to carry the origin from the collection's
 * routing. It would have meant a second host lookup per result, cross-origin
 * links the chrome runtime cannot follow without CORS, and — the part that
 * decided it — results for projects the reader's host does not serve, whose
 * access was authorised against a snapshot that has nothing to say about them.
 */
final readonly class SearchUrls
{
    /**
     * @param  ManifestReader  $manifests  a version's manifest, and the files it lists
     * @param  SearchHighlighter  $highlighter  the excerpt around a match
     */
    public function __construct(
        private ManifestReader $manifests,
        private SearchHighlighter $highlighter,
    ) {}

    /**
     * Expand engine hits into one candidate per (hit, fact) pair, each with
     * the path its result would link to.
     *
     * 🛑 Not yet results. A candidate's page may be one a path rule withholds
     * from this reader, which {@see SearchScopes::readable()} decides next;
     * only then does {@see self::resultsFor()} build what the reader sees.
     *
     * Ordered by the engine's ordering, and a hit with more than one fact keeps
     * its candidates adjacent — {@see self::resultsFor()} says why both
     * matter. A hit whose build the manifest no longer places yields nothing,
     * for the reason {@see self::hrefFor()} gives.
     *
     * @param  list<DocumentHit>  $hits
     * @return list<SearchCandidate>
     */
    public function candidates(array $hits, AuthorisedScope $scope): array
    {
        $candidates = [];

        foreach ($hits as $hit) {
            foreach ($scope->factsFor($hit->buildId, $hit->buildGeneration) as $fact) {
                $remainder = $this->remainderFor($hit, $fact);

                if ($remainder !== null) {
                    $candidates[] = new SearchCandidate($hit, $fact, $remainder);
                }
            }
        }

        return $candidates;
    }

    /**
     * Turn the candidates a reader may be shown into results, in order.
     *
     * 🛑 Ordered by the engine's ordering, not re-sorted. The engines express
     * relevance differently — an unbounded IDF sum on MySQL, a ranking-rule
     * ordering on Meilisearch — so a sort here would have to invent a
     * comparable number and would silently disagree with one of them. What the
     * shared contract suite asserts is that each engine's **order** is correct;
     * preserving it is this method's whole contribution to that.
     *
     * A hit with more than one fact keeps its neighbours: the two results for
     * one reused section are adjacent, which is what a reader expects from
     * "this page exists in two places".
     *
     * @param  list<SearchCandidate>  $candidates  🛑 only those
     *                                             {@see SearchScopes::readable()}
     *                                             kept
     * @param  int  $limit  applied **after** expansion, because a reused
     *                      build's two URLs are two results and a limit of ten
     *                      must mean ten results rather than ten documents
     * @param  ParsedQuery  $query  what the reader typed, for §17's "result
     *                              highlighting". 🛑 The **parsed** query and
     *                              not the raw string: {@see QueryParser} has
     *                              already dropped control characters and
     *                              capped the term count, so the highlighter
     *                              cannot be handed a megabyte of pattern to
     *                              scan a 200-character window for
     * @return list<SearchResult>
     */
    public function resultsFor(array $candidates, int $limit, ParsedQuery $query): array
    {
        $results = [];

        foreach ($candidates as $candidate) {
            $hit = $candidate->hit;
            $fact = $candidate->fact;
            $title = $hit->title !== '' ? $hit->title : $hit->pageTitle;
            $excerpt = $this->highlighter->excerpt($hit->content, $query);

            $results[] = new SearchResult(
                title: $title,
                /*
                 * 🛑 From the candidate's own remainder — the path that was
                 * decided — rather than computed a second time, so the page
                 * the reader is sent to is the page they were judged for.
                 */
                href: $this->hrefAt($fact, $candidate->remainder, $hit->anchor),
                projectSlug: $fact->projectSlug,
                versionSlug: $fact->versionSlug,
                language: $fact->language,
                pageTitle: $hit->pageTitle,
                headingPath: $hit->headingPath,
                /*
                 * 🛑 Derived from the segments rather than computed beside
                 * them. Two independent calculations of "the excerpt" is
                 * how the plain field and the marked one come to disagree
                 * about what the excerpt says, and the one that is wrong is
                 * whichever the reader is looking at.
                 */
                excerpt: SearchResult::textOf($excerpt),
                excerptSegments: $excerpt,
                titleSegments: $this->highlighter->title($title, $query),
                score: $hit->score,
            );

            if (count($results) >= $limit) {
                return $results;
            }
        }

        return $results;
    }

    /**
     * The URL for one hit under one mount context, or null.
     *
     * Null when the manifest places neither this build nor another with the same
     * page at the same mount — a version that republished without the component, say. Dropping the result is the only
     * honest option: the document exists and is no longer reachable at any URL
     * under this version, so offering a link would offer a 404.
     */
    public function hrefFor(DocumentHit $hit, ScopeFact $fact): ?string
    {
        $remainder = $this->remainderFor($hit, $fact);

        return $remainder === null ? null : $this->hrefAt($fact, $remainder, $hit->anchor);
    }

    /**
     * The version-relative path one hit's URL names under one mount context,
     * or null when the manifest does not place the build.
     *
     * 🛑 This is the string serving hands the gate as the request's remainder
     * when the reader follows the result: the page as a file name, not
     * percent-encoded, no leading slash, in the directory form — which is what lets
     * {@see SearchScopes::readable()} decide the page the way serving will
     * (§8.12.9, C-02).
     */
    public function remainderFor(DocumentHit $hit, ScopeFact $fact): ?string
    {
        $mountPath = $this->mountPathFor($fact, $hit);

        if ($mountPath === null) {
            return null;
        }

        /*
         * The remainder's first layer is the component mount path, from the
         * manifest: where a *component* sits inside the version, which is what
         * a composed version is — §8.7's components mounted under one version.
         */
        $mountPath = trim($mountPath, '/');
        $path = ltrim($hit->path, '/');

        /*
         * 🛑 §8.9.7's directory form, in reverse. The stored path is a **file**
         * — `guide/index.html` — and the URL a reader should land on is the
         * directory, `guide/`, because that is the canonical form the resolver
         * 302s to and the form the generator's own links use. Emitting
         * `guide/index.html` would work and would then be redirected, costing
         * the reader a round trip and making every search result's URL differ
         * from the one in their address bar afterwards.
         */
        return ($mountPath === '' ? '' : $mountPath.'/').self::directory($path);
    }

    /** A page's file as the address a reader lands on: `guide/index.html` is `guide/`. */
    public static function directory(string $path): string
    {
        return (string) preg_replace('#(^|/)index\.html$#', '$1', $path);
    }

    /**
     * The result URL for a remainder under one mount context.
     *
     * 🛑 {@see VersionUrl::path()} writes the part before the page, because
     * §7.3's grammar has more than one form: a project may leave out the
     * language, or the version too, its mount may say otherwise, and it may
     * have a prefix of its own. A link that always named both was a 404 on every
     * such project (RM-470). Three layers of "mount" meet in this URL and they
     * are not the same thing:
     *
     * 1. **The host's mount prefix** ({@see ScopeFact::$mountPrefix}) — where
     *    the *project* sits on this domain. Empty for a project at the root;
     *    `api` for one mounted under `/api/`.
     * 2. **The project's prefix, language and version** — §7.3's grammar proper.
     * 3. **The component mount path**, from the manifest, which
     *    {@see self::remainderFor()} has already put at the head of the
     *    remainder.
     *
     * 🛑 Without layer 1 a `collection:` result points into the **resolved**
     * project's URL space while naming the sibling in its `project` field — a
     * link that 404s where the two projects differ in layout, and one that
     * silently opens the wrong project's page where they do not. Every other
     * field of the result is correct, which is why only an assertion on the
     * URL catches it.
     *
     * @param  string  $remainder  from {@see self::remainderFor()}, a file name
     */
    private function hrefAt(ScopeFact $fact, string $remainder, ?string $anchor): string
    {
        $href = VersionUrl::path(
            pathPrefix: $fact->mountPrefix,
            urlPrefix: $fact->mount?->project->urlPrefix ?? '',
            scheme: $fact->mount?->versioningScheme() ?? VersioningScheme::LangAndVersion->value,
            language: $fact->language,
            slug: $fact->versionSlug,
        ).CanonicalPath::encode($remainder);

        if ($anchor !== null && $anchor !== '') {
            // `/` kept, which RFC 3986 allows in a fragment, so §8.23.8's
            // `op/<operationId>` reads as itself in the address bar.
            $href .= '#'.str_replace('%2F', '/', rawurlencode($anchor));
        }

        return $href;
    }

    /**
     * Where this build is mounted in the version's published manifest.
     *
     * 🛑 The **manifest's** mount table, per §8.16.5. The first mount naming the
     * build wins: a component mounted twice in one version is two paths for one
     * build, and `AuthorisedScope::documentKeys()` has already deduplicated the
     * pair — so offering both paths would mean every result from that component
     * appearing twice, which is noise rather than information. The deterministic
     * first is the mount the manifest lists first, which is the order
     * `Publisher` wrote.
     */
    private function mountPathFor(ScopeFact $fact, DocumentHit $hit): ?string
    {
        if ($fact->manifestId === null) {
            return null;
        }

        $mounts = $this->manifests->mounts($fact->manifestId);

        foreach ($mounts as $mount) {
            if ($mount['build_id'] === $hit->buildId) {
                return $mount['mount_path'];
            }
        }

        /*
         * 🛑 RM-469: the version was published after the index was read, so its
         * manifest names another build. The page is offered where that build
         * still has it, and left out where it does not. The excerpt is then the
         * previous wording until the pass that the publish asked for has run.
         *
         * This decides nothing about access. The scope row's ceiling was asked
         * for the version, and {@see SearchScopes::readable()} asks the live
         * manifest's for the page, so a mount published under a stricter one is
         * refused at once.
         */
        foreach ($mounts as $mount) {
            if ($fact->mountPath !== null
                && $mount['mount_path'] === $fact->mountPath
                && is_string($mount['build_id'])
                && isset($this->manifests->files($mount['build_id'])[BuildFiles::HTML_PREFIX.$hit->path])) {
                return $mount['mount_path'];
            }
        }

        return null;
    }
}
