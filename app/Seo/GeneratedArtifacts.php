<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Seo;

use App\Access\ComponentCeiling;
use App\Access\ReaderGate;
use App\Auth\OrganisationContext;
use App\Knowledge\KnowledgePages;
use App\Knowledge\MarkdownAddress;
use App\Models\DomainMount;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Projects\AiCrawlerSettings;
use App\Serving\CanonicalPath;
use App\Serving\FileKind;
use App\Serving\Hreflang;
use App\Serving\ManifestReader;
use App\Serving\Resolver;
use App\Serving\SnapshotMount;
use App\Serving\VersionUrl;
use App\Versions\VersioningScheme;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * 🛑 §8.11.6's four files, written at pointer flip, **per domain mount**.
 *
 * > "`robots.txt`, `sitemap.xml`, `llms.txt` and `llms-full.txt` MUST be
 * > generated **per domain mount** and written at pointer flip to a
 * > generated-artefact store keyed by domain mount and revision … Only the
 * > canonical mount is indexable; serving aliases and preview hosts MUST
 * > emit `Disallow: /` and `X-Robots-Tag: noindex`. **A build-shipped file
 * > MUST always win.** `hreflang` MUST be generated across versions, mounts
 * > **and** domains."
 *
 * **"A build-shipped file MUST always win" is the clause with teeth**, and
 * it is not implemented here — it is implemented by *not* implementing
 * something. These files are written to the generated store, and the
 * serving path consults the build's own tree first; a project that ships
 * its own `robots.txt` therefore serves it without this class knowing.
 * The alternative — generate, then check, then skip — would put the
 * precedence in two places and let them disagree.
 *
 * 🛑 **Hidden versions are omitted from the sitemap**, which is §17's exit
 * criterion and a §8.6 distinction rather than an access one. P10 made
 * `active`, `listed`, `published` and `visibility` four independent axes,
 * and a version with `listed=false` "still returns 200 by direct URL and is
 * absent from the version list". It is reachable on purpose and
 * unadvertised on purpose; a sitemap that listed it would undo the second
 * half while a `Disallow` would undo the first.
 */
