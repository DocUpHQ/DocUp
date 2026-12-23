<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Builds;

use App\Auth\OrganisationContext;
use App\Models\Build;
use App\Models\BuildRequest;
use App\Models\ComponentMount;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Serving\ManifestReader;
use App\Support\Uuid;
use Illuminate\Support\Facades\DB;

/**
 * 🛑 A site built for one address, built again by itself when its address
 * moves (RM-403, §8.7.11).
 *
 * Docusaurus, VitePress and Starlight write the address they are served from
 * into every link and style sheet, so DocUp builds them for it and records it
 * on the build (`builds.base_path`, RM-388). When a version is renamed or a
 * domain mount moves, the build being served was made for the old address,
 * and its pages have no styles until somebody presses Build. DocUp knows both
 * addresses, so it asks for the build itself.
 *
 * The operations that move an address call {@see self::schedule()}: a version
 * rename (`App\Versions\VersionOperations::rename()`), and a domain or a
 * collection whose mounts change (`App\Domains\Domains`,
 * `App\Collections\Collections`).
 *
 * 🛑 **Not from `App\Support\Invalidation::bumpRouting()`**, although every
 * move passes there. A publish bumps routing with the same cause a rename
 * does, and moves nothing. Asked after every publish, any disagreement between
 * a build's recorded address and the served one would have become a loop:
 * build, publish, ask, build again. A first version of this class did that,
 * and the pipeline's own tests showed it.
 *
 * 🛑 **After the commit.** The address is read from the committed rows; a
 * rolled-back rename asks for nothing.
 *
 * 🛑 **Only a build made for another address.** A build with no address
 * (`base_path` null: a generator that does not write one, or a composed
 * build) works anywhere and is left alone, and so is a version with a build
 * already queued or running, which is about to be replaced anyway. So a
 * routing change that moved nothing asks for nothing, and a build made for
 * the new address, once published, stops the next check from asking again.
 */
final readonly class RebuildAfterMove
{
    /**
     * @param  ManualBuilds  $builds  the checks, the request row and the job (RM-408)
     * @param  ManifestReader  $manifests  which build serves each of a version's mounts
     */
    public function __construct(
        private ManualBuilds $builds,
        private ManifestReader $manifests,
    ) {}

    /**
     * Once the current transaction commits, build again every version of the
     * project whose served build was made for another address.
     *
     * Reported and never rethrown: the move has committed and is in force, and
     * a 500 in its reply would say it had not. The site then waits for a push
     * or "Build now", as before.
     *
     * @param  string  $projectId  raw 16 bytes
     * @param  string|null  $actorId  raw 16 bytes; whoever moved it, recorded on the request
     */
    public static function schedule(string $projectId, ?string $actorId): void
    {
        if (config('builds.enabled') !== true) {
            return;
        }

        DB::afterCommit(static function () use ($projectId, $actorId): void {
            try {
                app(self::class)->rebuild($projectId, $actorId);
            } catch (\Throwable $failure) {
                report($failure);
            }
        });
    }

    /**
     * Ask for a build of each published version whose served build was made
     * for another address.
     *
     * @param  string  $projectId  raw 16 bytes
     * @param  string|null  $actorId  raw 16 bytes
     * @return list<string> the versions asked to build, by id as text
     */
    public function rebuild(string $projectId, ?string $actorId): array
    {
        $context = app(OrganisationContext::class);
        $organisationId = $context->acrossAllOrganisations(
            static fn (): mixed => Project::query()->whereKey($projectId)->value('organisation_id'),
        );

        if (! is_string($organisationId)) {
            return [];
        }

        return $context->withinOrganisation($organisationId, function () use ($projectId, $actorId): array {
            $started = [];

            /** @var list<ProjectVersion> $versions */
            $versions = array_values(ProjectVersion::query()
                ->where('project_id', $projectId)
                ->where('published', true)
                ->whereNotNull('published_manifest_id')
                // 🛑 §8.8.5: a rebuild is of the newest commit, which is what a pin holds back.
                ->where('pinned', false)
                ->get()
                ->all());

            foreach ($versions as $version) {
                if (! $this->moved($version) || $this->pending($version) || $this->builds->refusal($version) !== null) {
                    continue;
                }

                $this->builds->start($version, 'manual', $actorId);
                $started[] = Uuid::toText($version->id);
            }

            return $started;
        });
    }

    /**
     * Whether a build this version serves was made for an address other than
     * the one its mount is served from now.
     */
    public function moved(ProjectVersion $version): bool
    {
        if ($version->published_manifest_id === null) {
            return false;
        }

        $mounts = [];

        foreach (ComponentMount::query()->where('project_version_id', $version->id)->get() as $mount) {
            $mounts[trim($mount->mount_path, '/')] = $mount;
        }

        foreach ($this->manifests->mounts($version->published_manifest_id) as $served) {
            $mount = $mounts[trim($served['mount_path'], '/')] ?? null;
            $buildId = $served['build_id'] === null ? null : Uuid::tryToBytes($served['build_id']);

            if (! $mount instanceof ComponentMount || $buildId === null) {
                continue;
            }

            $madeFor = Build::withoutGlobalScopes()->whereKey($buildId)->value('base_path');

            if (is_string($madeFor) && $madeFor !== ServedAddress::of($version, $mount)) {
                return true;
            }
        }

        return false;
    }

    /** Whether a build of the version is already queued or running, about to replace what is served. */
    private function pending(ProjectVersion $version): bool
    {
        return BuildRequest::query()
            ->where('project_version_id', $version->id)
            ->whereNotIn('state', BuildRequest::TERMINAL)
            ->exists();
    }
}
