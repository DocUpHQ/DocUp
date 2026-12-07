<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Models;

use App\Auth\Tenancy;
use App\Auth\TenancyPosture;
use App\Concerns\HasUuidKey;
use App\Notifications\NotificationEvent;
use App\Notifications\SuppressionReason;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * An address the send path may not write to (§8.18.4).
 *
 * 🛑 **Separate from the subscription, deliberately.** A bounce must not delete
 * a subscription: the operator did ask for the mail, and silently losing the
 * request means fixing the mailbox does not restore the notification and
 * nobody remembers why. Suppression is a layer the send path consults and an
 * operator can clear.
 *
 * 🛑 Not organisation-scoped as a posture, because a hard bounce is a fact
 * about a mailbox rather than about a tenant, and the same address may be a
 * member of several organisations. `organisation_id` is nullable for exactly
 * that: null is installation-wide.
 *
 * @property-read string $id
 * @property string|null $organisation_id
 * @property string $address
 * @property SuppressionReason $reason
 * @property NotificationEvent|null $event
 * @property Carbon|null $expires_at
 * @property string|null $detail
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Tenancy(TenancyPosture::Installation, because: '🛑 §8.18.4: a bounce is a fact about a '
    .'mailbox, not about a tenant, and the same address may belong to several organisations. '
    .'Scoping this table would let a hard bounce recorded in one organisation keep mailing a dead '
    .'address from another, which is how a sender reputation is lost — and the mail that then '
    ."stops arriving is everyone's. The nullable `organisation_id` carries the narrower case for "
    ."an operator who suppresses one tenant's notifications without touching the mailbox.")]
final class NotificationSuppression extends Model
{
    use HasUuidKey;

    /** @var list<string> */
    protected $fillable = [
        'organisation_id',
        'address',
        'reason',
        'event',
        'expires_at',
        'detail',
    ];

    /**
     * Whether this row still suppresses an event now.
     *
     * 🛑 A null `expires_at` is permanent and a past one is spent, which is
     * what separates a mailbox full for a day from a mailbox that no longer
     * exists. Collapsing the two would either stop a build-failure email
     * forever over one full inbox, or retry a dead address until the
     * transport's reputation service notices.
     */
    public function suppresses(NotificationEvent $event, ?Carbon $now = null): bool
    {
        if ($this->event !== null && $this->event !== $event) {
            return false;
        }

        return $this->expires_at === null || $this->expires_at->isAfter($now ?? Carbon::now());
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'event' => NotificationEvent::class,
            'reason' => SuppressionReason::class,
            'expires_at' => 'datetime',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }
}
