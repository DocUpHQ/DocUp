<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Mcp;

use App\Exceptions\McpError;
use App\Knowledge\KnowledgePages;
use App\Serving\FileKind;
use App\Serving\ManifestReader;
use App\Serving\Resolver;
use App\Serving\RouteKind;
use App\Serving\RoutingSnapshotLoader;
use App\Serving\SnapshotVersion;
use App\Support\Uuid;
use Illuminate\Support\Facades\DB;

/**
 * 🛑 §8.24.5's `fetch` and `resources/read`: one document, located, decided
 * and read — or "not found", and only ever that.
 *
 * A target is a search result's id or a resource URI
 * (`docup://<organisation>/<project>/<language>/<version>/<path>#<anchor>`),
 * or a canonical documentation URL of this organisation. "A URL that is not
 * one of the organisation's documentation URLs is 'not found'; nothing is
 * fetched." Nothing is: a URL is only ever matched against the hosts this
 * organisation's exposed projects are served on, and resolved through the one
 * {@see Resolver} as a reader's request to that host would be (§4.3/7).
 *
 * 🛑 Every refusal is {@see McpError::notFound()}: a project that does not
 * exist, one that is not exposed, a version or page that does not exist, a
 * page this reader may not read, a page with no Markdown. One code, one
 * message, from one place (§8.24.7, §8.12.23).
 */
final readonly class AgentDocuments
{
    /**
     * @param  AgentProjects  $projects  the projects the call may ask about
     * @param  AgentGate  $gate  the per-item decision
     * @param  RoutingSnapshotLoader  $snapshots  a host's routing snapshot
     * @param  Resolver  $resolver  §4.3/7's sole resolver
     * @param  ManifestReader  $manifests  a version's mounts and files
     * @param  KnowledgePages  $knowledge  the Markdown, from the database
     */
    public function __construct(
        private AgentProjects $projects,
        private AgentGate $gate,
        private RoutingSnapshotLoader $snapshots,
        private Resolver $resolver,
        private ManifestReader $manifests,
        private KnowledgePages $knowledge,
    ) {}

    /**
     * Locate and authorise one document.
     *
     * @throws McpError the one "not found", whatever stopped it
     */
    public function locate(McpCall $call, string $target): AgentDocument
    {
        $target = trim($target);

        $located = str_starts_with($target, 'docup://')
            ? $this->fromUri($call, $target)
            : (preg_match('#^https?://#i', $target) === 1 ? $this->fromUrl($call, $target) : null);

        if ($located === null) {
            throw McpError::notFound();
        }

        [$project, $version, $within, $anchor] = $located;

        // 🛑 §8.24.7: decided first, as the page is decided before its mount is matched.
        if (! $this->gate->mayRead($project, $version, $within)) {
            throw McpError::notFound();
        }

        $file = $this->file($version, $within);

        if ($file === null) {
            throw McpError::notFound();
        }

        return new AgentDocument($project, $version, $file[2], $anchor, $file[0], $file[1]);
    }

    /**
     * The document's Markdown: the section its anchor names, or the page.
     *
     * @throws McpError when the build holds no Markdown for it
     */
    public function markdown(AgentDocument $document): string
    {
        $markdown = $document->anchor === null
            ? $this->knowledge->page($document->buildId, $document->path)?->markdown
            : $this->knowledge->section($document->buildId, $document->path, $document->anchor);

        if ($markdown === null || $markdown === '') {
            throw McpError::notFound();
        }

        return $markdown;
    }

    /**
     * §8.24.5's citation: "canonical URL, project, version, commit and build time".
     *
     * @return array{url: string, project: string, version: string, language: string, commit: string|null, built_at: string|null}
     */
    public function citation(AgentDocument $document): array
    {
        $build = DB::table('builds')
            ->where('id', Uuid::tryToBytes($document->buildId) ?? str_repeat("\xff", 16))
            ->first(['commit_sha', 'finished_at', 'created_at']);

        $builtAt = $build === null ? null : ($build->finished_at ?? $build->created_at);

        return [
            'url' => $document->url(),
            'project' => $document->project->slug(),
            'version' => $document->version->slug,
            'language' => $document->version->language,
            'commit' => $build !== null && is_string($build->commit_sha) ? $build->commit_sha : null,
            'built_at' => is_string($builtAt) ? date(DATE_ATOM, (int) strtotime($builtAt.' UTC')) : null,
        ];
    }

    /**
     * A resource URI or search id: `docup://<organisation>/<project>/<language>/<version>/<path>#<anchor>`.
     *
     * @return array{0: AgentProject, 1: SnapshotVersion, 2: string, 3: string|null}|null
     */
    private function fromUri(McpCall $call, string $uri): ?array
    {
        $parts = parse_url($uri);

        if (! is_array($parts) || ($parts['host'] ?? '') !== (string) $call->organisation->slug) {
            return null;
        }

        $segments = explode('/', ltrim(rawurldecode($parts['path'] ?? ''), '/'), 4);

        if (count($segments) < 3) {
            return null;
        }

        [$projectSlug, $language, $versionSlug] = $segments;
        $project = $this->projects->named($call, $projectSlug);
        $version = $project?->version($versionSlug, $language);

        if ($project === null || $version === null) {
            return null;
        }

        return [$project, $version, $segments[3] ?? '', self::anchor($parts['fragment'] ?? null)];
    }

    /**
     * A documentation URL, matched against the hosts this organisation's
     * exposed projects are canonically served on, and resolved as a
     * reader's request to that host would be.
     *
     * @return array{0: AgentProject, 1: SnapshotVersion, 2: string, 3: string|null}|null
     */
    private function fromUrl(McpCall $call, string $url): ?array
    {
        $parts = parse_url($url);
        $host = is_array($parts) ? strtolower($parts['host'] ?? '') : '';

        if ($host === '') {
            return null;
        }

        foreach ($this->projects->all($call) as $project) {
            if (strtolower((string) parse_url($project->origin, PHP_URL_HOST)) !== $host) {
                continue;
            }

            $route = $this->resolver->resolveRoute($this->snapshots->load($host), $parts['path'] ?? '/');

            if ($route->kind !== RouteKind::Resolved || $route->version === null || $route->mount === null
                || ! hash_equals($project->mount->project->id, $route->mount->project->id)) {
                continue;
            }

            return [$project, $route->version, $route->remainder, self::anchor($parts['fragment'] ?? null)];
        }

        return null;
    }

    /**
     * The build, the page path inside it and the path inside the version,
     * for a path within a version, as the page would resolve it.
     *
     * @return array{0: string, 1: string, 2: string}|null
     */
    private function file(SnapshotVersion $version, string $within): ?array
    {
        if ($version->publishedManifestId === null) {
            return null;
        }

        $mounts = $this->manifests->mounts($version->publishedManifestId);

        foreach ([$within, rtrim($within, '/').'/'] as $candidate) {
            $match = $this->resolver->resolveMount($mounts, $candidate);

            if ($match === null || $match->buildId === null) {
                return null;
            }

            $file = $this->resolver->resolveFile($this->manifests->files($match->buildId), $match);

            if ($file->kind === FileKind::File && $file->key !== null && str_starts_with($file->key, 'html/')) {
                return [$match->buildId, substr($file->key, strlen('html/')), $candidate];
            }

            if ($file->kind !== FileKind::Directory) {
                return null;
            }
        }

        return null;
    }

    private static function anchor(?string $fragment): ?string
    {
        $fragment = $fragment === null ? '' : rawurldecode($fragment);

        return $fragment === '' ? null : $fragment;
    }
}
