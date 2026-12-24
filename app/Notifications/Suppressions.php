<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Notifications;

use App\Audit\ActorType;
use App\Audit\Audit;
use App\Audit\AuditPayloads;
use App\Auth\OrganisationContext;
use App\Models\NotificationSuppression;
use App\Support\Uuid;
use Illuminate\Support\Facades\DB;

/**
 * §8.18.4's unsubscribe and bounce handling, as the one place a stop is recorded.
 *
 * 🛑 **Keyed on the address, never on the user.** A bounce is a fact about a
 * mailbox and two accounts can share one; a renamed or re-pointed account
 * would otherwise keep writing to a dead address, and the SMTP server's
 * complaint would arrive about a user who no longer owns that mailbox.
 * {@see Notifications::isSuppressed()} reads it the same way.
 *
 * 🛑 **An unsubscribe is installation-wide by default**, which is why
 * `organisation_id` is nullable. Somebody who clicks "stop emailing me" in one
 * tenant's mail has said something about their mailbox, not about that tenant,
 * and an unsubscribe that only covered the organisation whose email happened
 * to carry the link is an unsubscribe the next tenant ignores.
 */
final class Suppressions
{
    /** @param  OrganisationContext  $context  reads across organisations */
    public function __construct(private readonly OrganisationContext $context) {}

    /**
     * Record a stop.
     *
     * @param  NotificationEvent|null  $event  null stops every event (§8.18.4)
     * @param  string|null  $organisationId  null is installation-wide
     */
    public function record(
        string $address,
        SuppressionReason $reason,
        ?NotificationEvent $event = null,
        ?string $organisationId = null,
        ?string $detail = null,
        ?string $actorId = null,
    ): NotificationSuppression {
        // §8.22.4 (RM-521): the change and its audit event commit together, or neither does.
        return DB::transaction(function () use ($address, $reason, $event, $organisationId, $detail, $actorId): NotificationSuppression {
            /*
             * 🛑 Found and updated rather than inserted, because the unique index
             * is on `(address, event, reason)` and MySQL treats the NULL `event`
             * as distinct — so a second "stop everything" would insert rather than
             * collide, and the first one's expiry would never be refreshed.
             */
            $existing = $this->context->acrossAllOrganisations(
                fn (): ?NotificationSuppression => NotificationSuppression::query()
                    ->where('address', $address)
                    ->where('reason', $reason->value)
                    ->when(
                        $event === null,
                        fn ($query) => $query->whereNull('event'),
                        fn ($query) => $query->where('event', $event?->value),
                    )
                    ->first(),
            );

            $suppression = $existing instanceof NotificationSuppression
                ? $existing
                : new NotificationSuppression;

            if (! $existing instanceof NotificationSuppression) {
                $suppression->forceFill(['id' => Uuid::v7()]);
            }

            $suppression->forceFill([
                'organisation_id' => $organisationId,
                'address' => $address,
                'reason' => $reason->value,
                'event' => $event?->value,
                /*
                 * A soft bounce expires; the other three do not. A mailbox that
                 * was full on Tuesday is not a mailbox to abandon, and a
                 * permanent record of a temporary failure is how a notification
                 * subsystem quietly stops telling somebody about their builds.
                 */
                'expires_at' => $reason->expires() ? now()->addHours($reason->hours()) : null,
                'detail' => $detail,
            ])->save();

            Audit::record(
                action: 'notification.suppressed',
                actorType: $actorId === null ? ActorType::System : ActorType::User,
                organisationId: $organisationId,
                actorId: $actorId,
                subjectType: 'notification_suppression',
                subjectId: $suppression->id,
                /*
                 * 🛑 The reason and the event, never the address. §8.18.4 makes a
                 * recipient list personal data with its own retention (§8.22.8),
                 * and the audit chain is insert-only — an address written here
                 * outlives the suppression row that an erasure would delete.
                 * `address_digest` is the join key an incident responder needs
                 * without the mailbox itself, keyed so that it cannot be
                 * matched by guessing (RM-800, B07-14).
                 */
                payload: [
                    'reason' => $reason->value,
                    'event' => $event?->value,
                    'address_digest' => AuditPayloads::addressDigest($address),
                    'expires' => $reason->expires(),
                ],
            );

            return $suppression;
        });
    }

