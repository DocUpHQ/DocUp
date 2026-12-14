<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Models;

use App\Auth\AccessLevel;
use App\Auth\Tenancy;
use App\Auth\TenancyPosture;
use App\Concerns\BelongsToOrganisation;
use App\Concerns\HasUuidKey;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A unit of documentation that can be mounted into versions (§7.2, §10.2).
 *
 * A project starts with exactly one — the degenerate case §17 names — with
 * a single primary mount at `mount_path=''`. The table exists from the
 * start because `builds.component_id` and `manifest_builds` have no meaning
 * without it, and retrofitting the component layer under a live serving
 * path is the un-retrofittable change §17's Phase 00 forbids.
 *
 * 🛑 `min_access` is a **ceiling** (§8.7.7), not a grant: mounting is refused
 * when a component demands more protection than the version would give it. It
 * defaults to `members` so that a component created before anyone thinks about
 * access cannot be the thing that publishes it.
 *
 * @property-read string $id
 * @property string $organisation_id
 * @property string $key
 * @property string|null $owner_team_id 🛑 §8.7.8; null means organisation-owned
 * @property string|null $canonical_project_id §10.2's cross-reference fallback
 *                                             target, and the project an
 *                                             upload created the component
 *                                             for: the one project that may
 *                                             write it whoever else mounts it
 *                                             (RM-211)
 * @property string $name
 * @property AccessLevel $min_access
 * @property string $default_base_url_mode §8.7.11; a mount may override it
 * @property string $build_context_mode §8.4.12; `agnostic`, or `project_bound`, which the pipeline refuses
 * @property string $state
 */
#[Tenancy(TenancyPosture::OrganisationScoped)]
#[Fillable(['key', 'name', 'min_access', 'default_base_url_mode', 'collision_policy', 'suggested_mount_path'])]
final class Component extends Model
{
    use BelongsToOrganisation;
    use HasUuidKey {
        resolveRouteBinding as resolveRouteBindingByUuid;
    }
    use SoftDeletes;

    /** @var array<string, mixed> */
    protected $attributes = [
        'min_access' => 'members',
        'default_base_url_mode' => 'relative',
        'collision_policy' => 'fail',
        'state' => 'active',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'min_access' => AccessLevel::class,
            'created_at' => 'datetime:Y-m-d H:i:s.v',
            'updated_at' => 'datetime:Y-m-d H:i:s.v',
            'deleted_at' => 'datetime:Y-m-d H:i:s.v',
        ];
    }

    /** @return HasMany<ComponentMount, $this> */
    public function mounts(): HasMany
    {
        return $this->hasMany(ComponentMount::class);
    }

    /**
     * §8.7.1's "current location": where this component's documentation
     * lives right now.
     *
     * A list rather than one row because §8.7.22's distributed component
     * [P2] merges several sources under a `module` namespace. Until that
     * ships there is exactly one, and callers that need "the" source take
     * the first — stated here so the plural is not read as support for a
     * feature that does not exist yet.
     *
     * @return HasMany<ComponentSource, $this>
     */
    public function sources(): HasMany
    {
        return $this->hasMany(ComponentSource::class);
    }

    /** @return HasMany<Build, $this> */
    public function builds(): HasMany
    {
        return $this->hasMany(Build::class);
    }

    /**
     * Resolve a route parameter by `key` **or** by UUID (§8.19.1).
     *
     * 🛑 The same arrangement {@see Project::resolveRouteBinding()} documents
     * at length, and here for a sharper reason: §8.7.1 makes the component
     * **key** the repository-independent identity an author writes in
     * `.docup.yaml`, so it is the name a provisioning script already has. An
     * API that accepted only the generated UUID would make every script read a
     * creation response and keep a mapping, which is a mapping that goes stale.
     *
     * Safe for the reason the project's version is: resolution runs through
     * §8.2.1's global scope, so neither form reaches outside the declared
     * tenant. A key can never look like a UUID, so the namespaces cannot
     * collide, and `HasUuidKey` returns null rather than throwing for a
     * non-UUID — which keeps an invalid key a 404 instead of a 500 (ADR 0006).
     *
     * @param  mixed  $field  `mixed` for contravariance with UrlRoutable
     */
    public function resolveRouteBinding(mixed $value, mixed $field = null): ?Model
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        $byUuid = $this->resolveRouteBindingByUuid($value, $field);

        if ($byUuid !== null) {
            return $byUuid;
        }

        return self::query()->where('key', $value)->first();
    }
}
