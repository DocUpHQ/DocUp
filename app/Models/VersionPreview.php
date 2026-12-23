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
use App\Source\Provider;
use Illuminate\Database\Eloquent\Builder;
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
 * @property string|null $base_version_id the version whose mounts were cloned; null once it was purged (RM-684)
 * @property string|null $integration_id
 * @property string|null $repository_id 🛑 §8.20.4: what the preview is found by (RM-587)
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
     * One pull request's previews, found by the repository it is in (RM-587).
     *
     * 🛑 By the repository, not its name. Found by provider and `owner/name`,
     * a renamed repository's previews were never closed, a namesake on
     * another host closed them, and a generic sender, whose name is free
     * text, could close any. A row from before the repository was recorded,
     * whose integration has since gone, is still found by its name.
     *
     * @param  string  $repositoryId  raw 16 bytes
     * @return Builder<self>
     */
    public static function ofPullRequest(string $repositoryId, string $provider, string $fullName, int $number): Builder
    {
        return self::query()
            ->where('number', $number)
            ->where(static fn (Builder $query): Builder => $query
                ->where('repository_id', $repositoryId)
                ->orWhere(static fn (Builder $legacy): Builder => $legacy
                    ->whereNull('repository_id')
                    ->where('provider', $provider)
                    ->where('repository_full_name', $fullName)));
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

    /**
     * 🛑 The ref the base repository keeps a preview version's pull request
     * head under, where its provider keeps one (RM-409); null for a version
     * that is no preview, and for a provider with no such ref.
     *
     * A fork's branch is in the fork, so its name finds nothing in the base
     * repository, or finds the base's own branch of that name: content the
     * contributor never wrote, which the plan refuses
     * (`pinned_commit_not_at_ref`). The provider's pull request ref holds the
     * head commit for a fork's pull request and a same-repository one alike,
     * so it is used for both, and `from_fork` decides credentials (§8.20.2)
     * and nothing else.
     */
    public static function pullRequestRefOf(ProjectVersion $version): ?string
    {
        $preview = self::query()->where('project_version_id', $version->id)->first();

        return $preview instanceof self ? Provider::tryFrom($preview->provider)?->pullRequestRef($preview->number) : null;
    }

    /**
     * The ref a preview's other mounts follow: its base version's (RM-604).
     *
     * 🛑 Never the pull request's branch. That branch is in the repository
     * the pull request is in, and only its mount is re-pinned to the head
     * commit; a primary mount in another repository was asked for the same
     * branch, which it does not have, and a sound pull request was marked
     * failed.
     *
     * @return string|null null when the version is not a preview, or its base has no ref
     */
    public static function baseRefOf(ProjectVersion $version): ?string
    {
        $preview = self::query()->where('project_version_id', $version->id)->first();
        $base = $preview instanceof self ? $preview->baseVersion()->first() : null;

        return $base instanceof ProjectVersion && is_string($base->ref_name) && $base->ref_name !== '' ? $base->ref_name : null;
    }

    /**
     * Whether a preview version shows a pull request from a fork.
     *
     * A preview whose row is missing counts as one: what it would build is
     * somebody's unreviewed code, and nobody can say whose.
     */
    public static function isFromAFork(ProjectVersion $version): bool
    {
        $preview = self::query()->where('project_version_id', $version->id)->first();

        return ! $preview instanceof self || $preview->from_fork === true;
    }
}
