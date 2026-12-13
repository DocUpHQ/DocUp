<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Installation;

use App\Branding\CredentialPageBranding;
use App\Seo\InstallationFiles;
use App\Seo\PublicProjectIndex;
use App\Seo\RobotsTxt;
use App\Serving\CacheDirectives;
use App\Serving\CachePolicy;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * 🛑 §8.2.7's visibility-filtered installation landing page.
 *
 * > "The system MUST serve a visibility-filtered project index at the
 * > documentation apex and at the dashboard root for anonymous visitors, with
 * > installation branding, its own `robots.txt` and `sitemap.xml`."
 *
 * **Why the HTML is Blade and not Inertia.** The documentation apex is not the
 * dashboard. Serving an SPA bundle there to render a list of links would put a
 * JavaScript dependency on the one page a crawler and a first-time visitor
 * both arrive at — and §8.2.7 names `sitemap.xml` in the same sentence, so the
 * page is a crawl surface. Server-rendered, no bundle, no hydration.
 *
 * **Why one controller serves two hosts.** §8.2.7 requires the index "at the
 * documentation apex **and** at the dashboard root". Two renderings of one
 * filtered list would be two filters, and the second one is the one that gets
 * a condition wrong. What differs between the hosts is the headers, and
 * {@see self::__invoke()} derives that from the request rather than taking it
 * on trust.
 */
final class IndexController
{
    /**
     * @param  PublicProjectIndex  $index  the visibility-filtered project index (§8.2.7)
     * @param  InstallationFiles  $files  the documentation apex's generated files (§8.2.7)
     */
    public function __construct(
        private readonly PublicProjectIndex $index,
        private readonly InstallationFiles $files,
    ) {}

    /**
     * 🛑 **Two cache postures for one body, and the REQUEST decides — not the
     * route.**
     *
     * At the documentation apex this response is outside the session
     * middleware and is the same bytes for everybody, so it is publicly
     * cacheable through §9.3.2's one decision point. At the dashboard root it
     * is inside the `web` group, which has already started a session and may
     * be about to set a cookie — and a `Set-Cookie` on a publicly cached
     * response is how one visitor's session reaches another.
     *
     * The posture is derived from `hasSession()` and the host rather than
     * passed in as a flag, because a flag is a thing a route can get wrong,
     * and getting it wrong in the permissive direction is the cookie leak
     * above. `hasSession()` is false exactly when `StartSession` did not run,
     * which is exactly when no cookie can be set: it is not a proxy for the
     * property, it IS the property. The host check is there as the second
     * reason, so a future route registering this page inside another group
     * cannot make it publicly cacheable by accident.
     *
     * 🛑 And the dashboard copy is `noindex` in the META TAG as well as the
     * header. The two are read by different things at different times: the
     * header stops the indexing of a page fetched before `robots.txt` was
     * read, and the tag stops the indexing of a page reached through a link
     * that bypassed both. {@see RobotsTxt} makes the same argument
     * for §8.11.6's mounts.
     */
    public function __invoke(Request $request): Response
    {
        $onApex = ! $request->hasSession()
            && $request->getHost() === (string) config('docup.origins.docs');

        $response = response()->view('installation.index', [
            'branding' => CredentialPageBranding::resolve(),
            'entries' => $this->index->entries(),
            'canonical' => $this->files->apexUrl(),
            'indexable' => $onApex,
        ]);

        return $response->withHeaders([
            'X-Content-Type-Options' => 'nosniff',
            ...($onApex
                ? CachePolicy::forInstallationIndex()->headers()
                : ['X-Robots-Tag' => 'noindex', ...CacheDirectives::private()->headers()]),
        ]);
    }
}
