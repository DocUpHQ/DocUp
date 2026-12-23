<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Models;

use App\Auth\Tenancy;
use App\Auth\TenancyPosture;
use App\Concerns\BelongsToOrganisation;
use App\Concerns\HasUuidKey;
use App\Domains\DomainRejection;
use App\Domains\Domains;
use App\Previews\PreviewHosts;
use App\Serving\RoutingSnapshotLoader;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Where a project is served on a hostname (§8.10.1, §10.5).
 *
 * The serving path reads the table through
 * {@see App\Serving\RoutingSnapshotLoader} and never through Eloquent,
 * because §8.9.1 requires the resolver to take a pre-loaded snapshot.
 * This model is the **write** side, and §8.2.6's collections use it,
 * because a collection member is a `domain_mounts` row: "Every hosting shape —
 * … path-prefix portal, collection grouping and preview host — MUST be a
 * `domain_mounts` row keyed `(domain_id, path_prefix)`."
 *
 * Domain claiming, verification and the rest of §8.10 are `App\Domains`'.
 * Mounting a project on a domain that already exists is not that,
 * and the two are kept apart deliberately: nothing here creates or verifies a
 * `domains` row.
 *
 * 🛑 `canonical_for_project_id` and `is_indexable` are generated columns and
 * the application never writes them — MySQL rejects an INSERT naming a STORED
 * generated column. Listed in `$guarded`, which means fill() drops them WITHOUT
 * an error; forceFill() would send them, and MySQL refuses that (RM-781,
 * B34-6).
 *
 * @property-read string $id
 * @property string $organisation_id
 * @property string $domain_id
 * @property string $project_id
 * @property string $path_prefix '' at the host root
 * @property string $mode §8.10.2; canonical, serve or redirect
 * @property string $mount_exposure 🛑 §12.3's lattice plus `inherit`; narrowing only
 * @property-read bool $is_indexable derived from `mode = 'canonical'`
 * @property string|null $version_scope §10.5's version allowlist, JSON; null is
 *                                      every version. 🛑 Deliberately uncast —
 *                                      {@see PreviewHosts} writes
 *                                      it with an explicit `json_encode` and
 *                                      {@see RoutingSnapshotLoader}
 *                                      reads it with an explicit decode, and two
 *                                      writers agreeing matters more than one of
 *                                      them being prettier. 🛑 §8.20.2 refuses a
 *                                      preview slug here; see
 *                                      {@see DomainRejection::PreviewVersionNotMountable}.
 * @property int $position
 */
#[Tenancy(TenancyPosture::OrganisationScoped)]
#[Fillable(['path_prefix', 'mode', 'mount_exposure', 'position'])]
final class DomainMount extends Model
{
    use BelongsToOrganisation;
    use HasUuidKey;

    /** @var list<string> */
    protected $guarded = ['id', 'canonical_for_project_id', 'is_indexable'];

    /** @var array<string, mixed> */
    protected $attributes = [
        'path_prefix' => '',
        'mode' => 'serve',
        'mount_exposure' => 'inherit',
        'position' => 0,
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'is_indexable' => 'boolean',
            'position' => 'integer',
            'created_at' => 'datetime:Y-m-d H:i:s.v',
            'updated_at' => 'datetime:Y-m-d H:i:s.v',
        ];
    }

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * The hostname this mount hangs off.
     *
     * For {@see Domains::unmount()}, which has
     * to reconcile §8.10.20's shared-origin flag on the *domain* after removing
     * one of its mounts. Resolving it by key there instead would have put a
     * second lookup of this foreign key in a service that already has the row.
     *
     * @return BelongsTo<Domain, $this>
     */
    public function domain(): BelongsTo
    {
        return $this->belongsTo(Domain::class);
    }
}
