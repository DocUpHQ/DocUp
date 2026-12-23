<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Models;

use App\Auth\MfaEnforcement;
use App\Auth\Tenancy;
use App\Auth\TenancyPosture;
use App\Concerns\HasUuidKey;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * The tenancy boundary itself (§8.2.1).
 *
 * `final` for the reason given on {@see User}: DocUp has no single-table
 * inheritance anywhere in §10.
 *
 * @property-read string $id
 * @property string $name
 * @property string $slug
 * @property string $default_timezone
 * @property bool $mfa_required 🛑 §8.13.4, per organisation; read through
 *                              {@see MfaEnforcement}, which applies the
 *                              installation switch that dominates it
 */
#[Tenancy(
    TenancyPosture::Installation,
    because: 'This table IS the tenancy root. Its `id` is the organisation id, so there is no '
        .'`organisation_id` to filter on and BelongsToOrganisation cannot apply. Which '
        .'organisations a person may see is decided by their role assignments, not by the '
        .'global scope — and deliberately so: the installation owner must be able to '
        .'enumerate every tenant.'
)]
#[Fillable(['name', 'slug', 'default_timezone'])]
final class Organisation extends Model
{
    use HasUuidKey;
    use SoftDeletes;

    /**
     * 🛑 §8.22.13: UTC `DATETIME(3)`, never `TIMESTAMP`.
     *
     * The column stores milliseconds, but a time saved through a model does
     * not keep them: Laravel's query grammar formats a date as `Y-m-d H:i:s`
     * whatever the cast says, so it is written as `.000` (RM-781, B34-7).
     * Code that orders by a model-written time therefore breaks ties by id,
     * as SelectorResolver does.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'created_at' => 'datetime:Y-m-d H:i:s.v',
            'updated_at' => 'datetime:Y-m-d H:i:s.v',
            'deleted_at' => 'datetime:Y-m-d H:i:s.v',
            /*
             * 🛑 §8.13.4's organisation switch. Cast, because MySQL hands back
             * `0`/`1` and `App\Auth\MfaEnforcement` compares strictly — a
             * truthiness check here would be one place where `"0"` is true.
             *
             * Read it through {@see \App\Auth\MfaEnforcement}, never directly:
             * the installation switch dominates, so this column alone does not
             * say whether enforcement is on.
             */
            'mfa_required' => 'boolean',
        ];
    }

    /** @return HasMany<Project, $this> */
    public function projects(): HasMany
    {
        return $this->hasMany(Project::class);
    }

    /** @return HasMany<Team, $this> */
    public function teams(): HasMany
    {
        return $this->hasMany(Team::class);
    }
}
