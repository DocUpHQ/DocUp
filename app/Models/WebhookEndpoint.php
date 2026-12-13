<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Models;

use App\Auth\Tenancy;
use App\Auth\TenancyPosture;
use App\Concerns\BelongsToOrganisation;
use App\Concerns\HasUuidKey;
use App\Notifications\NotificationEvent;
use App\Webhooks\Outgoing\WebhookShape;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One outbound destination, and the secret that proves DocUp wrote a body
 * (§8.19.4).
 *
 * 🛑 **This model cannot produce a plaintext secret**, for the reason
 * {@see WebhookIntegration} gives: unsealing is
 * `App\Webhooks\Outgoing\EndpointSecrets`' job, and a model accessor that
 * decrypted would be reachable from any `->endpoint->...` chain, template
 * included.
 *
 * @property-read string $id
 * @property string $organisation_id
 * @property string|null $project_id
 * @property string $url
 * @property string|null $label
 * @property list<string> $events
 * @property WebhookShape $shape
 * @property int $envelope_version
 * @property string $kek_fingerprint
 * @property string $wrapped_key
 * @property string $ciphertext
 * @property int|null $previous_envelope_version
 * @property string|null $previous_kek_fingerprint
 * @property string|null $previous_wrapped_key
 * @property string|null $previous_ciphertext
 * @property Carbon|null $previous_expires_at
 * @property string $state
 * @property int $consecutive_failures
 * @property Carbon|null $last_delivery_at
 * @property Carbon|null $last_success_at
 * @property Carbon|null $rotated_at
 */
#[Tenancy(TenancyPosture::OrganisationScoped)]
final class WebhookEndpoint extends Model
{
    use BelongsToOrganisation;
    use HasUuidKey;

    /**
     * 🛑 Hidden so `toArray()`, `toJson()`, an Inertia prop and a stray
     * `dd()` all omit both envelopes. §8.19.4's secret is never returned by
     * any API after the one call that mints it.
     *
     * @var list<string>
     */
    protected $hidden = [
        'wrapped_key', 'ciphertext', 'kek_fingerprint', 'envelope_version',
        'previous_wrapped_key', 'previous_ciphertext', 'previous_kek_fingerprint',
        'previous_envelope_version',
    ];

    /** @var array<string, mixed> */
    protected $attributes = [
        'state' => 'active',
        'shape' => 'docup',
        'consecutive_failures' => 0,
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'events' => 'array',
            'shape' => WebhookShape::class,
            'consecutive_failures' => 'integer',
            'envelope_version' => 'integer',
            'previous_envelope_version' => 'integer',
            'previous_expires_at' => 'datetime:Y-m-d H:i:s.v',
            'last_delivery_at' => 'datetime:Y-m-d H:i:s.v',
            'last_success_at' => 'datetime:Y-m-d H:i:s.v',
            'rotated_at' => 'datetime:Y-m-d H:i:s.v',
            'created_at' => 'datetime:Y-m-d H:i:s.v',
            'updated_at' => 'datetime:Y-m-d H:i:s.v',
        ];
    }

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /** @return HasMany<WebhookDelivery, $this> */
    public function deliveries(): HasMany
    {
        return $this->hasMany(WebhookDelivery::class, 'endpoint_id');
    }

    /** Whether deliveries are made to the endpoint, which a person or its own failures can stop. */
    public function isActive(): bool
    {
        return $this->state === 'active';
    }

    /**
     * Whether this endpoint asked for an event.
     *
     * 🛑 The subscription test is here and the *deliverability* test is on
     * {@see NotificationEvent::deliverableToWebhook()}, which is the
     * distinction that matters: an operator may list any event, and a mail-only
     * event listed by an optimistic operator must still never leave over a
     * webhook. Both are consulted by `App\Webhooks\Outgoing\OutgoingWebhooks`,
     * and neither can be satisfied by the other.
     */
    public function subscribesTo(NotificationEvent $event): bool
    {
        return in_array($event->value, $this->events, true);
    }

    /** Whether the rotation overlap of §8.19.4 is still open. */
    public function hasOverlappingSecret(): bool
    {
        return $this->previous_ciphertext !== null
            && $this->previous_expires_at instanceof Carbon
            && $this->previous_expires_at->isFuture();
    }
}
