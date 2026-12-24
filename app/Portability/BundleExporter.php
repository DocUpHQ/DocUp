<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Portability;

use App\Access\ComponentCeiling;
use App\Artifacts\ArtifactStore;
use App\Artifacts\CrossReferences;
use App\Models\Collection;
use App\Models\CollectionProject;
use App\Models\Domain;
use App\Models\DomainMount;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\RedirectRule;
use App\Serving\ManifestReader;
use App\Support\Uuid;
use App\Versions\VersioningScheme;
use Illuminate\Support\Carbon;

/**
 * §8.21.3: `docup:export --project` writes a portable bundle.
 *
 * > "`docup:export --project` MUST produce a portable bundle (metadata,
 * > redirects, versions, artifacts, domains as unverified claims), and
 * > `docup:import` MUST accept it with a UUID collision policy."
 *
 * ## 🛑 Why the artifacts are copied and not referenced
 *
 * A bundle naming a `builds/<uuid>/html/index.html` key is a bundle that only
 * works on the installation that wrote it, which is the opposite of portable.
 * So the published bytes are copied in, at the path a reader would see them —
 * §8.21.4's static tree is then the same walk with the metadata left out,
 * which is why both live in one namespace and share {@see self::filesOf()}.
 *
 * ## 🛑 Domains are exported as claims, never as proofs
 *
 * `verified_at`, the verification token and the mounts are **not** in the
 * bundle. §8.10.4 requires proof of control before a byte is served for a
 * custom hostname, and a bundle is a file somebody can mail: importing one
 * that carried proof would make "I have a copy of your bundle" into "I may
 * serve your hostname". The receiving installation re-proves, exactly as
 * §8.21.1's importer makes a Read the Docs migration re-prove.
 */
