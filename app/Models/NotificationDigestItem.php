<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Models;

use App\Auth\Tenancy;
use App\Auth\TenancyPosture;
use App\Concerns\BelongsToOrganisation;
use App\Concerns\HasUuidKey;
use App\Notifications\DigestCadence;
use App\Notifications\NotificationEvent;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One fact waiting for a digest (§8.18.4).
 *
 * 🛑 **A fact, never a rendered message.** The row holds the event and its
 * identifiers, so a digest rendered a day later says what is true then. A
 * stored message body would tell an operator a build is failing that has since
 * recovered, which is worse than saying nothing — it sends them to look at a
 * green build and distrust the next red one.
 *
 * @property-read string $id
 * @property string $organisation_id
 * @property string $user_id
 * @property string|null $project_id
 * @property NotificationEvent $event
 * @property array<string, mixed> $payload
 * @property DigestCadence $digest
 * @property Carbon|null $sent_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Tenancy(TenancyPosture::OrganisationScoped)]
final class NotificationDigestItem extends Model
{
    use BelongsToOrganisation;
    use HasUuidKey;

    /** @var list<string> */
    protected $fillable = [
        'organisation_id',
        'user_id',
        'project_id',
        'event',
        'payload',
        'digest',
        'sent_at',
    ];

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'event' => NotificationEvent::class,
            'payload' => 'array',
            'digest' => DigestCadence::class,
            'sent_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }
}
