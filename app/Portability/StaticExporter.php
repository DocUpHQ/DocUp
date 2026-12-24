<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Portability;

use App\Access\ComponentCeiling;
use App\Access\PublicReadability;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Redirects\RedirectTarget;
use App\Versions\VersioningScheme;
use Illuminate\Support\Carbon;

/**
 * 🛑 §8.21.4's exit path: a browsable HTML tree that works with no DocUp.
 *
 * > §8.21.4: "An **exit path** MUST exist: export every project's HTML tree as
 * > a plain static bundle. This is a procurement question and a credibility
 * > claim for an Apache-2.0 product."
 *
 * > §17 Phase 34 exit criterion: "🛑 `docup:export --static` produces a
 * > browsable HTML tree that works with no DocUp present."
 *
 * ## What "works with no DocUp present" is tested to mean
 *
 * Opened from a filesystem with `file://`, or served by any plain HTTP server
 * with no rewrite rules at all. That rules three things out, and each one is a
 * decision rather than an omission:
 *
 * - **No redirect rules.** §8.11's rules are evaluated by DocUp, and there is
 *   nothing to evaluate them here. They are written out as `redirects.json`
 *   beside the tree for whoever picks the hosting up, and the ones DocUp would
 *   have served are **not** silently dropped: a `_redirects` file at the
 *   tree's root, in the format Netlify and Cloudflare Pages read, is written
 *   too, since that is where a leaving team will put this.
 * - **No server-side version resolution.** `stable` and `latest` are real
 *   directories here, copied rather than pointed at, because a symlink does
 *   not survive a zip and a redirect needs a server.
 * - **No access control.** 🛑 Which is why a private version is **refused**
 *   rather than exported: a static tree cannot enforce §12.3, and an exit
 *   bundle that quietly flattened `restricted` to "anyone with the folder" is
 *   the single worst thing this phase could ship. The operator asks for it
 *   explicitly with `--include-private`, and then the manifest says so.
 *
 * ## 🛑 Why the paths mirror §7.3 exactly
 *
 * `<project>/<language>/<version>/` for a `lang_and_version` project,
 * `<project>/<version>/` for `multi_version`, `<project>/` for
 * `single_version` — the same three shapes {@see VersioningScheme} declares,
 * read from the same enum. Relative links inside the HTML were written by the
 * generator against those paths; a tree laid out any other way has the same
 * bytes and broken links, which looks like an export and is not one.
 */
