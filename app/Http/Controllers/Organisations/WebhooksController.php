<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Organisations;

use App\Auth\Capability;
use App\Http\Controllers\Organisations\Concerns\ManagesWebhooks;
use App\Http\Responses\OneTimeSecrets;
use App\Models\Project;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Projects\RefusalWording;
use App\Support\Uuid;
use App\Webhooks\Outgoing\EndpointRefused;
use App\Webhooks\Outgoing\Endpoints;
use App\Webhooks\Outgoing\WebhookShape;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * The organisation's outgoing webhooks in the dashboard (§8.19.4; §17 P48
 * D3, RM-320): the endpoints, one endpoint with its delivery log, and the
 * changes to them.
 *
 * Every change goes through {@see Endpoints}, as the API's do, so the URL
 * checks, the event checks, the audit and the secret's encryption are the
 * same whichever surface made it (§8.19.1).
 */
final class WebhooksController
{
    use ManagesWebhooks;

    /** How much of the delivery log one page shows, newest first. */
    private const DELIVERIES_SHOWN = 50;

    /** @param  Endpoints  $endpoints  registers, changes and deletes endpoints, as the API does (§8.19.4) */
    public function __construct(private readonly Endpoints $endpoints) {}

    /**
     * The endpoints, and for a manager the form to add one.
     *
     * @throws HttpException 404 without `organisation.view` here
     */
    public function index(Request $request): Response
    {
        [$user, $organisation] = $this->webhooksHolder($request, Capability::OrganisationView);
        $manage = $user->can(Capability::OrganisationWebhookManage->value, $organisation->id);
        $projects = $this->visibleProjects($user);

        return Inertia::render('Organisations/Webhooks', [
            'organisation' => ['slug' => (string) $organisation->slug],
            'endpoints' => array_values(array_map(
                fn (WebhookEndpoint $endpoint): array => $this->row($endpoint, $manage, $projects),
                WebhookEndpoint::query()->orderBy('created_at')->get()->all(),
            )),
            'events' => $manage ? $this->deliverableEvents() : [],
            'shapes' => $manage ? WebhookShape::identifiers() : [],
            'projects' => $manage ? array_map(
                static fn (string $id, string $name): array => ['id' => $id, 'name' => $name],
                array_keys($projects),
                $projects,
            ) : [],
            'may' => ['manage' => $manage],
            'status' => $request->session()->get('status'),
            't' => __('dashboard.webhooks', ['organisation' => (string) $organisation->name]),
        ]);
    }

    /**
     * Registers an endpoint and shows its signing secret once.
     *
     * @throws HttpException 404 without `organisation.webhook.manage`, or for a project the person may not open
     * @throws ValidationException when the form is incomplete
     */
    public function store(Request $request): RedirectResponse
    {
        [$user, $organisation] = $this->webhooksHolder($request);

        $validated = $request->validate([
            'url' => ['required', 'string', 'max:2048'],
            'label' => ['nullable', 'string', 'max:191'],
            'events' => ['required', 'array', 'min:1'],
            'events.*' => ['required', 'string', 'max:96'],
            'shape' => ['required', 'string', Rule::in(WebhookShape::identifiers())],
            'project' => ['nullable', 'string', 'max:36'],
        ]);

        $projectId = null;

        if (is_string($validated['project'] ?? null) && $validated['project'] !== '') {
            // §8.2.2: a project the person may not open is one that does not exist.
            $projectId = array_key_exists($validated['project'], $this->visibleProjects($user))
                ? Uuid::toBytes($validated['project'])
                : abort(404);
        }

        try {
            [$endpoint, $secret] = $this->endpoints->create(
                organisationId: $organisation->id,
                url: (string) $validated['url'],
                events: array_values(array_map('strval', (array) $validated['events'])),
                projectId: $projectId,
                label: is_string($validated['label'] ?? null) && $validated['label'] !== '' ? $validated['label'] : null,
                shape: WebhookShape::from((string) $validated['shape']),
                actorId: $user->id,
            );
        } catch (EndpointRefused $refused) {
            return back()->withErrors(['webhook' => RefusalWording::webhook($refused->identifier())])->withInput();
        }

        return $this->issued((string) $organisation->slug, $endpoint, $secret->reveal(), 'created');
    }

