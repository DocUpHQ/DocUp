<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Portability;

use App\Artifacts\ArtifactIngestor;
use App\Collections\CollectionRefused;
use App\Collections\Collections;
use App\Domains\DomainRefused;
use App\Domains\Domains;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Projects\ProjectRefused;
use App\Projects\Projects;
use App\Redirects\RedirectKind;
use App\Redirects\RedirectRefused;
use App\Redirects\Redirects;
use App\Serving\RoutingSnapshotLoader;
use App\Support\Uuid;
use App\Versions\DefaultVersionPointer;
use App\Versions\TranslationGroup;
use App\Versions\VersioningScheme;
use App\Versions\VersionOperations;
use App\Versions\VersionRefused;
use Illuminate\Support\Facades\DB;

/**
 * §8.21.3: `docup:import` reads a bundle {@see BundleExporter} wrote.
 *
 * ## 🛑 The UUID collision policy, and why re-keying is the default
 *
 * > §8.21.3: "`docup:import` MUST accept it with a UUID collision policy
 * > (re-key by default, preserve behind a flag)."
 *
 * Re-keying means every row gets a fresh UUIDv7 and the bundle's ids are used
 * only to join rows *within* the bundle. That is the default because the
 * common case is a restore beside the original — a staging copy, a tenant
 * split, a merge of two installations — and in that case preserving the ids
 * is not "keeping provenance", it is a primary-key collision that fails
 * halfway through, or worse, succeeds against the wrong row.
 *
 * Preserving is offered because one real case needs it: a disaster restore
 * onto an empty installation, where an id appearing in an operator's audit
 * export, a saved API response or a support ticket should still name the same
 * thing. 🛑 It refuses rather than overwrites when any id is already taken —
 * `--preserve-ids` means "these ids, or nothing", because the alternative is
 * an import that silently became an update.
 *
 * ## What the bundle cannot carry back
 *
 * Artifacts are **not** re-ingested here. §4.3 makes
 * {@see ArtifactIngestor} the sole writer of a published
 * manifest, and it validates an archive produced by a build — not a directory
 * of loose files a bundle carries. So a restored project arrives with its
 * metadata, its URLs and its claims, and its versions are empty until they
 * are built. That is stated in the report rather than discovered, and the
 * bundle's own `artifacts/` directory is left for an operator to serve or
 * re-ingest deliberately.
 */