final readonly class BundleExporter
{
    /**
     * @param  ArtifactStore  $store  where artifact trees are kept
     * @param  ManifestReader  $manifests  a version's manifest, and the files it lists
     */
    public function __construct(
        private ArtifactStore $store,
        private ManifestReader $manifests,
    ) {}

    /**
     * Write a bundle for one project.
     *
     * @param  string  $directory  an existing, writable directory
     * @return array<string, mixed> the descriptor that was written
     *
     * @throws PortabilityRefused
     */
    public function export(Project $project, string $directory, bool $withArtifacts = true): array
    {
        $root = BundleWriter::prepare($directory);
        $writer = new BundleWriter($root);

        $versions = $this->versionsOf($project);

        $writer->collection('projects.json', [$this->projectRow($project)]);
        $writer->collection('versions.json', array_map($this->versionRow(...), $versions));
        $writer->collection('redirects.json', $this->redirectsFor($project));
        $writer->collection('domains.json', $this->domainRows($project));
        $writer->collection('collections.json', $this->collectionRows($project));

        $files = 0;
        $bytes = 0;
        $missing = [];

        if ($withArtifacts) {
            foreach ($versions as $version) {
                $absent = [];

                foreach ($this->filesOf($version, null, $absent) as $path => $contents) {
                    $writer->artifact($this->artifactPath($version, $path), $contents);
                    $files++;
                    $bytes += strlen($contents);
                }

                foreach ((array) $absent as $path) {
                    $missing[] = $this->artifactPath($version, $path);
                }
            }
        }

        $descriptor = [
            'format' => BundleFormat::VERSION,
            'exported_at' => Carbon::now()->toIso8601ZuluString(),
            'project' => $project->slug,
            'versions' => count($versions),
            'artifact_files' => $files,
            'artifact_bytes' => $bytes,
            /*
             * 🛑 Recorded, because an operator reading a bundle a year later
             * needs to know whether the bytes are missing or were never
             * asked for. A bundle with no artifacts is a legitimate thing to
             * want — the metadata is what a staging rehearsal needs — and
             * indistinguishable from a truncated one without this.
             */
            'includes_artifacts' => $withArtifacts,
            /*
             * 🛑 Files the build's manifest lists that the store did not
             * have. They were skipped without a word, so a team leaving
             * DocUp found the holes after deleting the installation (RM-804,
             * B33-22). Named here, and `docup:export` exits non-zero.
             */
            'missing_files' => $missing,
        ];

        $writer->descriptor($descriptor);
        $writer->digests();

        return $descriptor;
    }

    /**
     * One version's published files, at the paths a reader would see.
     *
     * 🛑 The `html/` format directory is stripped, which is what
     * {@see CrossReferences} does for the same reason: the
     * manifest stores `html/index.html` and a reader asks for `index.html`.
     * A bundle at manifest paths would browse as `html/html/index.html`
     * through §8.21.4's static tree, so the stripping belongs here, once,
     * rather than in each of the two exporters.
     *
     * The offline formats keep their own directories, because that is where
     * the download links in the HTML already point.
     *
     * @param  list<string>|null  $only  reader paths from {@see self::pathsOf()};
     *                                   null means every one
     * @param  list<string>|null  $missing  filled with the reader paths the store did not have
     * @return iterable<string, string> reader path => bytes
     */
    public function filesOf(ProjectVersion $version, ?array $only = null, ?array &$missing = null): iterable
    {
        $wanted = $only === null ? null : array_flip($only);

        foreach ($this->entriesOf($version) as $path => $key) {
            if ($wanted !== null && ! isset($wanted[$path])) {
                continue;
            }

            $contents = $this->store->get($key);

            if ($contents !== null) {
                yield $path => $contents;
            } elseif ($missing !== null) {
                $missing[] = (string) $path;
            }
        }
    }

    /**
     * The paths {@see self::filesOf()} would yield, without reading a file.
     *
     * @return list<string>
     */
    public function pathsOf(ProjectVersion $version): array
    {
        return array_map(strval(...), array_keys($this->entriesOf($version)));
    }

    /**
     * 🛑 §8.7.7's ceiling of whichever component answers a path, as serving
     * asks for it.
     *
     * Asked by {@see StaticExporter} of every file it is about to write
     * (B-02). An export is the whole version in one folder, so a component the
     * serving path refuses page by page must not be handed over in one go.
     */
    public function ceilingAt(ProjectVersion $version, string $path): ComponentCeiling
    {
        return $this->manifests->ceilingForPath($version->published_manifest_id, $path);
    }

    /**
     * Every file a published version serves, across **every** component mounted
     * in it (§8.21.4: "export every project's HTML tree"; RM-473).
     *
     * 🛑 §8.8.3: a version points at a **manifest**, not a build, and the
     * manifest names a build per mount. Each mount's pages are under its own
     * `mount_path`. A file is kept only where its own mount is the one that
     * answers its address, which the resolver decides: a page of the primary
     * component under `api/` is not served while something is mounted there, so
     * it is not exported either.
     *
     * The offline formats come from the primary mount alone (§8.7.19).
     *
     * @return array<string, string> reader path => storage key
     */
    private function entriesOf(ProjectVersion $version): array
    {
        $manifestId = $version->published_manifest_id;

        if (! is_string($manifestId) || $manifestId === '') {
            return [];
        }

        $entries = [];

        foreach ($this->manifests->mounts($manifestId) as $mount) {
            if ($mount['build_id'] === null) {
                continue;
            }

            foreach (array_keys($this->manifests->files($mount['build_id'])) as $stored) {
                $isPage = str_starts_with($stored, 'html/');

                if (! $isPage && ! $mount['is_primary']) {
                    continue;
                }

                $path = $isPage ? ltrim($mount['mount_path'].'/'.substr($stored, strlen('html/')), '/') : $stored;

                if (! $isPage || $this->manifests->mountPathFor($manifestId, $path) === $mount['mount_path']) {
                    $entries[$path] = $this->manifests->storageKeyFor($mount['build_id'], $stored);
                }
            }
        }

        return $entries;
    }

    /** `<language>/<version-slug>/<path>`, which is §7.3's own grammar. */
    private function artifactPath(ProjectVersion $version, string $path): string
    {
        return $version->language.'/'.$version->slug.'/'.$path;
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
                ->orderBy('language')
                ->orderBy('slug')
                ->get()
                ->all(),
        );
    }

    /** @return array<string, mixed> */
    private function projectRow(Project $project): array
    {
        $default = ProjectVersion::query()->whereKey($project->default_version_id)->first();

        return [
            'id' => Uuid::toText($project->id),
            'slug' => $project->slug,
            'name' => $project->name,
            'description' => $project->description,
            'visibility' => $project->visibility,
            'versioning_scheme' => VersioningScheme::of($project->getAttribute('versioning_scheme'))->value,
            'url_prefix' => $project->url_prefix,
            /*
             * The pointer travels as a SLUG, not as an id. §8.21.3's default
             * policy re-keys every UUID on import, so an id here would name
             * a row that no longer exists by the time it is read — and the
             * slug is what the operator means anyway.
             */
            'default_version' => $default?->slug,
            'default_version_language' => $default?->language,
        ];
    }

    /** @return array<string, mixed> */
    private function versionRow(ProjectVersion $version): array
    {
        return [
            'id' => Uuid::toText($version->id),
            'slug' => $version->slug,
            'language' => $version->language,
            'kind' => $version->kind,
            'active' => $version->active,
            'listed' => $version->listed,
            'visibility' => $version->visibility,
            'publish_mode' => $version->publish_mode,
            /*
             * A group KEY, not the raw id: two versions in one group must
             * still be in one group after a re-key, and the importer rebuilds
             * the group from whichever versions share this string.
             */
            'translation_group' => is_string($version->translation_group_id)
                ? Uuid::toText($version->translation_group_id)
                : null,
            'has_artifacts' => is_string($version->published_manifest_id),
        ];
    }

    /**
     * This project's redirect rules, in bundle shape.
     *
     * 🛑 Public because §8.21.4's static tree needs the same rows and must
     * not read them a second way: a `_redirects` file built from its own
     * query is a second answer to "what are this project's rules", and the
     * two disagreeing is how an exit bundle redirects differently from the
     * installation it left.
     *
     * @return list<array<string, mixed>>
     */
    public function redirectsFor(Project $project): array
    {
        $rows = [];

        foreach (
            RedirectRule::query()
                ->where('project_id', $project->id)
                ->orderBy('position')
                ->get() as $rule
        ) {
            $rows[] = [
                'kind' => $rule->kind->value,
                'from' => $rule->from_pattern,
                'to' => $rule->to_target,
                'status' => $rule->status,
                'forced' => $rule->forced,
                'enabled' => $rule->enabled,
                'position' => $rule->position,
                'description' => $rule->description,
            ];
        }

        return $rows;
    }

    /**
     * The hostnames this project is served on, as claims.
     *
     * @return list<array<string, mixed>>
     */
    private function domainRows(Project $project): array
    {
        $rows = [];

        foreach (DomainMount::query()->where('project_id', $project->id)->get() as $mount) {
            $domain = Domain::query()->whereKey($mount->domain_id)->first();

            if (! $domain instanceof Domain || $domain->kind === 'default_subdomain') {
                /*
                 * 🛑 A default subdomain is not portable: it is one label
                 * under THIS installation's documentation apex, and the
                 * receiving installation has its own. Exporting it would
                 * produce a claim on a hostname the importer cannot own and
                 * an operator would have to notice and delete.
                 */
                continue;
            }

            $rows[] = [
                'host' => $domain->host,
                'kind' => $domain->kind,
                'path_prefix' => $mount->path_prefix,
                'mount_exposure' => $mount->mount_exposure,
                // 🛑 Stated in the bundle, so nothing downstream has to infer
                // it from the absence of a `verified_at` key.
                'state' => 'unverified_claim',
            ];
        }

        return $rows;
    }

    /**
     * §8.21.2's subproject URLs: the collection this project parents.
     *
     * @return list<array<string, mixed>>
     */
    private function collectionRows(Project $project): array
    {
        $rows = [];

        foreach (Collection::query()->where('parent_project_id', $project->id)->get() as $collection) {
            $members = [];

            foreach (
                CollectionProject::query()
                    ->where('collection_id', $collection->id)
                    ->orderBy('position')
                    ->get() as $membership
            ) {
                $member = Project::query()->whereKey($membership->project_id)->first();

                if (! $member instanceof Project) {
                    continue;
                }

                $members[] = [
                    'project' => $member->slug,
                    'alias' => $membership->alias,
                    'position' => $membership->position,
                ];
            }

            $rows[] = [
                'slug' => $collection->slug,
                'name' => $collection->name,
                'prefix_convention' => $collection->prefix_convention,
                // RM-678: the importer parents the collection under this project.
                'parent' => $project->slug,
                'members' => $members,
            ];
        }

        return $rows;
    }
}
