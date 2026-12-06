<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Models;

use App\Auth\Tenancy;
use App\Auth\TenancyPosture;
use App\Concerns\BelongsToOrganisation;
use App\Concerns\HasUuidKey;
use App\Previews\PreviewVersions;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * The pull request a preview version belongs to (§8.20).
 *
 * 🛑 This is linkage, not the preview itself. The preview **is** the
 * `project_versions` row (§8.20.1), and everything that serves it — the
 * resolver, `EffectiveAccess`, the manifest pointer — reads that row and
 * knows nothing about this one. Keeping it that way is the whole reason a
 * preview inherits every access guarantee the product already has instead of
 * needing them re-implemented for a second kind of servable thing.
 *
 * So: nothing on the serving path may read this table. It exists for
 * admission (which pull request, which commit, fork or not), for the comment
 * we post back, and for expiry.
 *
 * @property-read string $id
 * @property string $organisation_id
 * @property string $project_id
 * @property string $project_version_id the ephemeral version this preview is
 * @property string $base_version_id the version whose mounts were cloned
 * @property string|null $integration_id
 * @property string|null $component_mount_id the first mount re-pinned to the head commit (§8.20.1)
 * @property string $provider
 * @property string $repository_full_name the provider's own owner/name, unparsed
 * @property int $number the pull request number at the provider
 * @property string $head_ref
 * @property string $head_sha
 * @property bool $from_fork 🛑 §8.20.2, decided at admission and never recomputed
 * @property string $state open or closed
 * @property Carbon|null $closed_at
 * @property Carbon|null $artifacts_purge_after 🛑 §8.20.4, close + 7 days
 * @property Carbon|null $artifacts_purged_at
 * @property string|null $comment_external_ref
 */
#[Tenancy(TenancyPosture::OrganisationScoped)]
final class VersionPreview extends Model
{
    use BelongsToOrganisation;
    use HasUuidKey;

    /**
     * 🛑 Nothing is mass-assignable.
     *
     * `from_fork` decides whether a build receives credentials (§8.20.2), and
     * `project_version_id` decides which version a reviewer is shown. Neither
     * may ever be set from request input, and the cheapest way to guarantee
     * that is for this model to have no fillable attributes at all: every
     * write goes through {@see PreviewVersions}, which is the sole call site.
     *
     * 🛑 `['*']`, not `['id', 'id_text']`. Laravel treats a non-empty
     * `$guarded` as a deny-list and everything absent from it as fillable,
     * so naming two columns made the other nineteen — `from_fork` included —
     * mass-assignable, while the paragraph above claimed the opposite. The
     * sole-call-site rule is a convention; this is the enforcement.
     * `forceFill()` is unaffected, which is what {@see PreviewVersions}
     * uses throughout.
     */
    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'number' => 'integer',
            'from_fork' => 'boolean',
            'closed_at' => 'datetime',
            'artifacts_purge_after' => 'datetime',
            'artifacts_purged_at' => 'datetime',
        ];
    }

    /**
     * The ephemeral version this preview is.
     *
     * @return BelongsTo<ProjectVersion, $this>
     */
    public function version(): BelongsTo
    {
        return $this->belongsTo(ProjectVersion::class, 'project_version_id');
    }

    /**
     * The version whose mounts were cloned.
     *
     * @return BelongsTo<ProjectVersion, $this>
     */
    public function baseVersion(): BelongsTo
    {
        return $this->belongsTo(ProjectVersion::class, 'base_version_id');
    }

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}
