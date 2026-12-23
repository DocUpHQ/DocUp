<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Versions;

use App\Models\ProjectVersion;
use App\Serving\ManifestReader;
use App\Serving\Resolver;

/**
 * §8.6.11: does this page exist in that version?
 *
 * > "The system MUST answer **cross-version page existence**: when a reader
 * > switches version and the page is absent, the flyout MUST say so from the
 * > per-build file manifest rather than delivering a bare 404. The manifest
 * > makes a better answer here than Read the Docs can give."
 *
 * 🛑 **Answered from the manifest, never by fetching the file.** The
 * manifest is already loaded and cached for the version being served, and
 * the whole value of the answer is that it is available *before* the reader
 * clicks — a flyout that probed each version with a HEAD request would make
 * switching version cost one request per version in the list, on every page
 * load, to answer a question nobody has asked yet.
 *
 * 🛑 **A version with nothing published answers `false`, not "unknown".** The
 * three-state answer is tempting and wrong: a flyout showing "may or may not
 * exist" has told the reader nothing, and the honest statement about a
 * version with no manifest is that the page is not there — because it is
 * not.
 */
final readonly class PageExistence
{
    /** @param  ManifestReader  $manifests  a version's manifest, and the files it lists */
    /**
     * @param  ManifestReader  $manifests  a version's mounts and each build's files
     * @param  Resolver  $resolver  the one mount matcher (§4.3/7)
     */
    public function __construct(private ManifestReader $manifests, private Resolver $resolver) {}

    /**
     * 🛑 The manifest path §8.9.7 maps a request path inside a version to.
     *
     * > §8.9.7: "a directory path MUST resolve `index.html` and 302 to the slash
     * > form."
     *
     * So `guide/` and `''` are directories and resolve `index.html`, while
     * `guide.html` is a file and resolves itself. {@see Resolver::resolveFile()}
     * is where that rule is applied on the serving path and is 🛑 **frozen at
     * Phase 04** (§17.4), so this is a second site for the same two-line rule —
     * taken deliberately rather than by touching the freeze, and
     * `PageExistenceTest::test_the_key_it_looks_up_is_the_key_the_resolver_serves()`
     * asserts the two agree for both forms.
     *
     * §8.6.11's answer is only as good as the key it looks up: asking the
     * manifest for `html/guide/` finds nothing in a tree that holds
     * `html/guide/index.html`, so without this every directory URL would
     * report the page as absent in every other version and the flyout would
     * send readers to the version root. `Tests\Feature\Addons\ExitCriteriaTest`
     * covers it.
     *
     * @param  string  $within  the path inside the version, as the resolver
     *                          leaves it: `''` for the version root
     */
    public static function manifestPathFor(string $within): string
    {
        return $within === '' || str_ends_with($within, '/')
            ? 'html/'.$within.'index.html'
            : 'html/'.$within;
    }

    /**
     * Which of these versions hold this page.
     *
     * The key is the version's id as hex, because a caller rendering a
     * flyout has versions in hand and needs to look the answer up per row.
     *
     * @param  list<ProjectVersion>  $versions
     * @param  string  $manifestPath  e.g. `html/guide/index.html`
     * @return array<string, bool>
     */
    public function across(array $versions, string $manifestPath): array
    {
        $answers = [];

        foreach ($versions as $version) {
            $answers[bin2hex($version->id)] = $this->inVersion($version, $manifestPath);
        }

        return $answers;
    }

    /**
     * Does this version hold the page?
     *
     * @param  string  $manifestPath  the path as the file manifest stores it
     */
    public function inVersion(ProjectVersion $version, string $manifestPath): bool
    {
        return $this->inManifest($version->published_manifest_id, $manifestPath);
    }

    /**
     * Does the published manifest hold the page? The same answer as
     * {@see inVersion()}, for a caller holding a routing snapshot rather than
     * a model (the analytics beacon, RM-620).
     *
     * @param  string|null  $manifestId  the version's published manifest, raw 16 bytes
     * @param  string  $manifestPath  the path as the file manifest stores it
     */
    public function inManifest(?string $manifestId, string $manifestPath): bool
    {
        if ($manifestId === null || ! str_starts_with($manifestPath, 'html/')) {
            return false;
        }

        /*
         * 🛑 Through the version's own mounts (RM-560, §8.6.11). A page under
         * a component mounted at `guide` is `html/x/index.html` in that
         * component's build, not `html/guide/x/index.html`, so asking every
         * build for the version's path said the page was absent, and a page
         * only at `/guide/x/` was reported present at `/x/`. The one mount
         * matcher picks the build that answers, as serving does.
         */
        $match = $this->resolver->resolveMount(
            $this->manifests->mounts($manifestId),
            substr($manifestPath, strlen('html/')),
        );

        if ($match === null || ! is_string($match->buildId) || $match->buildId === '') {
            return false;
        }

        return array_key_exists('html/'.$match->within, $this->manifests->files($match->buildId));
    }

    /**
     * The nearest existing page, for a reader switching version.
     *
     * 🛑 Walks UP the path rather than guessing sideways. A reader on
     * `/v2/guide/auth/tokens/` switching to `v1` is better served by
     * `/v1/guide/auth/` than by a 404 — and emphatically not by a search
     * result or a similarly-named page, which is the "helpful" behaviour
     * that sends somebody to documentation for a different feature without
     * telling them.
     *
     * Returns null when even the version's root is absent, which is the
     * honest answer for a version with nothing published.
     *
     * @param  string  $manifestPath  e.g. `html/guide/auth/tokens/index.html`
     */
    public function nearestIn(ProjectVersion $version, string $manifestPath): ?string
    {
        if ($this->inVersion($version, $manifestPath)) {
            return $manifestPath;
        }

        // `html/a/b/index.html` → `html/a/index.html` → `html/index.html`.
        $leaf = basename($manifestPath);
        $segments = explode('/', trim(dirname($manifestPath), '/'));

        while (count($segments) > 1) {
            array_pop($segments);
            $candidate = implode('/', $segments).'/'.$leaf;

            if ($this->inVersion($version, $candidate)) {
                return $candidate;
            }
        }

        $root = $segments[0].'/'.$leaf;

        return $this->inVersion($version, $root) ? $root : null;
    }
}
