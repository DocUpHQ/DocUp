<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Models;

use App\Auth\Tenancy;
use App\Auth\TenancyPosture;
use App\Concerns\BelongsToOrganisation;
use App\Concerns\HasUuidKey;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * §8.23.4's renderer and §8.23.7's "Try it out" allowlist for a project,
 * or for one of its references (§10.10).
 *
 * 🛑 Server-side state: "never read from the repository (§4.3/3), and
 * changing it, like rebranding, needs no rebuild (G5)". `scope_key` is `''`
 * for the project's default and `<component id>/<reference name>` for an
 * override; see the migration for why the key is a column.
 *
 * @property-read string $id
 * @property string $organisation_id
 * @property string $project_id
 * @property string|null $component_id
 * @property string|null $reference_name
 * @property string $scope_key
 * @property string|null $renderer `redoc` or `swagger_ui`; null inherits the project's
 * @property list<string>|null $try_it_out_origins
 */
#[Tenancy(TenancyPosture::OrganisationScoped)]
#[Fillable(['renderer', 'try_it_out_origins'])]
final class ApiReferenceSetting extends Model
{
    use BelongsToOrganisation;
    use HasUuidKey;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'try_it_out_origins' => 'array',
            'created_at' => 'datetime:Y-m-d H:i:s.v',
            'updated_at' => 'datetime:Y-m-d H:i:s.v',
        ];
    }
}
