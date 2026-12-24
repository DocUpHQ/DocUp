<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Webhooks\Outgoing;

use App\Audit\ActorType;
use App\Audit\Audit;
use App\Audit\AuditPayloads;
use App\Auth\OrganisationContext;
use App\Credentials\SecretString;
use App\Egress\HardenedEgressClient;
use App\Models\Project;
use App\Models\WebhookEndpoint;
use App\Notifications\NotificationEvent;
use App\Support\Uuid;
use Illuminate\Support\Facades\DB;

/**
 * The one write path for §8.19.4's outgoing-webhook endpoints.
 *
 * 🛑 **The validation is here and not in the controller**, which is the
 * lesson this phase has now recorded five times: a rule enforced at the
 * endpoint guards one door while the dashboard, the importer and the CLI
 * stand open. What is behind this particular door is a destination that
 * receives the installation's events, so an unvalidated write is a
 * disclosure decision taken by whichever caller skipped the check.
 */
final readonly class Endpoints
{
    /**
     * 🛑 The scheme allowlist, and it is narrower than
     * {@see HardenedEgressClient}'s on purpose.
     *
     * The egress client permits `http` for the installation's own internal
     * integrations; a webhook body carries event detail to a third party and
     * is signed, which means over `http` an observer reads the payload AND
     * gets a valid signature for it. Signing does not encrypt. So the write
     * refuses `http` outright rather than relying on an operator noticing.
     *
     * @var list<string>
     */
    private const SCHEMES = ['https'];

    /**
     * The states an operator may set.
     *
     * `auto_disabled` is absent: see {@see EndpointRejection::StateNotSettable}.
     *
     * @var list<string>
     */
    private const SETTABLE_STATES = ['active', 'disabled'];

    /**
     * @param  EndpointSecrets  $secrets  the one place an endpoint's signing secret is made, opened
     *                                    or rotated
     * @param  OrganisationContext  $context  scopes each read to one organisation
     */
    public function __construct(
        private EndpointSecrets $secrets,
        private OrganisationContext $context,
    ) {}

    /**
     * Register a destination (§8.19.4).
     *
     * @param  list<string>  $events  §8.18.1 catalogue identifiers
     * @param  WebhookShape|null  $shape  §8.18.3's body shape; the signed envelope by default
     * @return array{0: WebhookEndpoint, 1: SecretString} the secret, once
     *
     * @throws EndpointRefused
     */
    public function create(
        string $organisationId,
        string $url,
        array $events,
        ?string $projectId = null,
        ?string $label = null,
        ?WebhookShape $shape = null,
        ?string $actorId = null,
    ): array {
        // §8.22.4 (RM-521): the change and its audit event commit together, or neither does.
        return DB::transaction(function () use ($organisationId, $url, $events, $projectId, $label, $shape, $actorId): array {
            $this->assertUrlUsable($url);

            $subscribed = $this->assertEventsUsable($events);

            if ($projectId !== null) {
                $this->assertProjectVisible($projectId, $organisationId);
            }

            $endpoint = new WebhookEndpoint;

            $endpoint->forceFill([
                'id' => Uuid::v7(),
                'organisation_id' => $organisationId,
                'project_id' => $projectId,
                'url' => $url,
                'label' => $label,
                'events' => $subscribed,
                'shape' => ($shape ?? WebhookShape::Docup)->value,
                'state' => 'active',
                'consecutive_failures' => 0,
            ]);

            $secret = $this->secrets->mint($endpoint);

            $endpoint->save();

            Audit::record(
                action: 'webhook.endpoint.created',
                actorType: $actorId === null ? ActorType::System : ActorType::User,
                organisationId: $organisationId,
                actorId: $actorId,
                subjectType: 'webhook_endpoint',
                subjectId: $endpoint->id,
                /*
                 * The host is recorded because §8.22.4 wants the action
                 * reconstructable, and "somebody pointed our events at a host" is
                 * the fact an incident responder needs. The address is not
                 * (RM-515): a chat hook's address is the credential that posts to
                 * the channel, and in an insert-only log it would outlive the
                 * endpoint, readable by every auditor. Nor is the secret: §8.22.5
                 * hashes only opaque identifiers into the chain.
                 */
                payload: [
                    ...AuditPayloads::destination($url),
                    'events' => $subscribed,
                    'shape' => ($shape ?? WebhookShape::Docup)->value,
                    'project_scoped' => $projectId !== null,
                ],
            );

            return [$endpoint, $secret];
        });
    }

    /**
     * Change a destination's URL, label or event list.
     *
     * 🛑 The project scope is deliberately **not** updatable. Re-pointing an
     * endpoint from one project to another silently changes what a receiver
     * already trusted the signature of — the same URL, the same secret, a
     * different tenant's events. Delete and re-register, which forces a new
     * secret and a deliberate act at the far end.
     *
     * @param  list<string>|null  $events
     * @param  string|null  $label  the new label; '' clears it, null leaves it unchanged
     *
     * @throws EndpointRefused
     */
    public function update(
        WebhookEndpoint $endpoint,
        ?string $url = null,
        ?array $events = null,
        ?string $label = null,
        ?string $state = null,
        ?string $actorId = null,
    ): WebhookEndpoint {
        // §8.22.4 (RM-521): the change and its audit event commit together, or neither does.
        return DB::transaction(function () use ($endpoint, $url, $events, $label, $state, $actorId): WebhookEndpoint {
            $changes = [];

            $previousUrl = $endpoint->url;

            if ($url !== null) {
                $this->assertUrlUsable($url);
                $changes['url'] = $url;
            }

            if ($events !== null) {
                $changes['events'] = $this->assertEventsUsable($events);
            }

            // An empty label clears it; null leaves it as it is (RM-806, B20-10).
            if ($label !== null) {
                $changes['label'] = $label === '' ? null : $label;
            }

            if ($state !== null) {
                /*
                 * 🛑 Validated here and not only in the request rules, which is
                 * the whole argument of this class: the controller restricts the
                 * field, and the dashboard, the importer and the CLI would each
                 * have to remember to.
                 */
                if (! in_array($state, self::SETTABLE_STATES, true)) {
                    throw EndpointRefused::of(EndpointRejection::StateNotSettable, $state);
                }

                $changes['state'] = $state;

                /*
                 * Re-enabling clears the failure counter, so an operator who
                 * fixed the receiver is not auto-disabled again on the next
                 * failure. Without this, `consecutive_failures` would still be at
                 * the auto-disable threshold and the endpoint would survive
                 * exactly one delivery.
                 */
                if ($state === 'active') {
                    $changes['consecutive_failures'] = 0;
                }
            }

            if ($changes === []) {
                return $endpoint;
            }

            $endpoint->forceFill($changes)->save();

            Audit::record(
                action: 'webhook.endpoint.updated',
                actorType: $actorId === null ? ActorType::System : ActorType::User,
                organisationId: $endpoint->organisation_id,
                actorId: $actorId,
                subjectType: 'webhook_endpoint',
                subjectId: $endpoint->id,
                // 🛑 Where events went and where they go now, as the created event
                // records an address: host and keyed fingerprint, never the address,
                // which may hold a token. It said only `changed: [url]` (RM-793, B16-16).
                payload: ['changed' => array_keys($changes)] + (isset($changes['url']) ? [
                    'from' => AuditPayloads::destination($previousUrl),
                    'to' => AuditPayloads::destination($changes['url']),
                ] : []),
            );

            return $endpoint;
        });
    }

    /**
     * Rotate the signing secret (§8.19.4).
     *
     * @return SecretString the new secret, once
     */
    public function rotate(WebhookEndpoint $endpoint, ?string $actorId = null): SecretString
    {
        // §8.22.4 (RM-521): the change and its audit event commit together, or neither does.
        return DB::transaction(function () use ($endpoint, $actorId): SecretString {
            $secret = $this->secrets->rotate($endpoint);

            Audit::record(
                action: 'webhook.endpoint.secret_rotated',
                actorType: $actorId === null ? ActorType::System : ActorType::User,
                organisationId: $endpoint->organisation_id,
                actorId: $actorId,
                subjectType: 'webhook_endpoint',
                subjectId: $endpoint->id,
                payload: ['overlap_hours' => EndpointSecrets::OVERLAP_HOURS],
            );

            return $secret;
        });
    }

    /** Remove a destination, and with it its delivery log (cascade). */
    public function delete(WebhookEndpoint $endpoint, ?string $actorId = null): void
    {
        // §8.22.4 (RM-521): the change and its audit event commit together, or neither does.
        DB::transaction(function () use ($endpoint, $actorId): void {
            $organisationId = $endpoint->organisation_id;
            $endpointId = $endpoint->id;

            $endpoint->delete();

            Audit::record(
                action: 'webhook.endpoint.deleted',
                actorType: $actorId === null ? ActorType::System : ActorType::User,
                organisationId: $organisationId,
                actorId: $actorId,
                subjectType: 'webhook_endpoint',
                subjectId: $endpointId,
                payload: [],
            );
        });
    }

    /** @throws EndpointRefused */
    private function assertUrlUsable(string $url): void
    {
        if ($url === '' || mb_strlen($url) > 2048) {
            throw EndpointRefused::of(EndpointRejection::UrlMalformed);
        }

        $parts = parse_url($url);

        if ($parts === false || ! isset($parts['scheme'], $parts['host'])) {
            throw EndpointRefused::of(EndpointRejection::UrlMalformed);
        }

        /*
         * 🛑 Userinfo is refused here as well as by the egress client, and
         * for a different reason than SSRF: a URL carrying `user:token@` puts
         * a credential in a column §8.19.1's API publishes and the audit log
         * records. The egress refusal would stop the request; this stops the
         * secret being written down.
         */
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw EndpointRefused::of(EndpointRejection::UrlMalformed, 'userinfo');
        }

        // RM-579: a host libcurl would decode before resolving is refused when
        // saved, as the egress client refuses it when sent.
        if (! HardenedEgressClient::isPlainHost((string) $parts['host'])) {
            throw EndpointRefused::of(EndpointRejection::UrlMalformed, 'host');
        }

        if (! in_array(strtolower((string) $parts['scheme']), self::SCHEMES, true)) {
            throw EndpointRefused::of(
                EndpointRejection::UrlSchemeUnsupported,
                strtolower((string) $parts['scheme']),
            );
        }
    }

    /**
     * @param  list<string>  $events
     * @return list<string> de-duplicated, in catalogue order
     *
     * @throws EndpointRefused
     */
    private function assertEventsUsable(array $events): array
    {
        $accepted = [];

        foreach ($events as $name) {
            $event = NotificationEvent::tryFrom($name);

            if ($event === null) {
                throw EndpointRefused::of(EndpointRejection::EventUnknown, $name);
            }

            if (! $event->deliverableToWebhook()) {
                throw EndpointRefused::of(EndpointRejection::EventNotDeliverable, $name);
            }

            $accepted[$event->value] = true;
        }

        if ($accepted === []) {
            throw EndpointRefused::of(EndpointRejection::NoEvents);
        }

        /*
         * Catalogue order rather than the order they were sent, so two
         * endpoints subscribed to the same set compare equal — which is what
         * an operator diffing two environments' configuration expects.
         */
        return array_values(array_filter(
            NotificationEvent::identifiers(),
            static fn (string $identifier): bool => isset($accepted[$identifier]),
        ));
    }

    /**
     * 🛑 Resolved inside the organisation's own context, never compared by
     * hand and never left to whatever context the caller happened to have.
     *
     * §8.2.1's global scope means another organisation's project is *not
     * found* rather than found and rejected, so there is no comparison here
     * to get the wrong way round. The context is declared from the
     * `$organisationId` this endpoint is being created for, rather than read
     * ambiently — because the ambient one is set by the API middleware and
     * absent in a worker, an importer and the CLI, which would make the
     * check throw in exactly the callers §4.3 says must share one write path.
     *
     * @throws EndpointRefused
     */
    private function assertProjectVisible(string $projectId, string $organisationId): void
    {
        $exists = $this->context->withinOrganisation(
            $organisationId,
            static fn (): bool => Project::query()->whereKey($projectId)->exists(),
        );

        if ($exists !== true) {
            throw EndpointRefused::of(EndpointRejection::ProjectUnknown);
        }
    }
}
