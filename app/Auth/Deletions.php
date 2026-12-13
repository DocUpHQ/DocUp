<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Auth;

use App\Audit\ActorType;
use App\Audit\Audit;
use App\Domains\Domains;
use App\Models\Certificate;
use App\Models\Domain;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use App\Support\Invalidation;
use App\Support\Uuid;
use App\Tls\CertificateStore;
use Illuminate\Support\Facades\DB;

/**
 * Project and organisation deletion (§8.2.8, §8.22.6).
 *
 * §8.2.8 requires deletion semantics to be stated **explicitly**: domains
 * released into quarantine, certificates revoked, artifacts garbage-collected,
 * search documents purged, audit events retained, and the slug reserved
 * against reuse.
 *
 * 🛑 What this class does today, and what it deliberately does not:
 *
 * - **Slug reserved, permanently.** Implemented here, because it is the one
 *   consequence that outlives everything else and cannot be retrofitted: the
 *   §8.22.6 hard purge destroys the row thirty days later, and a reservation
 *   created then would have nothing to read the slug from.
 * - **Audit events retained.** Free, and by construction: `audit_events`
 *   carries no foreign keys (§10.6, forced by partitioning), so nothing
 *   cascades. Worth stating because the absence of a constraint looks like an
 *   oversight until you know it is the requirement.
 * - **Domains released into quarantine, certificates revoked, search
 *   documents purged** (Phase 42, RM-77 A-13). The subsystems arrived in
 *   Phases 03, 10 and 29 and this class was never taught about them, so a
 *   deleted project's hostname stayed mounted, its certificate stayed in
 *   service and its pages stayed searchable until the 30-day hard purge — and
 *   then the hostname was freed with no §8.10.9 tombstone, which is the
 *   cross-tenant takeover that requirement exists to stop. See
 *   {@see self::withdraw()}.
 * - **Artifacts garbage-collected** after the hard purge, not before: the
 *   project's versions still name their manifests during the recovery window,
 *   which is what makes a restore a restore. The purge cascades the versions
 *   and `GarbageCollector` then finds the manifests unreferenced.
 */
final class Deletions
{
    /**
     * 🛑 §8.22.6: "a mandatory scheduled hard purge at 30 days, not
     * operator-optional, documented as the erasure latency floor."
     */
    public const RECOVERY_WINDOW_DAYS = 30;

    /**
     * Soft-delete a project and reserve its slug for ever.
     *
     * 🛑 The reservation is written in the SAME transaction as the deletion.
     * Written afterwards, a crash between the two would free the slug — and
     * §8.2.8 forbids reuse because a slug appears in published URLs, external
     * links and readers' bookmarks. Recycling one silently points an existing
     * audience at different content under a URL they already trust, which is a
     * far worse failure than a collision error at creation time.
     */
    public function deleteProject(Project $project, ?User $actor = null): void
    {
        DB::transaction(function () use ($project, $actor): void {
            // Idempotent: a double-click must not create two reservations, and
            // the unique index would otherwise turn that into an error page.
            $exists = DB::table('project_slug_reservations')
                ->where('organisation_id', $project->organisation_id)
                ->where('slug', $project->slug)
                ->exists();

            if (! $exists) {
                DB::table('project_slug_reservations')->insert([
                    'id' => Uuid::v7(),
                    'organisation_id' => $project->organisation_id,
                    'slug' => $project->slug,
                    'former_project_id' => $project->id,
                    'reserved_at' => now(),
                ]);
            }

            $withdrawn = $this->withdraw([$project->id], $project->organisation_id, $actor);

            Invalidation::bumpRouting($project->id, 'project.deleted', $project->organisation_id, $actor?->id);

            $project->delete();

            Audit::record(
                action: 'project.deleted',
                actorType: $actor === null ? ActorType::System : ActorType::User,
                organisationId: $project->organisation_id,
                actorId: $actor?->id,
                subjectType: 'project',
                subjectId: $project->id,
                payload: [
                    'slug_reserved' => true,
                    'hard_purge_after_days' => self::RECOVERY_WINDOW_DAYS,
                    ...$withdrawn,
                ],
            );
        });
    }

    /**
     * Whether a slug may be used in an organisation.
     *
     * Checks the reservations as well as the live and soft-deleted rows,
     * because the reservation is the only record that survives the purge.
     */
    public function slugIsAvailable(Organisation $organisation, string $slug): bool
    {
        $reserved = DB::table('project_slug_reservations')
            ->where('organisation_id', $organisation->id)
            ->where('slug', $slug)
            ->exists();

        if ($reserved) {
            return false;
        }

        // withTrashed(), because a soft-deleted project still holds its slug
        // during the recovery window.
        return ! Project::query()
            ->withTrashed()
            ->where('slug', $slug)
            ->exists();
    }

