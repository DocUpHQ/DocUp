<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Models;

use App\Auth\Tenancy;
use App\Auth\TenancyPosture;
use App\Concerns\BelongsToOrganisation;
use App\Concerns\HasUuidKey;
use App\Domains\HeaderPolicies;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * One §8.10.22 per-domain response header (§10.5).
 *
 * 🛑 Nothing here validates, for {@see RedirectRule}'s reason and one of its
 * own: the two rules that make this row safe — §8.10.22's allowlist and the
 * refusal of a value carrying CR or LF — live in {@see HeaderPolicies}, which
 * is the only writer. A mutator that enforced them would be a second place
 * they lived, reachable by `create()` from anywhere, and a header value
 * containing `\r\n` is response splitting: the attacker appends headers and a
 * body of their choosing to a response the reader trusts.
 *
 * @property-read string $id
 * @property string $organisation_id
 * @property string $domain_id
 * @property string $name lowercase, an allowlist member (§8.10.22)
 * @property string $value
 * @property bool $enabled
 */
#[Tenancy(TenancyPosture::OrganisationScoped)]
#[Fillable(['name', 'value', 'enabled'])]
final class HttpHeaderPolicy extends Model
{
    use BelongsToOrganisation;
    use HasUuidKey;

    /** @var list<string> */
    protected $guarded = ['id'];

    /** @var array<string, mixed> */
    protected $attributes = [
        'enabled' => true,
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'created_at' => 'datetime:Y-m-d H:i:s.v',
            'updated_at' => 'datetime:Y-m-d H:i:s.v',
        ];
    }
}
