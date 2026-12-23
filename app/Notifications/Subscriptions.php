<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Notifications;

use App\Audit\ActorType;
use App\Audit\Audit;
use App\Auth\OrganisationContext;
use App\Models\NotificationSubscription;
use App\Models\Project;
use App\Models\User;
use App\Support\Uuid;
use Illuminate\Support\Facades\DB;

/**
 * §8.18.4's preference centre, as the one place a subscription is written.
 *
 * 🛑 **Idempotent by the unique index, not by a read-then-write.** The
 * `notification_subscriptions_answer_unique` index is on
 * `(user_id, project_id, event, channel)` and this class writes through it, so
 * a double-clicked toggle is one row. A check-then-insert would be two rows
 * under concurrency, and the second is the one nobody can find to delete
 * because the preference centre only ever shows the first.
 *
 * 🛑 **MySQL treats NULLs as distinct in a unique index**, so the two wildcards
 * (`project_id` null meaning every project, `event` null meaning every event)
 * are *not* protected by it. That is why {@see self::set()} resolves the
 * wildcard itself before writing, and why {@see NotificationSubscription::covers()}
 * is the single reading of what a wildcard means — a wildcard resolved in two
 * places is a wildcard that means two things.
 */
final class Subscriptions
{
    /**
     * @param  OrganisationContext  $context  reads across organisations
     * @param  Suppressions  $suppressions  the stops a new mail subscription withdraws (RM-631)
     */
    public function __construct(
        private readonly OrganisationContext $context,
        private readonly Suppressions $suppressions,
    ) {}

    /**
     * Every subscription one person holds in one organisation.
     *
     * @return list<NotificationSubscription>
     */
    public function of(string $userId, string $organisationId): array
    {
        /** @var list<NotificationSubscription> $rows */
        $rows = $this->context->acrossAllOrganisations(
            fn (): array => NotificationSubscription::query()
                ->where('organisation_id', $organisationId)
                ->where('user_id', $userId)
                ->orderBy('id')
                ->get()
                ->all(),
        );

        return $rows;
    }

    /**
     * Record one answer, replacing the identical one if it exists.
     *
     * @param  NotificationEvent|null  $event  null is the wildcard: every event
     * @param  string|null  $projectId  null is the wildcard: every project
     *
     * @throws SubscriptionRefused when the project is not this organisation's
     */
    public function set(
        string $userId,
        string $organisationId,
        ?NotificationEvent $event,
        NotificationChannel $channel,
        DigestCadence $digest,
        ?string $projectId = null,
        ?string $actorId = null,
    ): NotificationSubscription {
        // §8.22.4 (RM-521): the change and its audit event commit together, or neither does.
        return DB::transaction(function () use ($userId, $organisationId, $event, $channel, $digest, $projectId, $actorId): NotificationSubscription {
            if ($projectId !== null) {
                $this->assertProjectIsOurs($projectId, $organisationId);
            }

            /*
             * 🛑 The wildcard resolution the unique index cannot do. Found first
             * and updated in place, so the two NULL-bearing shapes behave the way
             * an operator reading the index would expect them to.
             */
            $existing = $this->context->acrossAllOrganisations(
                fn (): ?NotificationSubscription => NotificationSubscription::query()
                    ->where('organisation_id', $organisationId)
                    ->where('user_id', $userId)
                    ->where('channel', $channel->value)
                    ->when(
                        $projectId === null,
                        fn ($query) => $query->whereNull('project_id'),
                        fn ($query) => $query->where('project_id', $projectId),
                    )
                    ->when(
                        $event === null,
                        fn ($query) => $query->whereNull('event'),
                        fn ($query) => $query->where('event', $event?->value),
                    )
                    ->first(),
            );

            $subscription = $existing instanceof NotificationSubscription
                ? $existing
                : new NotificationSubscription;

            if (! $existing instanceof NotificationSubscription) {
                $subscription->forceFill(['id' => Uuid::v7()]);
            }

            $subscription->forceFill([
                'organisation_id' => $organisationId,
                'user_id' => $userId,
                'project_id' => $projectId,
                'event' => $event?->value,
                'channel' => $channel->value,
                'digest' => $digest->value,
            ])->save();

            Audit::record(
                action: 'notification.subscription.set',
                actorType: $actorId === null ? ActorType::System : ActorType::User,
                organisationId: $organisationId,
                actorId: $actorId,
                subjectType: 'notification_subscription',
                subjectId: $subscription->id,
                /*
                 * The event, channel and cadence; never the address. §8.22.5 keeps
                 * identifiers and codes in the chain, and §8.18.4 makes a
                 * recipient list personal data with its own retention — an address
                 * in an insert-only log outlives every retention policy that
                 * governs the table it came from.
                 */
                payload: [
                    'event' => $event?->value,
                    'channel' => $channel->value,
                    'digest' => $digest->value,
                    'project_scoped' => $projectId !== null,
                ],
            );

            // 🛑 RM-631: subscribing to mail again withdraws the unsubscribe that would drop it.
            if ($channel === NotificationChannel::Mail) {
                $address = User::query()->whereKey($userId)->value('email');

                if (is_string($address) && $address !== '') {
                    $this->suppressions->withdrawForSubscription($address, $event, $actorId);
                }
            }

            return $subscription;
        });
    }

    /** Delete one answer, by its own identifier. */
    public function forget(NotificationSubscription $subscription, ?string $actorId = null): void
    {
        // §8.22.4 (RM-521): the change and its audit event commit together, or neither does.
        DB::transaction(function () use ($subscription, $actorId): void {
            $organisationId = $subscription->organisation_id;
            $id = $subscription->id;

            $subscription->delete();

            Audit::record(
                action: 'notification.subscription.deleted',
                actorType: $actorId === null ? ActorType::System : ActorType::User,
                organisationId: $organisationId,
                actorId: $actorId,
                subjectType: 'notification_subscription',
                subjectId: $id,
            );
        });
    }

    /** @throws SubscriptionRefused */
    private function assertProjectIsOurs(string $projectId, string $organisationId): void
    {
        $project = $this->context->acrossAllOrganisations(
            fn (): ?Project => Project::query()->whereKey($projectId)->first(),
        );

        if (! $project instanceof Project || ! hash_equals($project->organisation_id, $organisationId)) {
            /*
             * 🛑 Refused rather than silently stored. A subscription naming
             * another tenant's project would be a row that never fires, and an
             * operator would read it as "I asked and nothing came" — the shape
             * a preference centre exists to rule out.
             */
            throw new SubscriptionRefused('subscription.project_not_ours');
        }
    }
}