    /**
     * Soft-delete an organisation.
     *
     * Projects are left to cascade on the hard purge rather than being
     * soft-deleted individually: §8.22.6 makes `deleted_at` a recovery window,
     * and an operator restoring an organisation within it expects to find its
     * projects as they were. Marking each one deleted would make restoration a
     * reconstruction.
     */
    public function deleteOrganisation(Organisation $organisation, ?User $actor = null): void
    {
        DB::transaction(function () use ($organisation, $actor): void {
            /*
             * 🛑 The same withdrawal as a project's, for every project at
             * once (RM-77): the projects themselves are left undeleted for a
             * restore, but their hostnames go to the tombstone now rather
             * than being freed by the purge with none.
             */
            $projectIds = DB::table('projects')->where('organisation_id', $organisation->id)->pluck('id')->all();
            $withdrawn = $this->withdraw(
                array_values(array_filter($projectIds, is_string(...))),
                $organisation->id,
                $actor,
            );

            $organisation->delete();

            Audit::record(
                action: 'organisation.deleted',
                actorType: $actor === null ? ActorType::System : ActorType::User,
                organisationId: $organisation->id,
                actorId: $actor?->id,
                subjectType: 'organisation',
                subjectId: $organisation->id,
                payload: ['hard_purge_after_days' => self::RECOVERY_WINDOW_DAYS, ...$withdrawn],
            );
        });
    }

    /**
     * 🛑 §8.2.8's side effects that must happen at deletion, not at the purge.
     *
     * - **Mounts removed**, and a hostname no other project still mounts is
     *   **released into §8.10.9's tombstone** through {@see Domains::release()},
     *   the one path that writes one. A host another project of the
     *   organisation still mounts stays: deleting a `/guide` mount must not
     *   take down the `/api` mount beside it.
     * - **Certificates revoked** for each released host, before the release,
     *   so a certificate is never left in service for a host nobody holds.
     * - **Search scopes removed**, so the project's pages leave every result
     *   immediately; §8.16.11's sweep then finds the documents unreferenced
     *   and deletes them in batches, as it does for any superseded build.
     *
     * @param  list<string>  $projectIds  raw 16 bytes
     * @return array{mounts_removed: int, domains_released: int, certificates_revoked: int, search_scopes_removed: int}
     */
    private function withdraw(array $projectIds, string $organisationId, ?User $actor): array
    {
        if ($projectIds === []) {
            return ['mounts_removed' => 0, 'domains_released' => 0, 'certificates_revoked' => 0, 'search_scopes_removed' => 0];
        }

        $domainIds = DB::table('domain_mounts')->whereIn('project_id', $projectIds)->distinct()->pluck('domain_id')->all();
        $mountsRemoved = DB::table('domain_mounts')->whereIn('project_id', $projectIds)->delete();
        $released = 0;
        $revoked = 0;

        foreach ($domainIds as $domainId) {
            if (! is_string($domainId) || DB::table('domain_mounts')->where('domain_id', $domainId)->exists()) {
                continue;
            }

            $domain = Domain::query()->whereKey($domainId)->first();

            if (! $domain instanceof Domain) {
                continue;
            }

            foreach (Certificate::query()->where('domain_id', $domainId)->where('state', 'active')->get() as $certificate) {
                app(CertificateStore::class)->revoke($certificate, 'the project or organisation it served was deleted (SPEC 8.2.8)');
                $revoked++;
            }

            app(Domains::class)->release($domain);
            $released++;
        }

        $scopes = DB::table('search_mount_scopes')->whereIn('project_id', $projectIds)->delete();

        Audit::record(
            action: 'deletion.withdrawn',
            actorType: $actor === null ? ActorType::System : ActorType::User,
            organisationId: $organisationId,
            actorId: $actor?->id,
            subjectType: 'organisation',
            subjectId: $organisationId,
            payload: [
                'projects' => count($projectIds),
                'mounts_removed' => $mountsRemoved,
                'domains_released' => $released,
                'certificates_revoked' => $revoked,
                'search_scopes_removed' => $scopes,
            ],
        );

        return [
            'mounts_removed' => $mountsRemoved,
            'domains_released' => $released,
            'certificates_revoked' => $revoked,
            'search_scopes_removed' => $scopes,
        ];
    }
}
