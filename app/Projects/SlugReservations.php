<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Projects;

use App\Models\Project;
use App\Support\Uuid;
use Illuminate\Support\Facades\DB;

/**
 * §8.2.8: a deleted project's slug is never used again in its organisation.
 *
 * 🛑 RM-517. The reservation is the only record of the slug that survives
 * the purge, and until this class nothing read it: a purged project's slug
 * could be created again, so old links and bookmarks opened different content
 * under an address readers already trusted. And the API's deletion went
 * through {@see Projects::delete()}, which never wrote one. Both deletions now
 * reserve here, and {@see Projects::create()} asks here.
 */
final class SlugReservations
{
    /**
     * Reserve a project's slug. Idempotent, so a repeated deletion is not an
     * error. Call it inside the deletion's own transaction: written after it,
     * a crash between the two would free the slug.
     */
    public static function reserve(Project $project): void
    {
        DB::table('project_slug_reservations')->insertOrIgnore([
            'id' => Uuid::v7(),
            'organisation_id' => $project->organisation_id,
            'slug' => $project->slug,
            'former_project_id' => $project->id,
            'reserved_at' => now(),
        ]);
    }

    /**
     * Whether a slug was held by a deleted project in this organisation.
     *
     * @param  string  $organisationId  raw 16 bytes
     */
    public static function isReserved(string $organisationId, string $slug): bool
    {
        return DB::table('project_slug_reservations')
            ->where('organisation_id', $organisationId)
            ->where('slug', $slug)
            ->exists();
    }
}
