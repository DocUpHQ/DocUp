<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Api\Presenter;
use App\Auth\Capability;
use App\Http\Controllers\Api\Concerns\ResolvesApiSubjects;
use App\Http\Controllers\Api\Concerns\ResolvesTokenActor;
use App\Models\Project;
use App\Models\WebhookEndpoint;
use App\Notifications\NotificationEvent;
use App\Webhooks\Outgoing\Endpoints;
use App\Webhooks\Outgoing\WebhookShape;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Outgoing webhook endpoints (§8.19.4, §8.19.1).
 *
 * 🛑 **Every refusal here comes from {@see Endpoints} and this controller
 * adds none.** The scheme allowlist, the event-catalogue check and §8.18.3's
 * mail-only rule are the service's, because a validation rule written on this
 * endpoint would guard one door while the dashboard, the Read the Docs
 * importer and the CLI stand open — the failure shape this phase has now
 * found five times.
 *
 * 🛑 **The secret appears in exactly two responses**: the 201 from
 * {@see self::store()} and the 200 from
 * {@see WebhookEndpointRotationController}. Every other read goes through
 * {@see Presenter::webhookEndpoint()}, which has no access to a plaintext
 * secret to publish by accident.
 */
final class WebhookEndpointController
{
    use ResolvesApiSubjects;
    use ResolvesTokenActor;

    /** @param  Endpoints  $endpoints  the one write path for outgoing webhook endpoints */
    public function __construct(private readonly Endpoints $endpoints) {}

    /** The token's organisation's outgoing webhook endpoints (§8.19.4). */
    public function index(Request $request): JsonResponse
    {
        /** @var list<WebhookEndpoint> $endpoints */
        $endpoints = array_values(WebhookEndpoint::query()->orderBy('created_at')->get()->all());
        $manage = $this->tokenMay($request, Capability::OrganisationWebhookManage);

        return new JsonResponse([
            'data' => array_map(
                fn (WebhookEndpoint $endpoint): array => Presenter::webhookEndpoint($endpoint, $manage),
                $endpoints,
            ),
            /*
             * The catalogue is published beside the collection rather than at
             * a route of its own, because the one thing a client needs before
             * it can POST here is the set of event identifiers it may name,
             * and a second request to find that out is a second thing to
             * document. §8.19.1's OpenAPI document enumerates them too; this
             * is what a script reads.
             */
            'events' => array_values(array_map(
                static fn (NotificationEvent $event): array => [
                    'event' => $event->value,
                    'description' => $event->describe(),
                    'project_scoped' => $event->isProjectScoped(),
                ],
                array_filter(
                    NotificationEvent::cases(),
                    static fn (NotificationEvent $event): bool => $event->deliverableToWebhook(),
                ),
            )),
        ]);
    }

    /**
     * Register a destination.
     *
     * 🛑 The 201 carries the signing secret, once. §8.19.4 needs the operator
     * to paste it into the receiver, and there is no second way to obtain it:
     * a lost secret is rotated, not recovered.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'url' => ['required', 'string', 'max:2048'],
            'events' => ['required', 'array', 'min:1'],
            'events.*' => ['required', 'string', 'max:96'],
            'project_id' => ['sometimes', 'nullable', 'string', 'max:36'],
            'label' => ['sometimes', 'nullable', 'string', 'max:191'],
            /*
             * §8.18.3's body shape, validated against the enum rather than a
             * list written here: a shape this application cannot build is a
             * delivery that retries three times and dead-letters, and the
             * operator's only clue would be the receiver's 400.
             */
            'shape' => ['sometimes', 'string', Rule::in(WebhookShape::identifiers())],
        ]);

        /** @var list<string> $events */
        $events = array_values(array_map('strval', (array) $validated['events']));

        $projectId = null;

        if (isset($validated['project_id']) && is_string($validated['project_id'])) {
            /*
             * Resolved through the model's own route binding, so a malformed
             * identifier is the same 404 as an absent one (§8.2.2) and the
             * tenancy scope is what refuses another organisation's project.
             */
            $projectId = $this->locate(Project::class, $validated['project_id'])->id;
        }

        [$endpoint, $secret] = $this->endpoints->create(
            organisationId: $this->organisationFromToken($request),
            url: (string) $validated['url'],
            events: $events,
            projectId: $projectId,
            label: isset($validated['label']) && is_string($validated['label'])
                ? $validated['label']
                : null,
            shape: isset($validated['shape']) && is_string($validated['shape'])
                ? WebhookShape::from($validated['shape'])
                : null,
            actorId: $this->actor($request),
        );

        return new JsonResponse([
            'data' => Presenter::webhookEndpoint($endpoint, true),
            'secret' => $secret->reveal(),
            'secret_note' => 'Shown once. Rotate to obtain a new one; it cannot be recovered.',
        ], 201);
    }

    /** One outgoing webhook endpoint (§8.19.4). */
    public function show(Request $request, string $endpoint): JsonResponse
    {
        return new JsonResponse([
            'data' => Presenter::webhookEndpoint(
                $this->locate(WebhookEndpoint::class, $endpoint),
                $this->tokenMay($request, Capability::OrganisationWebhookManage),
            ),
        ]);
    }

    /** Change an outgoing webhook endpoint (§8.19.4). */
    public function update(Request $request, string $endpoint): JsonResponse
    {
        $resolved = $this->locate(WebhookEndpoint::class, $endpoint);

        $validated = $request->validate([
            'url' => ['sometimes', 'string', 'max:2048'],
            'events' => ['sometimes', 'array', 'min:1'],
            'events.*' => ['required', 'string', 'max:96'],
            'label' => ['sometimes', 'nullable', 'string', 'max:191'],
            /*
             * 🛑 `auto_disabled` is absent from the permitted set on purpose.
             * It is a consequence DocUp records, not a state an operator
             * declares — and an API that accepted it would let a script
             * reproduce the symptom of a broken receiver without the
             * failures that justify it.
             */
            'state' => ['sometimes', 'string', 'in:active,disabled'],
        ]);

        /** @var list<string>|null $events */
        $events = isset($validated['events'])
            ? array_values(array_map('strval', (array) $validated['events']))
            : null;

        $this->endpoints->update(
            endpoint: $resolved,
            url: isset($validated['url']) ? (string) $validated['url'] : null,
            events: $events,
            /*
             * 🛑 A label sent as null clears it, which is what the validation
             * already allowed. Null was read as "not sent", so the 200 carried
             * the old label and a label could not be removed at all (RM-806,
             * B20-10).
             */
            label: array_key_exists('label', $validated)
                ? (is_string($validated['label']) ? $validated['label'] : '')
                : null,
            state: isset($validated['state']) ? (string) $validated['state'] : null,
            actorId: $this->actor($request),
        );

        // Only a manager reaches this route, and they set the address.
        return new JsonResponse(['data' => Presenter::webhookEndpoint($resolved->refresh(), true)]);
    }

    /** Delete an outgoing webhook endpoint (§8.19.4). */
    public function destroy(Request $request, string $endpoint): JsonResponse
    {
        $this->endpoints->delete(
            $this->locate(WebhookEndpoint::class, $endpoint),
            $this->actor($request),
        );

        return new JsonResponse(null, 204);
    }
}
