<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Models;

use App\Auth\Tenancy;
use App\Auth\TenancyPosture;
use App\Concerns\BelongsToOrganisation;
use App\Concerns\HasUuidKey;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One attempt history for one event sent to one endpoint — §8.19.4's delivery
 * log and, in the `dead` state, its dead-letter queue.
 *
 * 🛑 **The body is stored, not rebuilt.** `body` holds the exact bytes the
 * first attempt signed, so every retry sends an identical payload with an
 * identical signature and a replay is genuinely a replay. Rebuilding the
 * payload at send time would mean a retry carrying a newer view of the world
 * than the event it claims to be — a `build.failed` delivery that retried
 * after the version was deleted would describe a version that no longer
 * exists, or fail to build at all.
 *
 * @property-read string $id
 * @property string $organisation_id
 * @property string $endpoint_id
 * @property string $event
 * @property string $body
 * @property int $attempts
 * @property string $state
 * @property Carbon|null $next_attempt_at
 * @property Carbon|null $last_attempt_at
 * @property Carbon|null $delivered_at
 * @property Carbon|null $dead_lettered_at
 * @property int|null $response_status
 * @property string|null $failure
 * @property string|null $replay_of_id
 */
#[Tenancy(TenancyPosture::OrganisationScoped)]
final class WebhookDelivery extends Model
{
    use BelongsToOrganisation;
    use HasUuidKey;

    /** @var array<string, mixed> */
    protected $attributes = [
        'state' => 'pending',
        'attempts' => 0,
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'attempts' => 'integer',
            'response_status' => 'integer',
            'next_attempt_at' => 'datetime:Y-m-d H:i:s.v',
            'last_attempt_at' => 'datetime:Y-m-d H:i:s.v',
            'delivered_at' => 'datetime:Y-m-d H:i:s.v',
            'dead_lettered_at' => 'datetime:Y-m-d H:i:s.v',
            'created_at' => 'datetime:Y-m-d H:i:s.v',
            'updated_at' => 'datetime:Y-m-d H:i:s.v',
        ];
    }

    /** @return BelongsTo<WebhookEndpoint, $this> */
    public function endpoint(): BelongsTo
    {
        return $this->belongsTo(WebhookEndpoint::class, 'endpoint_id');
    }

    /** @return BelongsTo<WebhookDelivery, $this> the delivery this one repeats */
    public function replayOf(): BelongsTo
    {
        return $this->belongsTo(self::class, 'replay_of_id');
    }

    /** Nothing further will be attempted: delivered, or dead-lettered. */
    public function isTerminal(): bool
    {
        return $this->state === 'delivered' || $this->state === 'dead';
    }

    /** 🛑 §8.19.4's dead-letter queue is this state, not a second table. */
    public function isDeadLettered(): bool
    {
        return $this->state === 'dead';
    }
}
