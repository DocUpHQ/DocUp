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
use App\Notifications\NotificationChannel;
use App\Notifications\NotificationEvent;
use App\Notifications\Subscriptions;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One answer to "send me X about Y over Z" (§8.18.1, §8.18.4).
 *
 * 🛑 **Opt-in only; there is no "off" row.** A table of negative rows cannot
 * express "only this one" without enumerating every event that exists today,
 * so a case added to {@see NotificationEvent} in a later phase would start
 * mailing people who had opted out of everything. An absent row is silence,
 * and silence is the fail-closed answer for a notification.
 *
 * `project_id` and `event` are nullable **wildcards**, not unknowns:
 * `project_id` null means every project in the organisation, `event` null means
 * every event in the catalogue. {@see Subscriptions} is the
 * one place that resolves them, because a wildcard resolved in two places is a
 * wildcard that means two things.
 *
 * @property-read string $id
 * @property string $organisation_id
 * @property string $user_id
 * @property string|null $project_id
 * @property NotificationEvent|null $event
 * @property NotificationChannel $channel
 * @property DigestCadence $digest
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Tenancy(TenancyPosture::OrganisationScoped)]
final class NotificationSubscription extends Model
{
    use BelongsToOrganisation;
    use HasUuidKey;

    /** @var list<string> */
    protected $fillable = [
        'organisation_id',
        'user_id',
        'project_id',
        'event',
        'channel',
        'digest',
    ];

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * Whether this subscription covers an event on a project.
     *
     * 🛑 The wildcard semantics, in one method so the resolver and the
     * preference centre agree. A null column matches everything; a set column
     * matches itself. Nothing matches by absence.
     */
    public function covers(NotificationEvent $event, ?string $projectId): bool
    {
        if ($this->event !== null && $this->event !== $event) {
            return false;
        }

        if ($this->project_id === null) {
            return true;
        }

        return $projectId !== null && hash_equals($this->project_id, $projectId);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'event' => NotificationEvent::class,
            'channel' => NotificationChannel::class,
            'digest' => DigestCadence::class,
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }
}
