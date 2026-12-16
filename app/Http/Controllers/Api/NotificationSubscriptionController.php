<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Api\Presenter;
use App\Auth\Capability;
use App\Http\Controllers\Api\Concerns\ResolvesApiSubjects;
use App\Http\Controllers\Api\Concerns\ResolvesTokenActor;
use App\Models\NotificationSubscription;
use App\Models\Project;
use App\Notifications\DigestCadence;
use App\Notifications\NotificationChannel;
use App\Notifications\NotificationEvent;
use App\Notifications\SubscriptionRefused;
use App\Notifications\Subscriptions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * §8.18.4's preference centre, over §8.19.1's API.
 *
 * 🛑 **Scoped to the token's own holder, and there is no parameter to widen
 * it.** A subscription is a statement about one person's mailbox, so an
 * endpoint that took a `user_id` would be an endpoint through which an
 * organisation owner could subscribe a colleague to everything, or read what
 * that colleague has chosen to be told about. §8.18.4 calls recipient lists
 * personal data; this endpoint treats them as the holder's own.
 *
 * 🛑 **Gated on {@see Capability::OrganisationView} rather than a
 * capability of its own.** There is no "manage my own preferences" permission
 * in §12 because a preference is not access to a resource — but the events are
 * an organisation's, so being able to see the organisation is the honest
 * precondition. The effect that matters is the one a test asserts: a token
 * scoped to one organisation cannot read or write preferences in another.
 */
final class NotificationSubscriptionController
{
    use ResolvesApiSubjects;
    use ResolvesTokenActor;

    /** @param  Subscriptions  $subscriptions  the one write path for subscriptions (§8.18.4) */
    public function __construct(private readonly Subscriptions $subscriptions) {}

    /** The token holder's own notification subscriptions (§8.18.4). */
    public function index(Request $request): JsonResponse
    {
        $actor = $this->subject($request);

        return new JsonResponse([
            'data' => array_map(
                fn (NotificationSubscription $row): array => Presenter::notificationSubscription($row),
                $this->subscriptions->of($actor, $this->organisationFromToken($request)),
            ),
            /*
             * The catalogue beside the collection, for the reason
             * {@see WebhookEndpointController::index()} publishes it: the one
             * thing a client needs before it can POST here is the set of
             * identifiers it may name, and a second request to find that out
             * is a second thing to document and keep in step.
             */
            'events' => array_map(
                static fn (NotificationEvent $event): array => [
                    'event' => $event->value,
                    'description' => $event->describe(),
                    'project_scoped' => $event->isProjectScoped(),
                    'default_audience' => $event->defaultAudience()->value,
                ],
                NotificationEvent::subscribable(),
            ),
            'channels' => NotificationChannel::identifiers(),
            'cadences' => DigestCadence::identifiers(),
        ]);
    }

    /** Subscribe the token's holder to a notification (§8.18.4). */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            /*
             * `nullable` and not `sometimes`: §8.18.4's wildcard is an
             * explicit null, and "absent" would be indistinguishable from a
             * client that forgot the field. A subscription to everything is a
             * deliberate thing to ask for, so it is spelled.
             */
            'event' => ['present', 'nullable', 'string', Rule::in(array_column(NotificationEvent::subscribable(), 'value'))],
            'channel' => ['required', 'string', Rule::in(NotificationChannel::identifiers())],
            'digest' => ['sometimes', 'string', Rule::in(DigestCadence::identifiers())],
            'project_id' => ['sometimes', 'nullable', 'string', 'max:36'],
        ]);

        $projectId = null;

        if (isset($validated['project_id']) && is_string($validated['project_id'])) {
            /*
             * Through the model's own binding, so a malformed identifier is
             * the same 404 as an absent one (§8.2.2) and the tenancy scope is
             * what refuses another organisation's project.
             */
            $projectId = $this->locate(Project::class, $validated['project_id'])->id;
        }

        try {
            $subscription = $this->subscriptions->set(
                userId: $this->subject($request),
                organisationId: $this->organisationFromToken($request),
                event: isset($validated['event']) && is_string($validated['event'])
                    ? NotificationEvent::from($validated['event'])
                    : null,
                channel: NotificationChannel::from((string) $validated['channel']),
                digest: isset($validated['digest']) && is_string($validated['digest'])
                    ? DigestCadence::from($validated['digest'])
                    : DigestCadence::Immediate,
                projectId: $projectId,
                actorId: $this->actor($request),
            );
        } catch (SubscriptionRefused $refused) {
            return new JsonResponse(
                ['error' => $refused->reasonCode, 'message' => 'The preference was not stored.'],
                422,
            );
        }

        return new JsonResponse(['data' => Presenter::notificationSubscription($subscription)], 201);
    }

    /** Remove one of the token holder's subscriptions (§8.18.4). */
    public function destroy(Request $request, string $subscription): JsonResponse
    {
        $resolved = $this->locate(NotificationSubscription::class, $subscription);

        /*
         * 🛑 404 and not 403 when the row is somebody else's. §8.2.2's rule:
         * a refusal that distinguishes "exists but not yours" from "does not
         * exist" tells an organisation's members which of their colleagues
         * have preferences, and the identifier is a UUIDv7 an owner can list.
         */
        if (! hash_equals($resolved->user_id, $this->subject($request))) {
            abort(404);
        }

        $this->subscriptions->forget($resolved, $this->actor($request));

        return new JsonResponse(status: 204);
    }

    /**
     * The person whose preferences these are.
     *
     * 🛑 A token with no user cannot hold a preference, and this refuses
     * rather than inventing one. §8.19.2's machine token is minted for a
     * pipeline; a subscription stored against it would be a mailbox nobody
     * reads and an unsubscribe link nobody can click.
     */
    private function subject(Request $request): string
    {
        $userId = $this->actor($request);

        if (! is_string($userId)) {
            abort(422);
        }

        return $userId;
    }
}