final readonly class GeneratedArtifacts
{
    /**
     * @param  GeneratedStore  $store  the separate store for generated files (§8.11.6)
     * @param  ManifestReader  $manifests  a version's manifest, and the files it lists
     * @param  ReaderGate  $gate  §8.12.21's gate: load the policy, decide, record
     */
    public function __construct(
        private GeneratedStore $store,
        private ManifestReader $manifests,
        private ReaderGate $gate,
        private Resolver $resolver = new Resolver,
        private KnowledgePages $knowledge = new KnowledgePages,
    ) {}

    /**
     * Regenerate every mount of a project.
     *
     * 🛑 Every mount, not the one that changed, and the reason is in
     * §8.11.6's own list of triggers: "a rebrand or a new domain
     * regenerates them without touching a build". A publish changes the
     * sitemap of every mount the project is served at, because the set of
     * URLs changed on all of them at once.
     *
     * @return list<string> the mount ids regenerated, for the caller's log
     */
    public function regenerate(Project $project): array
    {
        $mounts = $this->mountsFor($project);

        if ($mounts === []) {
            return [];
        }

        $touched = [];

        foreach ($mounts as $mount) {
            /*
             * 🛑 Per mount, not once for the project. A `mount_exposure`
             * override narrows access for one domain (§8.10.1, §12.3), so the
             * advertisable set is a property of the (project, mount) pair —
             * computing it once would publish a sitemap on the narrowed domain
             * listing everything the wide one serves.
             */
            $this->writeMount($project, $mount, $this->publishedVersions($project, $mount));
            $touched[] = (string) $mount->id;
        }

        return $touched;
    }

    /**
     * @param  list<ProjectVersion>  $versions
     */
    private function writeMount(Project $project, DomainMount $mount, array $versions): void
    {
        $revision = ((int) $mount->generated_revision) + 1;
        $origin = $this->originFor($mount);
        $prefix = $this->prefixFor($mount, $project);

        $entries = [];
        $sections = [];
        $bodies = [];

        foreach ($versions as $version) {
            /*
             * 🛑 RM-654: stop collecting once a sitemap could hold no more. A
             * project with a hundred listed versions of 2,000-entry menus held
             * them all at once and passed PHP's memory limit; the sitemap
             * kept only its first Sitemap::MAX_URLS anyway.
             */
            if (count($entries) >= Sitemap::MAX_URLS) {
                break;
            }

            $root = $this->rootOf($project, $mount, $version);

            $entries[] = new SitemapEntry(
                location: $origin.$root,
                lastModified: $version->updated_at instanceof Carbon ? $version->updated_at : null,
                alternates: $this->alternatesFor($project, $mount, $origin, $versions, $version),
            );

            $links = $this->navigationLinks($project, $mount, $version, $origin.$root);
            [$links, $versionBodies] = $this->withMarkdown($version, $links, $origin, $origin.$root);
            $bodies += $versionBodies;

            if ($links !== []) {
                $sections[] = [
                    'heading' => $version->slug.' ('.$version->language.')',
                    'links' => $links,
                ];
            }

            // A menu may link to several headings of one page. A sitemap lists
            // the page, once, and the version's own root is listed above.
            $pages = array_map(static fn (array $link): string => explode('#', $link['url'], 2)[0], $links);

            foreach (array_diff(array_unique($pages), [$origin.$root]) as $page) {
                $entries[] = new SitemapEntry(location: $page);
            }
        }

        $indexable = (bool) $mount->is_indexable;

        $this->store->put(
            (string) $mount->id,
            $revision,
            'robots.txt',
            RobotsTxt::render(
                $indexable,
                $indexable ? $origin.$prefix.'/sitemap.xml' : null,
                AiCrawlers::refusedTokens(app(AiCrawlerSettings::class)->choices($project)),
                $prefix,
            ),
        );

        /*
         * 🛑 A non-indexable mount still gets a sitemap file, and it is
         * **empty**. §8.11.6 asks for all four per mount; writing three
         * would make the fourth a 404, and a 404 on `sitemap.xml` is
         * indistinguishable from a misconfiguration when an operator goes
         * looking. An empty `urlset` says "nothing here to crawl" in the
         * crawler's own vocabulary, which is what `Disallow: /` already
         * said.
         */
        $this->store->put(
            (string) $mount->id,
            $revision,
            'sitemap.xml',
            Sitemap::render($indexable ? $entries : []),
        );

        $title = (string) $project->name;
        $summary = $project->description === null ? null : (string) $project->description;

        $this->store->put((string) $mount->id, $revision, 'llms.txt', LlmsTxt::index($title, $summary, $sections));

        /*
         * 🛑 §8.24.16: `llms-full.txt` carries each listed page's knowledge
         * Markdown, up to 10 MiB, read from the database (§8.24.6). Only the
         * pages listed above, which the anonymous reader these files are
         * written for may read (§8.12.21): a body is never included for a
         * page the index withheld.
         */
        $this->store->put(
            (string) $mount->id,
            $revision,
            'llms-full.txt',
            LlmsTxt::full($title, $summary, $sections, $bodies),
        );

        /*
         * 🛑 The revision is moved on **after** the files are written and
         * swept **after** that. Reversed in either direction there is a
         * window where a reader gets a 404 for `robots.txt`, which a
         * crawler reads as "crawl everything".
         */
        /*
         * 🛑 RM-243: stamped with the epoch of the model the files were built
         * from, never re-read here. Every access input above came from that
         * model or was read after it was loaded, and any change since moves
         * the epoch, so a copy that raced a change carries an older stamp and
         * is refused at serve time rather than served as current.
         */
        $mount->forceFill([
            'generated_revision' => $revision,
            'generated_at' => Carbon::now(),
            'generated_authz_epoch' => (int) $project->authz_epoch,
        ])->save();

        $this->store->sweep((string) $mount->id, $revision);
    }

    /**
     * §8.11.6's "across versions, mounts **and** domains", for one page.
     *
     * @param  list<ProjectVersion>  $versions
     * @return array<string, string>
     */
    private function alternatesFor(
        Project $project,
        DomainMount $mount,
        string $origin,
        array $versions,
        ProjectVersion $version,
    ): array {
        $pages = [];

        foreach ($versions as $candidate) {
            /*
             * A translation is a version with the same translation group
             * and a different language (§8.6.12) — not a sibling project.
             * Versions with no group are not translations of anything.
             */
            if ($version->translation_group_id === null
                || $candidate->translation_group_id !== $version->translation_group_id) {
                continue;
            }

            $pages[] = [
                'language' => (string) $candidate->language,
                'path' => $this->rootOf($project, $mount, $candidate),
            ];
        }

        $alternates = [];

        foreach (Hreflang::alternates($pages, $origin) as $alternate) {
            $alternates[$alternate['hreflang']] = $alternate['href'];
        }

        return $alternates;
    }

    /**
     * The navigation tree, flattened to links, for `llms.txt`.
     *
     * 🛑 §8.11.7 says these come "from the navigation tree and section
     * index", and the tree is the manifest's `nav_json` — the same tree the
     * flyout and the composed layout read. Walking the build's HTML instead
     * would be a second source of truth for what the documentation
     * contains, and the one that disagrees after a composition change.
     *
     * 🛑 **Each link is then decided at its own path** (§8.12.9, C-02). The
     * version was decided at its root by {@see self::publishedVersions()},
     * and a rule written with `path_patterns` never matches the root — so
     * without this the sitemap and both `llms` files would list, to every
     * crawler, each page a `/internal` rule refuses them, by title and URL.
     * A link is listed only when the anonymous reader these files are
     * written for may read the page it lands on, under the ceiling of the
     * component that answers it; {@see ReaderGate::anonymousMayReadEach()}
     * resolves the link the way a crawler will before it decides.
     *
     * @return list<array{title: string, url: string, description?: string}>
     */
    private function navigationLinks(Project $project, DomainMount $mount, ProjectVersion $version, string $root): array
    {
        if ($version->published_manifest_id === null) {
            return [];
        }

        $manifestId = (string) $version->published_manifest_id;

        /** @var list<array{title: string, href: string}> $found */
        $found = [];

        $this->walk($this->manifests->navigation($manifestId), $found);

        if ($found === []) {
            return [];
        }

        $readable = $this->gate->anonymousMayReadEach(
            projectId: (string) $project->id,
            projectVisibility: $project->visibility->value,
            versionVisibility: $version->visibility->value,
            mountExposure: (string) $mount->mount_exposure,
            versionSlug: (string) $version->slug,
            authzEpoch: (int) $project->authz_epoch,
            paths: array_column($found, 'href'),
            /*
             * 🛑 Per link, from the published manifest: one entry may sit in
             * the version's own build and the next in a `restricted`
             * component mounted beside it (§8.7.7).
             */
            componentCeiling: fn (string $path): ComponentCeiling => $this->manifests->ceilingForPath($manifestId, $path),
            language: (string) $version->language,
        );

        $links = [];

        foreach ($found as $link) {
            if ($readable[$link['href']] ?? false) {
                $links[] = ['title' => $link['title'], 'url' => $root.ltrim($link['href'], '/')];
            }
        }

        return $links;
    }

    /**
     * Every titled link in the tree, in order, as the manifest spells it.
     *
     * @param  array<array-key, mixed>  $nodes
     * @param  list<array{title: string, href: string}>  $links
     */
    private function walk(array $nodes, array &$links): void
    {
        foreach ($nodes as $node) {
            if (! is_array($node)) {
                continue;
            }

            // `label` and `href` are what a publish stores (RM-297); the others
            // are what a tree written by hand may use instead.
            $title = $node['label'] ?? ($node['title'] ?? null);
            $href = $node['href'] ?? ($node['url'] ?? null);

            if (is_string($title) && is_string($href) && $href !== '') {
                $links[] = ['title' => $title, 'href' => $href];
            }

            $children = $node['children'] ?? ($node['items'] ?? null);

            if (is_array($children)) {
                $this->walk($children, $links);
            }
        }
    }

    /**
     * Each link's Markdown address, and the pages' knowledge Markdown.
     *
     * Each link is resolved as the page it lands on is served: through the
     * one {@see Resolver}, to a component build and a file in it. A generator's
     * own `.md` sibling of that file wins the address (§8.24.16); otherwise a
     * page with knowledge sections gets its `/_/md/` address. The bodies are
     * read a build at a time, never page by page.
     *
     * @param  list<array{title: string, url: string, description?: string}>  $links  already authorised
     * @param  string  $root  the version's root URL, origin included
     * @return array{0: list<array{title: string, url: string, description?: string, markdown?: string}>, 1: array<string, string>}
     *                                                                                                                              the links, and page URL → Markdown
     */
    private function withMarkdown(ProjectVersion $version, array $links, string $origin, string $root): array
    {
        if ($links === [] || $version->published_manifest_id === null) {
            return [$links, []];
        }

        $mounts = $this->manifests->mounts((string) $version->published_manifest_id);

        /** @var array<string, array<string, list<string>>> $wanted build → path → page URLs */
        $wanted = [];

        foreach ($links as $index => $link) {
            $page = explode('#', $link['url'], 2)[0];

            if (! str_starts_with($page, $root)) {
                continue;
            }

            // The link is an address, and the build holds names (RM-435).
            $file = $this->fileFor($mounts, CanonicalPath::decode(substr($page, strlen($root))));

            if ($file === null) {
                continue;
            }

            [$buildId, $key, $mountPath] = $file;
            $files = $this->manifests->files($buildId);

            foreach ([(string) preg_replace('/\.html?$/', '.md', $key), $key.'.md'] as $sibling) {
                if ($sibling !== $key && isset($files[$sibling])) {
                    $links[$index]['markdown'] = $root.CanonicalPath::encode(($mountPath === '' ? '' : trim($mountPath, '/').'/').substr($sibling, strlen('html/')));

                    break;
                }
            }

            $wanted[$buildId][substr($key, strlen('html/'))][] = $page;
        }

        $bodies = [];
        $addresses = [];

        foreach ($wanted as $buildId => $paths) {
            foreach ($this->knowledge->pages($buildId, array_map('strval', array_keys($paths))) as $path => $markdown) {
                foreach ($paths[$path] ?? [] as $page) {
                    $bodies[$page] = $markdown;
                    $addresses[$page] = $origin.MarkdownAddress::for((string) parse_url($page, PHP_URL_PATH));
                }
            }
        }

        foreach ($links as $index => $link) {
            $page = explode('#', $link['url'], 2)[0];

            if (! isset($link['markdown']) && isset($addresses[$page])) {
                $links[$index]['markdown'] = $addresses[$page];
            }
        }

        return [$links, $bodies];
    }

    /**
     * The build and file a path inside a version is served from, or null.
     *
     * @param  list<array{mount_path: string, build_id: string|null, is_primary: bool, min_access: string, notfound_root_absolute?: bool|null}>  $mounts
     * @return array{0: string, 1: string, 2: string}|null build id, manifest key, mount path
     */
    private function fileFor(array $mounts, string $within): ?array
    {
        foreach ([$within, rtrim($within, '/').'/'] as $candidate) {
            $match = $this->resolver->resolveMount($mounts, $candidate);

            if ($match === null || $match->buildId === null) {
                return null;
            }

            $file = $this->resolver->resolveFile($this->manifests->files($match->buildId), $match);

            if ($file->kind === FileKind::File && $file->key !== null && str_starts_with($file->key, 'html/')) {
                return [$match->buildId, $file->key, $match->mountPath];
            }

            if ($file->kind !== FileKind::Directory) {
                return null;
            }
        }

        return null;
    }

    /**
     * @return list<DomainMount>
     */
    private function mountsFor(Project $project): array
    {
        /** @var list<DomainMount> $mounts */
        $mounts = DomainMount::query()
            ->where('project_id', $project->id)
            ->where('mode', '!=', 'redirect')
            ->get()
            ->all();

        return $mounts;
    }

    /**
     * The version a `single_version` mount serves, by the rule
     * {@see SnapshotMount::defaultVersion()} follows, from rows
     * (RM-530): the project's default when the scope shows it, else the first
     * published version the scope lists. A raw id, or null when none.
     */
    private function servedSingleVersion(Project $project, DomainMount $mount): ?string
    {
        $scope = self::scopeOf($mount);
        $default = $project->default_version_id;

        if ($scope === null) {
            return is_string($default) ? $default : null;
        }

        $published = ProjectVersion::query()
            ->where('project_id', $project->id)
            ->where('active', true)
            ->where('published', true)
            ->whereNotNull('published_manifest_id')
            ->whereIn('slug', $scope)
            ->get(['id', 'slug']);

        foreach ($published as $version) {
            if ($version->id === $default) {
                return $default;
            }
        }

        foreach ($scope as $slug) {
            foreach ($published as $version) {
                if ($version->slug === $slug) {
                    return (string) $version->id;
                }
            }
        }

        return null;
    }

    /**
     * The slugs a mount's `version_scope` lists, or null when it has none and
     * shows every version, as the routing snapshot reads it for
     * {@see SnapshotMount::exposes()}.
     *
     * @return list<string>|null
     */
    private static function scopeOf(DomainMount $mount): ?array
    {
        $scope = is_string($mount->version_scope) ? json_decode($mount->version_scope, true) : null;
        $slugs = is_array($scope) ? array_values(array_filter($scope, is_string(...))) : [];

        // Empty is no scope, as RoutingSnapshotLoader::decodeScope() reads it.
        return $slugs === [] ? null : $slugs;
    }

    /**
     * Every version a crawler may be told about.
     *
     * 🛑 Four conditions, one per axis P10 made independent, and dropping
     * any one of them advertises something: `active=false` is retired,
     * `listed=false` is deliberately unadvertised, `published=false` has no
     * bytes, and a non-public `visibility` is §12's.
     *
     * 🛑 **And then §12.3 is asked, which is the authority** (§8.12.21: every
     * derived surface "MUST be generated from the **authorised** view", naming
     * sitemap, `robots.txt` and `llms.txt` among them).
     *
     * The four SQL conditions are a cheap pre-filter, not the decision. They
     * cannot be: §8.2.10 makes `projects.visibility` dominate the version's, so
     * a public version of a `members` project passes all four and must not be
     * advertised — and a `mount_exposure` override narrows per domain, so the
     * same version may be advertisable on one mount and not on another. Both
     * facts live in the decision function, and asking it is how this generator
     * avoids becoming a second one.
     *
     * @return list<ProjectVersion>
     */
    private function publishedVersions(Project $project, DomainMount $mount): array
    {
        /** @var list<ProjectVersion> $candidates */
        $candidates = ProjectVersion::query()
            ->where('project_id', $project->id)
            ->where('active', true)
            ->where('listed', true)
            ->where('published', true)
            ->where('visibility', 'public')
            ->whereNotNull('published_manifest_id')
            /*
             * §8.6.9: `single_version` serves the default version at the mount
             * root and gives the others no address, so listing one would put
             * its links at the default's pages (RM-407).
             */
            ->when(
                VersioningScheme::inForce($project, $mount) === VersioningScheme::SingleVersion,
                fn ($versions) => $versions->where('id', $this->servedSingleVersion($project, $mount)),
            )
            /*
             * 🛑 Only the versions the mount's scope shows (RM-650, §10.5), the
             * rule SnapshotMount::exposes() serves by. A domain scoped to v2
             * answered 404 for v1 and listed v1's pages in its sitemap.xml
             * and llms.txt.
             */
            ->when(self::scopeOf($mount) !== null, fn ($versions) => $versions->whereIn('slug', self::scopeOf($mount) ?? []))
            ->orderBy('slug')
            ->get()
            ->all();

        $versions = [];

        foreach ($candidates as $version) {
            $advertisable = $this->gate->anonymousMayRead(
                projectId: (string) $project->id,
                projectVisibility: $project->visibility->value,
                versionVisibility: $version->visibility->value,
                mountExposure: (string) $mount->mount_exposure,
                versionSlug: (string) $version->slug,
                authzEpoch: (int) $project->authz_epoch,
                /*
                 * The version root's component (B-02): these files
                 * advertise the version from its root, and a `restricted`
                 * primary component refuses that root to the reader they are
                 * written for.
                 */
                componentCeiling: $this->manifests->ceilingForPath(
                    is_string($version->published_manifest_id) ? $version->published_manifest_id : null,
                    '',
                ),
                language: (string) $version->language,
            );

            if ($advertisable) {
                $versions[] = $version;
            }
        }

        return $versions;
    }

    /**
     * Where a version starts on this mount, by the scheme in force there
     * (§8.6.9, RM-407). The resolver answers 404 at any other address.
     */
    private function rootOf(Project $project, DomainMount $mount, ProjectVersion $version): string
    {
        return VersionUrl::path(
            pathPrefix: (string) $mount->path_prefix,
            urlPrefix: (string) $project->url_prefix,
            scheme: VersioningScheme::inForce($project, $mount)->value,
            language: (string) $version->language,
            slug: (string) $version->slug,
        );
    }

    /** `scheme://host` for a mount, from the domain row it belongs to. */
    private function originFor(DomainMount $mount): string
    {
        $host = DB::table('domains')->where('id', $mount->domain_id)->value('host');

        return 'https://'.(is_string($host) ? $host : 'localhost');
    }

    /** Everything §7.3 puts before `{lang}/{version}`, with no trailing slash. */
    private function prefixFor(DomainMount $mount, Project $project): string
    {
        $parts = array_filter([
            trim((string) $mount->path_prefix, '/'),
            trim((string) ($project->url_prefix ?? ''), '/'),
        ], static fn (string $part): bool => $part !== '');

        return $parts === [] ? '' : '/'.implode('/', $parts);
    }

    /**
     * Across tenants, because a pointer flip runs from a queued job.
     *
     * @return list<string> the mount ids regenerated
     */
    public static function forProject(Project $project): array
    {
        return app(OrganisationContext::class)->acrossAllOrganisations(
            static fn (): array => app(self::class)->regenerate($project),
        );
    }
}
