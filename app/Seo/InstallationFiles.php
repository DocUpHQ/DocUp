<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Seo;

use App\Serving\CachePolicy;
use App\Serving\CanonicalLocations;
use App\Support\Origins;

/**
 * The bodies and headers of §8.2.7's two generated files, and the apex URL
 * they both need.
 *
 * **Why this exists rather than living on the controllers.** §8.2.7's index,
 * its `robots.txt` and its `sitemap.xml` are three endpoints, and the
 * architecture preset requires a controller to be a single action — so they
 * are three controllers, and three copies of "which apex, with what headers"
 * is three places for the answer to drift. One of those copies getting the
 * cache posture wrong is how a session-bearing response becomes publicly
 * cacheable.
 */
final readonly class InstallationFiles
{
    /** @param  PublicProjectIndex  $index  the visibility-filtered project index (§8.2.7) */
    public function __construct(private PublicProjectIndex $index) {}

    /**
     * §8.2.7's `robots.txt` for the documentation apex.
     *
     * Rendered by {@see RobotsTxt} rather than written here, so the apex says
     * `Disallow: /_/` and offers its sitemap in exactly the form every project
     * mount already uses. §8.11.6's file and this one are the same file at
     * different scopes, and a second renderer would drift from the first.
     */
    public function robots(): string
    {
        return RobotsTxt::render(indexable: true, sitemapUrl: $this->apexUrl().'sitemap.xml');
    }

    /**
     * 🛑 `Disallow: /` for a host with nothing a crawler should have.
     *
     * The dashboard and the bare preview apex both get this. It matters more
     * than it looks: **an absent `robots.txt` means "crawl everything"**, so a
     * 404 here is not the neutral outcome — it is the permissive one, given by
     * accident. `GeneratedFileController` makes the same point for a mount
     * that has never published.
     */
    public function disallow(): string
    {
        return RobotsTxt::render(indexable: false, sitemapUrl: null);
    }

    /**
     * One URL per publicly-existing project.
     *
     * 🛑 The **canonical** URL of each, which is what makes this a sitemap
     * rather than a list of aliases. §8.10.2 has every verified host answering
     * 200, so the same documentation is genuinely reachable at several
     * hostnames; publishing any of them but the canonical one is the duplicate
     * content §8.11.6 spends its whole docblock on.
     *
     * No `lastmod`. The honest value would be the project's newest publish
     * time, and a crawler reading a `lastmod` that moved re-fetches the URLs
     * in this sitemap — so one project publishing would invite a crawl of
     * every other project on the installation. Omitted beats wrong.
     */
    public function sitemap(): string
    {
        return Sitemap::render(array_map(
            static fn (PublicProjectEntry $entry): SitemapEntry => new SitemapEntry($entry->url),
            $this->index->entries(),
        ));
    }

    /**
     * The documentation apex as an absolute URL with a trailing slash.
     *
     * Always `https`, for the reason {@see CanonicalLocations}
     * gives: §8.10.5 makes TLS mandatory on every serving host, so there is no
     * `http` canonical URL — and a scheme read from the request would let a
     * misconfigured proxy publish one.
     */
    public function apexUrl(): string
    {
        $apex = config('docup.origins.docs');

        /*
         * 🛑 An empty apex is a misconfiguration, not a URL to improvise
         * around. {@see \App\Support\Origins::assert()} refuses to boot an
         * installation without one, so reaching here with a blank value means
         * the configuration was changed underneath a running process — and a
         * sitemap published with `https:///` as its base would send a crawler
         * at the installation's own serving host as if it were the apex.
         */
        if (! is_string($apex) || $apex === '') {
            throw new \RuntimeException('DOCUP_DOCS_APEX is empty, so §8.2.7 has no apex to publish as canonical');
        }

        return 'https://'.Origins::normalise($apex).'/';
    }

    /**
     * The headers a generated file carries.
     *
     * Publicly cacheable through §9.3.2's one decision point. These two files
     * are the same bytes for every visitor by construction — {@see
     * PublicProjectIndex} takes no principal — and neither is served inside
     * the session middleware, so there is no cookie for a shared cache to
     * hold. The page itself is the case that needs a choice, and
     * `IndexController` makes it.
     *
     * 🛑 Those two controller names are prose rather than `{@see}` tags on
     * purpose: Pint's `fully_qualified_strict_types` turns a tag into an
     * import, and an import of a controller here makes this class fail the
     * Laravel architecture preset — correctly, because `App\Seo` has no
     * business depending on the HTTP layer.
     *
     * @return array<string, string>
     */
    public function headers(string $contentType): array
    {
        return [
            'Content-Type' => $contentType,
            'X-Content-Type-Options' => 'nosniff',
            ...CachePolicy::forInstallationIndex()->headers(),
        ];
    }
}
