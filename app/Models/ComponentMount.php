<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Models;

use App\Auth\AccessLevel;
use App\Auth\Tenancy;
use App\Auth\TenancyPosture;
use App\Composition\SelectorKind;
use App\Concerns\BelongsToOrganisation;
use App\Concerns\HasUuidKey;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One component mounted into one version at one path (§8.7, §10.2).
 *
 * 🛑 `mount_path_hash` and `primary_marker` are STORED generated columns and the
 * application never writes them. `mount_path_hash` is what the unique index is
 * over (§9.1.5), because a 255-byte utf8mb4 column is 1,020 bytes and combined
 * with the version key approaches InnoDB's index limit; `primary_marker` is the
 * §18.21 idiom that makes "at most one primary mount per version" a database
 * constraint rather than application code with a race window. Both are listed in
 * `$guarded`, which means fill() leaves them out WITHOUT an error: Laravel
 * drops a guarded attribute silently. forceFill() would send them, and MySQL
 * refuses that. The comment here once said the guard made a write fail loudly;
 * it does not (RM-781, B34-6).
 *
 * @property-read string $id
 * @property string $organisation_id
 * @property string $project_version_id
 * @property string $component_id
 * @property string $mount_path
 * @property string|null $base_url_mode §8.7.11; null takes the component's default
 * @property string $selector_kind §8.7.5; see {@see SelectorKind}
 * @property string|null $selector_value
 * @property string|null $mirror_fallback §8.7.5; only `mirror_label` reads it
 * @property bool $shadowing_override 🛑 §8.7.15; audited, per mount
 * @property bool $is_required
 * @property bool $is_primary
 * @property AccessLevel $min_access_snapshot
 */
#[Tenancy(TenancyPosture::OrganisationScoped)]
#[Fillable([
    'mount_path', 'selector_kind', 'selector_value', 'mirror_fallback',
    'is_required', 'is_primary', 'shadowing_override', 'min_access_snapshot',
])]
final class ComponentMount extends Model
{
    use BelongsToOrganisation;
    use HasUuidKey;

    /**
     * @var list<string>
     *
     * The two generated columns. MySQL rejects an INSERT that names a STORED
     * generated column, so without this an attempt to set one would surface as
     * a query error rather than as the programming mistake it is.
     */
    protected $guarded = ['id', 'mount_path_hash', 'primary_marker'];

    /** @var array<string, mixed> */
    protected $attributes = [
        'mount_path' => '',
        'selector_kind' => 'latest_success',
        'is_required' => true,
        'is_primary' => false,
        'shadowing_override' => false,
        'min_access_snapshot' => 'members',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'is_required' => 'boolean',
            'is_primary' => 'boolean',
            'shadowing_override' => 'boolean',
            'min_access_snapshot' => AccessLevel::class,
            'created_at' => 'datetime:Y-m-d H:i:s.v',
            'updated_at' => 'datetime:Y-m-d H:i:s.v',
        ];
    }

    /** @return BelongsTo<Component, $this> */
    public function component(): BelongsTo
    {
        return $this->belongsTo(Component::class);
    }

    /** @return BelongsTo<ProjectVersion, $this> */
    public function projectVersion(): BelongsTo
    {
        return $this->belongsTo(ProjectVersion::class);
    }
}