final readonly class StaticExporter
{
    /**
     * @param  BundleExporter  $bundles  writes a project's portable bundle (§8.21.3)
     * @param  PublicReadability  $readability  whether an anonymous reader could read a version
     */
    public function __construct(
        private BundleExporter $bundles,
        private PublicReadability $readability = new PublicReadability,
    ) {}

    /**
     * Write a browsable tree for one or more projects.
     *
     * @param  list<Project>  $projects
     * @return array<string, mixed> the manifest that was written
     *
     * @throws PortabilityRefused
     */
    public function export(array $projects, string $directory, bool $includePrivate = false): array
    {
        $root = BundleWriter::prepare($directory);
        $writer = new BundleWriter($root);

        $exported = [];
        $redirects = [];
        $skipped = [];
        $protected = [];
        $empty = [];
        $files = 0;
        $bytes = 0;

        foreach ($projects as $project) {
            $scheme = VersioningScheme::of($project->getAttribute('versioning_scheme'));

            foreach ($this->versionsOf($project) as $version) {
                $paths = $this->bundles->pathsOf($version);
                $readable = $this->readableOf($project, $version, $paths);
                $name = $project->slug.'/'.$version->language.'/'.$version->slug;

                /*
                 * Nothing here is for the public: either every file is refused,
                 * or there is no file and the version itself is.
                 */
                if (! $includePrivate && $readable === [] && ($paths !== [] || ! $this->rootIsPublic($project, $version))) {
                    $skipped[] = $name;

                    continue;
                }

                $withheld = array_values(array_diff($paths, $readable));

                if (! $includePrivate) {
                    $protected = [...$protected, ...array_map(static fn (string $path): string => $name.'/'.$path, $withheld)];
                }

                $prefix = $this->prefixFor($project, $version, $scheme);
                $wrote = 0;

                foreach ($this->bundles->filesOf($version, $includePrivate ? null : $readable) as $path => $contents) {
                    $writer->file($prefix.$path, $contents);
                    $wrote++;
                    $bytes += strlen($contents);
                }

                if ($wrote === 0) {
                    /*
                     * 🛑 Named, because the cause is not obvious and the
                     * operator cannot otherwise tell this apart from a
                     * version that was never built. §8.7.19's reader treats a
                     * manifest mount with no `is_primary` flag as NOT
                     * primary — deliberately, since "probably primary" would
                     * make an arbitrary mount emit downloads — so a version
                     * whose manifest predates the flag or whose JSON a
                     * restore truncated publishes no files here either. This
                     * exporter does not guess where the reader refuses to.
                     */
                    if (is_string($version->published_manifest_id)) {
                        $empty[] = $project->slug.'/'.$version->language.'/'.$version->slug;
                    }

                    continue;
                }

                $files += $wrote;
                $exported[] = [
                    'project' => $project->slug,
                    'language' => $version->language,
                    'version' => $version->slug,
                    'path' => rtrim($prefix, '/'),
                    'files' => $wrote,
                    'public' => $withheld === [],
                ];
            }

            $roots = array_values(array_map(
                static fn (array $tree): string => '/'.$tree['path'],
                array_filter($exported, static fn (array $tree): bool => $tree['project'] === $project->slug),
            ));
            $redirects = [...$redirects, ...$this->writeRedirects($writer, $project, $roots)];
        }

        /*
         * 🛑 RM-676: one file, at the root of the tree. Netlify and Cloudflare
         * Pages read `_redirects` only at the root of the published folder,
         * so one per project was ignored, every rule with it.
         */
        if ($redirects !== []) {
            $writer->file(
                '_redirects',
                "# Generated by docup:export --static. One rule per line: from to status.\n"
                    .implode("\n", $redirects)."\n",
            );
        }

        $writer->file('index.html', $this->indexPage($exported));

        $manifest = [
            'format' => BundleFormat::VERSION,
            'kind' => 'static',
            'exported_at' => Carbon::now()->toIso8601ZuluString(),
            'trees' => $exported,
            /*
             * 🛑 Named, not counted. "3 versions were not exported" is a
             * number an operator cannot act on; the paths are what they
             * check against what their readers can reach.
             */
            'skipped_non_public' => $skipped,
            'skipped_protected_paths' => $protected,
            'published_but_no_files' => $empty,
            'includes_private' => $includePrivate,
            'files' => $files,
            'bytes' => $bytes,
            'notes' => [
                'This tree is served by any static host with no rewrite rules. '
                    .'DocUp\'s redirect rules are not evaluated here; _redirects at the root carries them '
                    .'in the format Netlify and Cloudflare Pages read. Vercel does not read it.',
                'Version channels are real directories, copied rather than linked, '
                    .'because a symlink does not survive an archive and a redirect needs a server.',
                $includePrivate
                    ? '🛑 PRIVATE CONTENT IS INCLUDED. This tree enforces no access control at all.'
                    : 'Only what an anonymous reader may read was exported. skipped_non_public names the versions left '
                        .'out, and skipped_protected_paths the single files an access rule or a component protects.',
                $empty === []
                    ? 'Every published version contributed files.'
                    : 'Some published versions contributed no files; see published_but_no_files. Their '
                        .'manifest names no primary mount, which SPEC 8.7.19 treats as "no primary" '
                        .'rather than guessing one.',
            ],
        ];

        $writer->descriptor($manifest);
        $writer->digests();

        return $manifest;
    }

    /**
     * §7.3's path for this version, per the project's scheme.
     *
     * Read from {@see VersioningScheme::pathSegments()} rather than from a
     * second `match` on the same three cases — the enum is the declaration
     * and this is one of its two readers.
     */
    private function prefixFor(Project $project, ProjectVersion $version, VersioningScheme $scheme): string
    {
        $segments = [$project->slug];

        if (is_string($project->url_prefix) && $project->url_prefix !== '') {
            $segments[] = trim($project->url_prefix, '/');
        }

        $segments = match ($scheme->pathSegments()) {
            2 => [...$segments, $version->language, $version->slug],
            1 => [...$segments, $version->slug],
            default => $segments,
        };

        return implode('/', $segments).'/';
    }

    /**
     * 🛑 The files of a version an anonymous reader may read today, each asked
     * for at its own address (§8.12.9, RM-434).
     *
     * Asking once, at the version root, exported every page a path rule
     * protects into a folder that enforces nothing, and said nothing about it.
     *
     * @param  list<string>  $paths
     * @return list<string>
     */
    private function readableOf(Project $project, ProjectVersion $version, array $paths): array
    {
        $answers = $this->readability->anonymousMayReadEach(
            $project,
            $version,
            $paths,
            componentCeiling: fn (string $path): ComponentCeiling => $this->bundles->ceilingAt($version, rawurldecode($path)),
        );

        return array_values(array_filter($paths, static fn (string $path): bool => $answers[$path] ?? false));
    }

    /** The version itself, for one that has no file to ask about. */
    private function rootIsPublic(Project $project, ProjectVersion $version): bool
    {
        return $this->readability->anonymousMayRead($project, $version, componentCeiling: ComponentCeiling::none());
    }

    /**
     * The redirect rules, in a format a static host actually reads.
     *
     * 🛑 Only the kinds a static host can express. `clean_url`,
     * `html_extension` and `regex` are computed per request against the
     * published file set, and a `_redirects` line claiming to do that would
     * be a rule that behaves differently from the one it replaced — worse
     * than an absent rule, because the operator believes it is there. Those
     * are listed in `redirects.json` with the reason instead.
     *
     * 🛑 RM-676: each line names the path in THIS tree. A rule's paths are
     * the project's, so the project's own folder goes in front of both; a
     * version-agnostic rule applies below every version root, so it is
     * written once per exported version. Written as the rule stood, `/guides/*`
     * matched no page of a tree that keeps them under `/handbook/en/latest/`.
     *
     * @param  list<string>  $versionRoots  each exported version's folder, `/handbook/en/latest/`
     * @return list<string> the project's lines for the root `_redirects`
     */
    private function writeRedirects(BundleWriter $writer, Project $project, array $versionRoots): array
    {
        $projectRoot = '/'.$project->slug.(is_string($project->url_prefix) && $project->url_prefix !== '' ? '/'.trim($project->url_prefix, '/') : '');
        $lines = [];
        $unexpressible = [];

        foreach ($this->bundles->redirectsFor($project) as $rule) {
            if (! $rule['enabled']) {
                continue;
            }

            $kind = is_string($rule['kind']) ? $rule['kind'] : '';
            $from = is_string($rule['from']) ? $rule['from'] : '';
            $to = is_string($rule['to']) ? $rule['to'] : '';
            $status = is_int($rule['status']) ? $rule['status'] : 301;

            if (! in_array($kind, ['exact', 'prefix', 'version_agnostic'], true)) {
                $unexpressible[] = ['rule' => $rule, 'reason' => $kind.' is computed per request by DocUp'];

                continue;
            }

            /*
             * The pattern's `:splat` becomes `*` and the TARGET keeps
             * `:splat` — that asymmetry is the `_redirects` format's own, not
             * a slip: Netlify, Cloudflare Pages and Vercel all spell the
             * wildcard `*` on the left and the capture `:splat` on the right,
             * which is where §8.11.2 took the name from.
             */
            $roots = $kind === 'version_agnostic' ? array_map(static fn (string $root): string => rtrim($root, '/'), $versionRoots) : [$projectRoot];

            foreach ($roots as $root) {
                $target = RedirectTarget::isAbsolute($to) ? $to : $root.$to;
                $lines[] = $root.str_replace(':splat', '*', $from).' '.$target.' '.$status;
            }
        }

        $writer->file(
            $project->slug.'/redirects.json',
            (string) json_encode(
                ['expressible' => $lines, 'needs_a_server' => $unexpressible],
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES,
            )."\n",
        );

        return $lines;
    }

    /**
     * A plain index listing every tree, so the bundle is browsable at its root.
     *
     * Hand-written HTML with no asset references, deliberately: a Blade view
     * would pull the application's layout, its CSS build and its branding
     * tokens into a tree whose whole claim is that it needs none of them.
     *
     * @param  list<array<string, mixed>>  $trees
     */
    private function indexPage(array $trees): string
    {
        $items = '';

        foreach ($trees as $tree) {
            $path = is_string($tree['path'] ?? null) ? $tree['path'] : '';
            $label = sprintf(
                '%s — %s / %s',
                is_string($tree['project'] ?? null) ? $tree['project'] : '?',
                is_string($tree['language'] ?? null) ? $tree['language'] : '?',
                is_string($tree['version'] ?? null) ? $tree['version'] : '?',
            );

            $items .= '    <li><a href="'.htmlspecialchars($path.'/index.html', ENT_QUOTES).'">'
                .htmlspecialchars($label, ENT_QUOTES)."</a></li>\n";
        }

        return <<<HTML
            <!doctype html>
            <html lang="en">
            <head>
            <meta charset="utf-8">
            <meta name="viewport" content="width=device-width, initial-scale=1">
            <title>Exported documentation</title>
            <style>
            body { font: 16px/1.5 system-ui, sans-serif; margin: 2rem auto; max-width: 48rem; padding: 0 1rem; }
            li { margin: .25rem 0; }
            </style>
            </head>
            <body>
            <h1>Exported documentation</h1>
            <p>A static export. No server, no rewrite rules and no access control.</p>
            <ul>
            {$items}</ul>
            </body>
            </html>

            HTML;
    }

    /** @return list<ProjectVersion> */
    private function versionsOf(Project $project): array
    {
        /** @var list<ProjectVersion> */
        return array_values(
            ProjectVersion::query()
                ->where('project_id', $project->id)
                // 🛑 Never a pull-request preview (RM-672, §8.20.1): an outside contributor's build is not the project's documentation.
                ->where('kind', '!=', 'preview')
                ->where('active', true)
                ->orderBy('language')
                ->orderBy('slug')
                ->get()
                ->all(),
        );
    }
}