    /**
     * Withdraw a stop: the "resubscribe" half of §8.18.4's unsubscribe.
     *
     * 🛑 Only an unsubscribe can be withdrawn this way. A hard bounce or a
     * complaint is the receiving side's statement about the mailbox, and
     * letting the sender clear it on request is how an installation gets its
     * domain's reputation ruined one retry at a time.
     */
    public function resume(string $address, ?NotificationEvent $event = null, ?string $actorId = null): int
    {
        // §8.22.4 (RM-521): the change and its audit event commit together, or neither does.
        return DB::transaction(function () use ($address, $event, $actorId): int {
            $removed = $this->context->acrossAllOrganisations(function () use ($address, $event): int {
                $deleted = NotificationSuppression::query()
                    ->where('address', $address)
                    ->where('reason', SuppressionReason::Unsubscribed->value)
                    ->when(
                        $event === null,
                        fn ($query) => $query->whereNull('event'),
                        fn ($query) => $query->where('event', $event?->value),
                    )
                    ->delete();

                /*
                 * 🛑 `Builder::delete()` is typed `mixed`, and §9.4 runs this
                 * namespace at level 9, which refuses the cast. Not a formality:
                 * the audit row below records `removed` as a count, and a
                 * `->delete()` answering anything else would have it claim a
                 * number nothing measured. The caller decides whether to tell the
                 * user that something happened from exactly this value.
                 */
                return is_int($deleted) ? $deleted : 0;
            });

            if ($removed > 0) {
                Audit::record(
                    action: 'notification.resumed',
                    actorType: $actorId === null ? ActorType::System : ActorType::User,
                    actorId: $actorId,
                    subjectType: 'notification_suppression',
                    payload: [
                        'event' => $event?->value,
                        'address_digest' => AuditPayloads::addressDigest($address),
                        'removed' => $removed,
                    ],
                );
            }

            return $removed;
        });
    }

    /**
     * Withdraw the unsubscribes a new mail subscription contradicts (RM-631, §8.18.4).
     *
     * A person who subscribes again has said they want the mail, and the
     * unsubscribe that went on dropping it was visible nowhere: the API showed
     * the subscription while every message was suppressed. Subscribing to
     * every event withdraws every unsubscribe; subscribing to one withdraws
     * that event's, and narrows an all-events unsubscribe to the other events,
     * so nothing else the person stopped starts again. Bounces and complaints
     * are not the person's choice in this sense, and stay.
     *
     * @return int how many unsubscribes were withdrawn
     */
    public function withdrawForSubscription(string $address, ?NotificationEvent $event, ?string $actorId = null): int
    {
        if ($event === null) {
            $removed = $this->resume($address, null, $actorId);

            foreach (NotificationEvent::subscribable() as $one) {
                $removed += $this->resume($address, $one, $actorId);
            }

            return $removed;
        }

        $removed = $this->resume($address, $event, $actorId);

        if ($this->resume($address, null, $actorId) > 0) {
            $removed++;

            foreach (NotificationEvent::subscribable() as $other) {
                if ($other !== $event) {
                    $this->record($address, SuppressionReason::Unsubscribed, $other, detail: 'narrowed by a new subscription', actorId: $actorId);
                }
            }
        }

        return $removed;
    }

    /**
     * Send again to an address a mail server refused, because an operator says so.
     *
     * Bounces only. A spam complaint is the recipient's own statement, and an
     * unsubscribe is withdrawn through {@see self::resume()}.
     *
     * @return int how many were forgotten
     */
    public function forgetBounces(string $address): int
    {
        // §8.22.4 (RM-521): the change and its audit event commit together, or neither does.
        return DB::transaction(function () use ($address): int {
            $removed = $this->context->acrossAllOrganisations(static function () use ($address): int {
                $deleted = NotificationSuppression::query()
                    ->where('address', $address)
                    ->whereIn('reason', [SuppressionReason::HardBounce->value, SuppressionReason::SoftBounce->value])
                    ->delete();

                return is_int($deleted) ? $deleted : 0;
            });

            if ($removed > 0) {
                Audit::record(
                    action: 'notification.bounce_cleared',
                    actorType: ActorType::System,
                    subjectType: 'notification_suppression',
                    payload: ['address_digest' => AuditPayloads::addressDigest($address), 'removed' => $removed],
                );
            }

            return $removed;
        });
    }
}