final readonly class BundleImporter
{
    /**
     * @param  VersionOperations  $versions  renames and bulk changes to versions (§8.6.6, §8.6.7)
     * @param  Projects  $projects  the one write path for projects
     * @param  DefaultVersionPointer  $pointer  the project's default version pointer (§8.6.14)
     * @param  TranslationGroup  $translations  a version's translation group (§8.6.12)
     * @param  Redirects  $redirects  the one write path for redirect rules
     * @param  Collections  $collections  the write side of collections (§8.2.5)
     * @param  Domains  $domains  hostnames: claim, prove, serve and release
     */
    public function __construct(
        private VersionOperations $versions,
        private Projects $projects = new Projects,
        private DefaultVersionPointer $pointer = new DefaultVersionPointer,
        private TranslationGroup $translations = new TranslationGroup,
        private Redirects $redirects = new Redirects,
        private Collections $collections = new Collections,
        private Domains $domains = new Domains,
    ) {}

    /**
     * Read a bundle into an organisation.
     *
     * @throws PortabilityRefused when the bundle itself cannot be read
     */
    public function import(
        Organisation $organisation,
        string $directory,
        BundleOptions $options = new BundleOptions,
    ): ImportReport {
        $bundle = new BundleReader($directory);
        $descriptor = $bundle->descriptor();

        $report = new ImportReport($bundle->describe(), $organisation->slug, $options->dryRun);

        if ($options->preserveIds) {
            $report->finding(
                $bundle->describe(),
                '🛑 --preserve-ids: every identifier in the bundle is written as it stands, and '
                    .'the import is refused outright if any of them is already taken',
            );
        }

        if ($descriptor['includes_artifacts'] === false) {
            $report->finding($bundle->describe(), 'the bundle carries no artifacts, by its own descriptor');
        }

        DB::beginTransaction();

        try {
            $this->walk($organisation, $bundle, $options, $report);
        } catch (\Throwable $failure) {
            DB::rollBack();

            throw $failure;
        }

        if ($options->dryRun) {
            DB::rollBack();
        } else {
            DB::commit();
        }

        return $report;
    }

    private function walk(
        Organisation $organisation,
        BundleReader $bundle,
        BundleOptions $options,
        ImportReport $report,
    ): void {
        /** @var array<string, Project> $bySlug */
        $bySlug = [];

        /** @var array<string, array<string, ProjectVersion>> $versionsBySlug language/slug per project */
        $versionsBySlug = [];

        foreach ($bundle->rows('projects.json') as $row) {
            $slug = $this->text($row, 'slug');

            if ($slug === null) {
                $report->finding($bundle->describe(), 'a project row with no slug was skipped');

                continue;
            }

            $project = $this->createProject($organisation, $row, $slug, $options, $report);

            if (! $project instanceof Project) {
                continue;
            }

            $bySlug[$slug] = $project;
            $versionsBySlug[$slug] = $this->createVersions($bundle, $project, $slug, $options, $report);

            $this->pointAtDefault($project, $row, $versionsBySlug[$slug], $report);
            $this->createRedirects($bundle, $project, $report, $options->actorId);

            $report->project([
                'project' => $project->slug,
                'versions' => count($versionsBySlug[$slug]),
                'artifacts' => 'not re-ingested; §4.3 makes ArtifactIngestor the sole writer',
            ]);
        }

        /*
         * Once per bundle, not once per project: `domains.json` is the
         * bundle's, and a second pass would claim every host again, giving
         * the operator two pending rows and two tokens for one hostname
         * (RM-258). Only when a project arrived, so a bundle refused in full
         * leaves no stray claims behind.
         */
        if ($bySlug !== []) {
            $this->claimDomains($organisation, $bundle, $report);
        }

        $this->attachCollections($organisation, $bundle, $bySlug, $options, $report);
    }

    /** @param  array<string, mixed>  $row */
    private function createProject(
        Organisation $organisation,
        array $row,
        string $slug,
        BundleOptions $options,
        ImportReport $report,
    ): ?Project {
        try {
            $project = $this->projects->create(
                organisationId: $organisation->id,
                slug: $slug,
                name: $this->text($row, 'name') ?? $slug,
                description: $this->text($row, 'description'),
                actorId: $options->actorId,
                versioningScheme: VersioningScheme::of($this->text($row, 'versioning_scheme')),
            );
        } catch (ProjectRefused|DomainRefused $refused) {
            $report->finding($slug, 'not imported: '.$refused->identifier());

            return null;
        }

        $this->rekeyOrPreserve($project, $row, $options, $report, 'project');

        return $project;
    }

    /** @return array<string, ProjectVersion> keyed `<language>/<slug>` */
    private function createVersions(
        BundleReader $bundle,
        Project $project,
        string $slug,
        BundleOptions $options,
        ImportReport $report,
    ): array {
        $created = [];
        $groups = [];

        foreach ($bundle->rows('versions.json') as $row) {
            $versionSlug = $this->text($row, 'slug');
            $language = $this->text($row, 'language') ?? 'en';

            if ($versionSlug === null) {
                continue;
            }

            try {
                $version = $this->versions->create(
                    project: $project,
                    slug: $versionSlug,
                    kind: $this->text($row, 'kind') ?? 'channel',
                    language: $language,
                    active: $row['active'] !== false,
                    listed: $row['listed'] !== false,
                    actorId: $options->actorId,
                );
            } catch (VersionRefused $refused) {
                $report->finding($slug.'@'.$language.'/'.$versionSlug, 'not imported: '.$refused->identifier());

                continue;
            }

            $this->rekeyOrPreserve($version, $row, $options, $report, 'version');

            $created[$language.'/'.$versionSlug] = $version;

            $group = $this->text($row, 'translation_group');

            if ($group !== null) {
                $groups[$group][] = $version;
            }
        }

        $this->regroupTranslations($groups, $options, $report);

        return $created;
    }

    /**
     * §8.6.12's groups, rebuilt from the bundle's group KEY.
     *
     * 🛑 Rebuilt rather than restored. The bundle carries the old group id as
     * a string whose only job is to say which versions were together; the new
     * group gets a new id from {@see TranslationGroup::group()}, which is the
     * one writer of the column. Preserving the id would put a second writer
     * in the import path for a column whose whole value is that one thing
     * decides it.
     *
     * @param  array<string, list<ProjectVersion>>  $groups
     */
    private function regroupTranslations(array $groups, BundleOptions $options, ImportReport $report): void
    {
        foreach ($groups as $key => $members) {
            if (count($members) < 2) {
                continue;
            }

            try {
                $this->translations->group($members, $options->actorId);
            } catch (VersionRefused $refused) {
                $report->finding('translation group '.$key, 'not rebuilt: '.$refused->identifier());
            }
        }
    }

    /**
     * 🛑 §8.21.3's policy, at the one place an id is decided.
     *
     * Re-keying is a no-op by construction: the row already holds the fresh
     * UUIDv7 its own service minted, so the default costs nothing and cannot
     * be forgotten. Preserving is the branch, and it **refuses** rather than
     * overwrites, because an id already present means the bundle is being
     * read into an installation that has the thing already — and an import
     * that quietly became an update is the failure that cannot be undone.
     *
     * @param  array<string, mixed>  $row
     *
     * @throws PortabilityRefused
     */
    private function rekeyOrPreserve(
        Project|ProjectVersion $model,
        array $row,
        BundleOptions $options,
        ImportReport $report,
        string $what,
    ): void {
        if (! $options->preserveIds) {
            return;
        }

        $wanted = $this->text($row, 'id');

        if ($wanted === null) {
            $report->finding($what, 'carries no id in the bundle, so it was re-keyed despite --preserve-ids');

            return;
        }

        $bytes = Uuid::toBytes($wanted);
        $table = $model->getTable();

        $taken = DB::table($table)->where('id', $bytes)->whereNot('id', $model->id)->exists();

        if ($taken) {
            throw PortabilityRefused::of(
                PortabilityRejection::IdentifierCollision,
                $what.' '.$wanted.' already exists in '.$table
                    .'; --preserve-ids means these identifiers or none',
            );
        }

        $model->forceFill(['id' => $bytes])->save();
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, ProjectVersion>  $versions
     */
    private function pointAtDefault(Project $project, array $row, array $versions, ImportReport $report): void
    {
        $slug = $this->text($row, 'default_version');

        if ($slug === null) {
            return;
        }

        $language = $this->text($row, 'default_version_language') ?? 'en';
        $target = $versions[$language.'/'.$slug] ?? null;

        if (! $target instanceof ProjectVersion) {
            $report->finding($project->slug, 'default version "'.$slug.'" is not in the bundle');

            return;
        }

        try {
            $this->pointer->set($project->fresh() ?? $project, $target);
        } catch (VersionRefused $refused) {
            $report->finding($project->slug, 'default version not set: '.$refused->identifier());
        }
    }

    private function createRedirects(BundleReader $bundle, Project $project, ImportReport $report, ?string $actorId): void
    {
        foreach ($bundle->rows('redirects.json') as $row) {
            $kind = RedirectKind::tryFrom($this->text($row, 'kind') ?? '');
            $from = $this->text($row, 'from');
            $to = $this->text($row, 'to');

            if ($kind === null || $from === null || $to === null) {
                $report->finding($project->slug, 'a redirect row was unreadable and was skipped');

                continue;
            }

            try {
                $rule = $this->redirects->create(
                    project: $project,
                    kind: $kind,
                    from: $from,
                    to: $to,
                    status: is_int($row['status'] ?? null) ? $row['status'] : 301,
                    forced: ($row['forced'] ?? false) === true,
                    description: $this->text($row, 'description'),
                    actorId: $actorId,
                );
            } catch (RedirectRefused $refused) {
                $report->finding($project->slug, $from.' → '.$to.' refused: '.$refused->identifier());

                continue;
            }

            if (($row['enabled'] ?? true) === false) {
                $this->redirects->setEnabled($rule, false, $actorId);
            }
        }
    }

    /**
     * 🛑 Every exported domain comes back as a claim needing fresh proof.
     *
     * 🛑 So only `custom` and `apex` are taken from the row (RM-258).
     * {@see RoutingSnapshotLoader::canServe()} and `PermittedHosts` ask proof
     * of those two kinds only, because a `default_subdomain` or `preview` host
     * is under this installation's own apex. A row naming either would have
     * been offered a certificate, and served once mounted, with no proof
     * (§8.10.4). {@see BundleExporter} writes neither, so a row that does was
     * edited after export, and the report names it.
     */
    private function claimDomains(Organisation $organisation, BundleReader $bundle, ImportReport $report): void
    {
        foreach ($bundle->rows('domains.json') as $row) {
            $host = $this->text($row, 'host');

            if ($host === null) {
                continue;
            }

            $stated = $this->text($row, 'kind') ?? 'custom';
            $kind = in_array($stated, ['custom', 'apex'], true) ? $stated : 'custom';

            try {
                $domain = $this->domains->add($organisation->id, $host, $kind);
            } catch (DomainRefused $refused) {
                $report->finding($host, 'not claimed: '.$refused->identifier());

                continue;
            }

            if ($kind !== $stated) {
                $report->finding(
                    $domain->host,
                    'the bundle called this host a '.$stated.', which no export writes; claimed as '
                        .$domain->kind.', so it needs proof like any other',
                );
            }

            $report->finding(
                $domain->host,
                'claimed as an UNVERIFIED domain and is serving nothing; the bundle carried no proof, '
                    .'deliberately — publish the verification record and verify it',
            );
        }
    }

    /**
     * §8.21.2's subproject URLs, rebuilt from the bundle.
     *
     * @param  array<string, Project>  $bySlug
     */
    private function attachCollections(
        Organisation $organisation,
        BundleReader $bundle,
        array $bySlug,
        BundleOptions $options,
        ImportReport $report,
    ): void {
        foreach ($bundle->rows('collections.json') as $row) {
            $slug = $this->text($row, 'slug');
            $members = $row['members'] ?? null;

            if ($slug === null || ! is_array($members)) {
                continue;
            }

            $parent = $bySlug[$slug] ?? null;

            try {
                $collection = $this->collections->create(
                    organisationId: $organisation->id,
                    slug: $slug,
                    name: $this->text($row, 'name') ?? $slug,
                    parent: $parent,
                    prefixConvention: $this->text($row, 'prefix_convention') ?? 'projects',
                    actorId: $options->actorId,
                );
            } catch (CollectionRefused $refused) {
                $report->finding($slug, 'collection not imported: '.$refused->identifier());

                continue;
            }

            foreach ($members as $member) {
                if (! is_array($member)) {
                    continue;
                }

                /** @var array<string, mixed> $member */
                $memberSlug = $this->text($member, 'project');
                $alias = $this->text($member, 'alias');
                $child = $memberSlug === null ? null : ($bySlug[$memberSlug] ?? null);

                if ($alias === null || ! $child instanceof Project) {
                    $report->finding(
                        $slug,
                        'member "'.($memberSlug ?? '?').'" is not in this bundle, so /'
                            .($row['prefix_convention'] ?? 'projects').'/'.($alias ?? '?').'/ will not resolve',
                    );

                    continue;
                }

                try {
                    $this->collections->attach(
                        collection: $collection,
                        project: $child,
                        alias: $alias,
                        position: is_int($member['position'] ?? null) ? $member['position'] : 0,
                        actorId: $options->actorId,
                    );
                } catch (CollectionRefused $refused) {
                    $report->finding($slug.'/'.$alias, 'not attached: '.$refused->identifier());

                    continue;
                }

                $report->collection($collection->slug, $alias, $child->slug);
            }
        }
    }

    /** @param  array<string, mixed>  $row */
    private function text(array $row, string $key): ?string
    {
        $value = $row[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }
}
