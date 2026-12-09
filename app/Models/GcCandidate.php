<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Models;

use App\Artifacts\GarbageCollector;
use App\Auth\Tenancy;
use App\Auth\TenancyPosture;
use App\Concerns\BelongsToOrganisation;
use App\Concerns\HasUuidKey;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A build whose objects §8.8.9's collector has observed unreferenced.
 *
 * 🛑 One row is **one observation**, not a decision. The row exists so the
 * second phase can ask the question again at a different time: liveness is a
 * property of pointers that move (§8.8.4's compare-and-swap, §8.8.5's
 * rollback), so one look is not evidence. {@see GarbageCollector}
 * holds the rules; this is only where the first look is written down.
 *
 * @property-read string $id
 * @property string $organisation_id
 * @property string $build_id
 * @property string $state `marked` or `quarantined`
 * @property Carbon $marked_at
 * @property Carbon|null $swept_at
 * @property Carbon|null $grace_until
 * @property string|null $sweep_id
 * @property int|null $bytes
 * @property string $reason
 */
#[Tenancy(TenancyPosture::OrganisationScoped)]
final class GcCandidate extends Model
{
    use BelongsToOrganisation;
    use HasUuidKey;

    /** @var list<string> */
    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'marked_at' => 'datetime:Y-m-d H:i:s.v',
            'swept_at' => 'datetime:Y-m-d H:i:s.v',
            'grace_until' => 'datetime:Y-m-d H:i:s.v',
            'created_at' => 'datetime:Y-m-d H:i:s.v',
            'updated_at' => 'datetime:Y-m-d H:i:s.v',
            'bytes' => 'integer',
        ];
    }

    /** @return BelongsTo<Build, $this> */
    public function build(): BelongsTo
    {
        return $this->belongsTo(Build::class);
    }
}