    /**
     * One endpoint and its newest deliveries.
     *
     * 🛑 A delivery's body is shown to a manager only: §8.19.4 publishes it so
     * a receiver can be debugged, and the person debugging it is the one who
     * could read it off the receiver.
     *
     * @throws HttpException 404 without `organisation.view`, or for an endpoint not here
     */
    public function show(Request $request, string $organisationSlug, string $endpoint): Response
    {
        [$user, $organisation] = $this->webhooksHolder($request, Capability::OrganisationView);
        $found = $this->endpoint($endpoint);
        $manage = $user->can(Capability::OrganisationWebhookManage->value, $organisation->id);

        $issued = $request->session()->get('webhooks.issued');

        // Only on the page the change led to, and only for this endpoint.
        $secret = is_array($issued) && ($issued['endpoint'] ?? null) === $found->uuid && is_string($issued['secret'] ?? null)
            ? $issued['secret']
            : null;

        return OneTimeSecrets::on(Inertia::render('Organisations/Webhook', [
            'organisation' => ['slug' => (string) $organisation->slug],
            'endpoint' => $this->row($found, $manage, $this->visibleProjects($user)),
            'deliveries' => array_values(array_map(
                fn (WebhookDelivery $delivery): array => [
                    'id' => (string) $delivery->uuid,
                    'event' => $this->eventLabel((string) $delivery->event),
                    'state' => (string) $delivery->state,
                    'attempts' => (int) $delivery->attempts,
                    // Counted in the reader's language, which knows its own plurals.
                    'attempts_label' => trans_choice('dashboard.webhooks.attempts', (int) $delivery->attempts, ['count' => (int) $delivery->attempts]),
                    'response_status' => $delivery->response_status === null ? null : (int) $delivery->response_status,
                    'failure' => $delivery->failure === null ? null : (string) $delivery->failure,
                    'created_at' => $delivery->created_at?->format('Y-m-d H:i'),
                    'replay' => $delivery->replay_of_id !== null,
                    'replayable' => $manage && $delivery->isDeadLettered(),
                    'body' => $manage ? (string) $delivery->body : null,
                ],
                WebhookDelivery::query()
                    ->where('endpoint_id', $found->id)
                    ->orderByDesc('created_at')
                    ->orderByDesc('id')
                    ->limit(self::DELIVERIES_SHOWN)
                    ->get()
                    ->all(),
            )),
            'may' => ['manage' => $manage],
            'status' => $request->session()->get('status'),
            't' => __('dashboard.webhooks', ['organisation' => (string) $organisation->name]),
        ]), ['secret' => $secret]);
    }

    /**
     * Pauses an endpoint, or sends to it again — including one paused after
     * too many failures.
     *
     * @throws HttpException 404 without `organisation.webhook.manage`, or for an endpoint not here
     * @throws ValidationException when the state is not one of the two
     */
    public function update(Request $request, string $organisationSlug, string $endpoint): RedirectResponse
    {
        [$user] = $this->webhooksHolder($request);
        $found = $this->endpoint($endpoint);

        $validated = $request->validate(['state' => ['required', 'string', 'in:active,disabled']]);

        try {
            $this->endpoints->update(endpoint: $found, url: null, events: null, label: null, state: (string) $validated['state'], actorId: $user->id);
        } catch (EndpointRefused $refused) {
            return back()->withErrors(['webhook' => RefusalWording::webhook($refused->identifier())]);
        }

        return back()->with('status', $validated['state'] === 'active' ? 'resumed' : 'paused');
    }

    /**
     * Deletes an endpoint; nothing more is sent to it.
     *
     * @throws HttpException 404 without `organisation.webhook.manage`, or for an endpoint not here
     */
    public function destroy(Request $request, string $organisationSlug, string $endpoint): RedirectResponse
    {
        [$user, $organisation] = $this->webhooksHolder($request);

        $this->endpoints->delete($this->endpoint($endpoint), $user->id);

        return redirect('/o/'.$organisation->slug.'/webhooks')->with('status', 'deleted');
    }

    /**
     * One endpoint as the pages show it.
     *
     * @param  array<string, string>  $projects  the projects the reader may open, by identifier
     * @return array<string, mixed>
     */
    private function row(WebhookEndpoint $endpoint, bool $manage, array $projects): array
    {
        $projectId = $endpoint->project_id === null ? null : Uuid::toText($endpoint->project_id);

        return [
            'id' => (string) $endpoint->uuid,
            'label' => $endpoint->label === null ? null : (string) $endpoint->label,
            'url' => $this->shownUrl($endpoint, $manage),
            'shape' => $endpoint->shape->value,
            'events' => array_map(fn (mixed $event): string => $this->eventLabel((string) $event), (array) $endpoint->events),
            // A project the reader may not open is not named (§8.2.2).
            'project' => $projectId === null ? null : ($projects[$projectId] ?? ''),
            'state' => (string) $endpoint->state,
            'failures' => (int) $endpoint->consecutive_failures,
            'last_delivery_at' => $endpoint->last_delivery_at?->format('Y-m-d H:i'),
            'last_success_at' => $endpoint->last_success_at?->format('Y-m-d H:i'),
        ];
    }

    /**
     * The organisation's projects the person may open, by identifier.
     *
     * @return array<string, string>
     */
    private function visibleProjects(User $user): array
    {
        $visible = [];

        foreach (Project::query()->orderBy('name')->get() as $project) {
            if ($user->can(Capability::ProjectView->value, $project)) {
                $visible[(string) $project->uuid] = (string) $project->name;
            }
        }

        return $visible;
    }
}
