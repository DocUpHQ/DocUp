<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Serving;

use App\Access\AccessSurface;
use App\Access\ReaderGate;
use App\Auth\Providers\DegradedResponse;
use App\Http\Middleware\RejectNonCanonicalPath;
use App\Http\Responses\ReaderRefusals;
use App\Knowledge\KnowledgePages;
use App\Knowledge\MarkdownAddress;
use App\Readers\ReaderResolver;
use App\Redirects\RedirectEngine;
use App\Redirects\Redirects;
use App\Serving\CachePolicy;
use App\Serving\DocumentationPolicy;
use App\Serving\FileKind;
use App\Serving\ManifestReader;
use App\Serving\Resolver;
use App\Serving\RouteKind;
use App\Serving\RoutingSnapshot;
use App\Serving\RoutingSnapshotLoader;
use App\Serving\TransportSecurity;
use App\Serving\VersionUrl;
use App\Support\HeaderValue;
use App\Support\Uuid;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;

/**
 * §8.24.16's per-page Markdown: `/_/md/<page path>` on a documentation origin.
 *
 * > "Each indexed page's Markdown is served at `/_/md/<page path>`, authorised
 * > exactly as the page, as `text/markdown; charset=utf-8`, and `private,
 * > no-store` unless §9.3.2's three-way check makes it public."
 *
 * 🛑 **Exactly as the page** is the whole requirement, so this follows the
 * document proxy's order step for step, through the same objects: the one
 * {@see Resolver} for the route, the mount and the file; the reader
 * established the same way; the one gate call with the component ceiling
 * (§8.7.7); and every refusal from {@see ReaderRefusals}, the code the page's
 * own refusals come from. A private page's Markdown fetched without
 * credentials is therefore the page's own 404, byte for byte, and the
 * containment self-test fetches one to prove it (§8.12.22).
 *
 * What it does not do, and why:
 *  - It follows no redirect. A forced rule, a shadowed path or a renamed slug
 *    answers 404 here: the Markdown is the page's, and a page that redirects
 *    has none of its own. An operator who retired a page with a forced rule
 *    retired its Markdown too.
 *  - It serves no custom 404 page. A missing page's Markdown is the built-in
 *    concealed 404, which reveals nothing whether or not the page exists.
 *
 * 🛑 §8.24.6: the text comes from `knowledge_sections`, and this is one of the
 * two places PHP serves it. It never reads the artifact store; the
 * architecture test holds it to that.
 */
final class MarkdownController
{
    /**
     * @param  RoutingSnapshotLoader  $snapshots  the host's routing snapshot
     * @param  Resolver  $resolver  §4.3/7's sole resolver
     * @param  ManifestReader  $manifests  the published manifest's mounts and files
     * @param  ReaderGate  $gate  §8.12.21's gate: load the policy, decide, record
     * @param  ReaderResolver  $readers  the reader a request presents
     * @param  Redirects  $redirects  the project's redirect rules
     * @param  RedirectEngine  $engine  evaluates them (§8.11.2)
     * @param  KnowledgePages  $knowledge  the page's Markdown, from the database
     */
    public function __construct(
        private readonly RoutingSnapshotLoader $snapshots,
        private readonly Resolver $resolver,
        private readonly ManifestReader $manifests,
        private readonly ReaderGate $gate,
        private readonly ReaderResolver $readers,
        private readonly Redirects $redirects,
        private readonly RedirectEngine $engine,
        private readonly KnowledgePages $knowledge,
    ) {}

    /** Serve one page's Markdown: resolve the page, authorise it, then read its knowledge sections. */
    public function __invoke(Request $request): Response
    {
        $snapshot = $this->snapshots->load((string) $request->getHost());
        TransportSecurity::remember($request, $snapshot); // §8.10.19, applied on the way out (RM-807, B22-11)

        // §8.10.19's HSTS on every response from this host, as the page gets.
        return TransportSecurity::apply($request, $snapshot, $this->serve($request, $snapshot));
    }

