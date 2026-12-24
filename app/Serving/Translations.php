<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Serving;

/**
 * Where a page exists across §8.6.12's translation group.
 *
 * 🛑 **One walk, two consumers, and that is why they are in one class.**
 * §8.11.6's `hreflang` set and §8.6.13's notification banner ask the same
 * question — *which languages hold this page?* — and answer it in opposite
 * directions: hreflang annotates the languages that have it, the banner names
 * them when the requested one does not. Two implementations of one question
 * would eventually annotate a page the banner had just called missing.
 *
 * 🛑 **Existence is read through the component mount, not from the path.**
 * A composed version (§8.7) serves `/reference/api.html` from a build whose
 * own manifest key is `html/api.html`, because the component mount's prefix is
 * the version's and not the build's. So the sibling's mounts are matched
 * exactly as the serving path matches the request's — anything else reports
 * every composed page as untranslated.
 */
final readonly class Translations
{
    /**
     * @param  ManifestReader  $manifests  which languages carry the page
     * @param  Resolver  $resolver  the one mount matcher (§4.3/7)
     */
    public function __construct(
        private ManifestReader $manifests,
        private Resolver $resolver,
    ) {}

    /**
     * The languages of this page, on the project's canonical mount.
     *
     * `$within` is the path inside the version, as the resolver left it — so
     * `''` is the version root and the directory rules below match
     * {@see Resolver::resolveFile()}'s.
     *
     * Returns an empty list when the version is not part of a translation
     * group: §8.6.12 makes the group the only thing that says two versions are
     * the same documentation, and a project with one language has no
     * alternates to annotate rather than one alternate that is itself.
     *
     * ## 🛑 `$admits` decides every sibling but this one, and it is required
     *
     * A translation group joins versions whatever their visibility, so a
     * members-only `ja/v1` and a public `en/v1` are one group. Unfiltered,
     * every public English page would name the Japanese edition (RM-242): in
     * `hreflang`, to every reader and every cache, and in the untranslated
     * banner, by URL. Which siblings may be named depends on who will read the
     * answer, and only the caller knows that — a publicly cacheable response
     * reaches everybody, a private one reaches its reader — so the caller
     * decides, and it cannot forget to: there is no default.
     *
     * The version being served is not asked. Its request was decided before
     * this list was built, and a second answer could only disagree with it.
     *
     * @param  \Closure(SnapshotVersion, string): bool  $admits  whether this
     *                                                           sibling's copy
     *                                                           of the page at
     *                                                           `$within` may be
     *                                                           named
     * @return list<array{language: string, path: string}>
     */
    public function pagesFor(
        SnapshotProject $project,
        SnapshotVersion $version,
        string $within,
        CanonicalLocation $location,
        \Closure $admits,
    ): array {
        $siblings = $project->translationsOf($version);

        if (count($siblings) < 2) {
            return [];
        }

        $mount = $location->mountFor($project);
        $scheme = $project->versioningScheme;
        $pages = [];

        foreach ($siblings as $sibling) {
            if (! $this->holdsPage($sibling, $within)) {
                continue;
            }

            if ($sibling->id !== $version->id && ! $admits($sibling, $within)) {
                continue;
            }

            $pages[] = [
                'language' => $sibling->language,
                'path' => VersionUrl::document($mount, $scheme, $sibling, $within),
            ];
        }

        return $pages;
    }

    /**
     * Every language this project publishes that the caller admits, with that
     * language's landing page on the canonical mount: the flyout's language
     * switcher.
     *
     * A version root always exists for a servable version — §8.4.5 makes
     * `html/index.html` mandatory — so this needs no existence check and costs
     * no manifest read.
     *
     * 🛑 `$admits` is required, as it is for {@see self::pagesFor()}. A list of
     * every servable version's language, asked of nobody, named private
     * versions to anybody (S2-08, RM-797 B09-13).
     *
     * @param  \Closure(SnapshotVersion): bool  $admits  whether this version may be named
     * @return list<array{language: string, href: string}>
     */
    public function languageRoots(SnapshotProject $project, CanonicalLocation $location, \Closure $admits): array
    {
        $mount = $location->mountFor($project);
        $scheme = $project->versioningScheme;
        $default = $project->defaultVersion();

        /*
         * 🛑 The default version's **translation group** first, and only then
         * whatever else that language has. A switcher that offered the first
         * servable row per language would send a reader on `/en/v3/` to
         * `/ja/v1/` because `v1` happened to sort first — which looks like a
         * language switch and is a version downgrade, and the reader has no
         * way to tell. §8.6.12's group is the only thing that says two
         * versions are the same documentation.
         */
        $preferred = $default === null ? [] : $this->byLanguage($project->translationsOf($default), $admits);
        $fallback = $this->byLanguage($project->versions, $admits);

        $roots = [];

        foreach ($preferred + $fallback as $language => $version) {
            $roots[] = [
                'language' => $language,
                'href' => $location->origin.VersionUrl::root($mount, $scheme, $version),
            ];
        }

        usort($roots, static fn (array $a, array $b): int => strcmp($a['language'], $b['language']));

        return $roots;
    }

    /**
     * The first servable version of each language, keyed by language.
     *
     * @param  list<SnapshotVersion>  $versions
     * @param  \Closure(SnapshotVersion): bool  $admits
     * @return array<string, SnapshotVersion>
     */
    private function byLanguage(array $versions, \Closure $admits): array
    {
        $found = [];

        foreach ($versions as $version) {
            if ($version->isServable() && ! isset($found[$version->language]) && $admits($version)) {
                $found[$version->language] = $version;
            }
        }

        return $found;
    }

    /**
     * Does this version serve this page?
     *
     * Answered from the file manifest, never by fetching the file — the
     * manifest is immutable and cached (§8.8.3), and the value of the answer
     * is that it is available before anybody asks for the bytes.
     */
    private function holdsPage(SnapshotVersion $version, string $within): bool
    {
        if ($version->publishedManifestId === null) {
            return false;
        }

        $match = $this->resolver->resolveMount(
            $this->manifests->mounts($version->publishedManifestId),
            $within,
        );

        if ($match === null || $match->buildId === null) {
            return false;
        }

        $files = $this->manifests->files($match->buildId);

        /*
         * The two forms {@see Resolver::resolveFile()} serves, and no others.
         * A path with no trailing slash that names a directory redirects
         * there rather than serving, and a redirect is not a page: offering
         * it as a translation would annotate one URL and deliver another.
         */
        $key = $match->within === '' || str_ends_with($match->within, '/')
            ? 'html/'.$match->within.'index.html'
            : 'html/'.$match->within;

        return array_key_exists($key, $files);
    }
}
