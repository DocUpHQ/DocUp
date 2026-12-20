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
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One API reference in a build (§8.23.1, §10.10).
 *
 * Written once, at ingest, by the publisher, and immutable with its build:
 * a different document is a different build. The bundle itself is in the
 * artifact store at `html/openapi/<name>/openapi.json`; this row is what the
 * dashboard and the reference page's settings read without touching it.
 *
 * @property-read string $id
 * @property string $organisation_id
 * @property string $build_id
 * @property string $name
 * @property string $openapi_version
 * @property string $title
 * @property int $operation_count
 * @property string $bundle_sha256
 * @property int $bundle_bytes
 * @property list<string>|null $advisory_findings
 * @property list<array<string, mixed>>|null $nav_json
 * @property list<string>|null $servers
 */
#[Tenancy(TenancyPosture::OrganisationScoped)]
#[Fillable([
    'name', 'openapi_version', 'title', 'operation_count', 'bundle_sha256', 'bundle_bytes', 'advisory_findings', 'nav_json', 'servers',
])]
final class ApiReference extends Model
{
    use BelongsToOrganisation;
    use HasUuidKey;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'operation_count' => 'integer',
            'bundle_bytes' => 'integer',
            'advisory_findings' => 'array',
            'nav_json' => 'array',
            'servers' => 'array',
            'created_at' => 'datetime:Y-m-d H:i:s.v',
            'updated_at' => 'datetime:Y-m-d H:i:s.v',
        ];
    }

    /** @return BelongsTo<Build, $this> */
    public function build(): BelongsTo
    {
        return $this->belongsTo(Build::class);
    }
}