    /** The response for one Markdown request, before the host's HSTS. */
    private function serve(Request $request, RoutingSnapshot $snapshot): Response
    {
        $page = MarkdownAddress::page(RejectNonCanonicalPath::rawPath($request));
        $route = $this->resolver->resolveRoute($snapshot, $page);

        $version = $route->version;
        $mount = $route->mount;

        if ($route->kind !== RouteKind::Resolved || $version === null || $mount === null || $version->publishedManifestId === null) {
            return ReaderRefusals::conceal($request, 'markdown.'.$route->matchedRule, $page);
        }

        $reader = $this->readers->establish($request, $snapshot->domainId, $mount->project, AccessSurface::Proxy);

        if ($reader->isDegraded()) {
            return DegradedResponse::for((string) $reader->degradedBinding, $route->language);
        }

        // 🛑 §12.3's one decision, with the page's five inputs: see DocumentController.
        $decision = $this->gate->authorise(
            mount: $mount,
            version: $version,
            language: $route->language,
            path: $route->remainder,
            surface: AccessSurface::Proxy,
            componentCeiling: $this->manifests->ceilingForPath($version->publishedManifestId, $route->remainder),
            reader: $reader->context,
        );

        if (! $decision->allowed) {
            return ReaderRefusals::refuseAccess($request, $decision, $mount, $version, $route->language);
        }

        $rules = $this->redirects->setFor((string) $mount->project->id, $mount->project->routingEpoch);
        $forced = $this->engine->follow($rules, VersionUrl::within($mount, $page), $route->language, $version->slug, forced: true, scheme: $mount->versioningScheme());
        $shadowed = isset($this->manifests->shadowRedirects($version->publishedManifestId)[$route->remainder]);

        if ($forced !== null || $shadowed) {
            return ReaderRefusals::conceal($request, 'markdown.redirected', $page);
        }

        $match = $this->resolver->resolveMount($this->manifests->mounts($version->publishedManifestId), $route->remainder);

        if ($match === null || $match->buildId === null) {
            return ReaderRefusals::conceal($request, 'markdown.component.no_match', $page);
        }

        $file = $this->resolver->resolveFile($this->manifests->files($match->buildId), $match);

        if ($file->kind === FileKind::Directory) {
            // §8.9.7's slash form, under this prefix.
            return response('', 302, [
                'Location' => HeaderValue::of(MarkdownAddress::for(rtrim($page, '/').'/')),
                ...CachePolicy::forReaderData()->headers(),
                RejectNonCanonicalPath::RESOLVER_HEADER => 'file.directory_redirect',
            ]);
        }

        $knowledge = $file->kind === FileKind::File && $file->key !== null && str_starts_with($file->key, 'html/')
            ? $this->knowledge->page($match->buildId, substr($file->key, strlen('html/')))
            : null;

        if ($knowledge === null) {
            return ReaderRefusals::conceal($request, 'markdown.not_indexed', $page);
        }

        $directives = CachePolicy::decide(
            projectIsPublic: $mount->project->visibility === 'public',
            versionIsPublic: $version->visibility === 'public',
            rulePubliclyCacheable: $decision->rulePubliclyCacheable,
            versionIsPreview: $version->isPreview(),
            cacheTags: CachePolicy::tagsFor(
                mountId: Uuid::toText($mount->id),
                projectId: Uuid::toText($mount->project->id),
                versionId: Uuid::toText($version->id),
                buildId: $match->buildId,
            ),
        );

        // From the build, the page and the extraction that wrote it: any of
        // the three changing changes the text.
        $etag = '"md-'.hash('sha256', $match->buildId."\n".$file->key."\n".$knowledge->generation."\n".$knowledge->extractorVersion).'"';

        $issued = $snapshot->domainId === null ? [] : $this->readers->issue(
            decision: $decision,
            reader: $reader,
            project: $mount->project,
            domainId: $snapshot->domainId,
            versionId: $version->id,
            versionSlug: $version->slug,
            surface: AccessSurface::Proxy,
        );

        $headers = $directives->headers() + ReaderGate::headers($decision) + [
            'ETag' => $etag,
            RejectNonCanonicalPath::RESOLVER_HEADER => 'markdown.served',
        ];

        if (self::matches($request->headers->get('If-None-Match'), $etag)) {
            return self::withCookies(response('', 304, $headers), $issued);
        }

        $headers += [
            'Content-Type' => 'text/markdown; charset=utf-8',
            'Content-Disposition' => 'inline',
            'X-Content-Type-Options' => 'nosniff',
            DocumentationPolicy::HEADER => DocumentationPolicy::for($mount->project->frameAncestors),
        ];

        // The page's HTML is what a search engine indexes; its Markdown is a
        // second copy of it and is never offered as a page of its own.
        $headers['X-Robots-Tag'] = 'noindex';

        // §8.24.17: the page's TDMRep reservation, as the page itself carries it.
        if ($mount->project->tdmReservation) {
            $headers['TDM-Reservation'] = '1';
        }

        return self::withCookies(response($knowledge->markdown, 200, $headers), $issued);
    }

    /** Whether `If-None-Match` names this validator, by RFC 9110's weak comparison. */
    private static function matches(?string $header, string $etag): bool
    {
        if ($header === null || $header === '') {
            return false;
        }

        foreach (explode(',', $header) as $candidate) {
            $candidate = trim($candidate);

            if ($candidate === '*' || preg_replace('/^W\//', '', $candidate) === $etag) {
                return true;
            }
        }

        return false;
    }

    /**
     * §12.4's cookies on a response, the 200 and the 304 alike.
     *
     * @param  list<Cookie>  $cookies
     */
    private static function withCookies(Response $response, array $cookies): Response
    {
        foreach ($cookies as $cookie) {
            $response->headers->setCookie($cookie);
        }

        return $response;
    }
}
