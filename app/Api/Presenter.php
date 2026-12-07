<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Api;

use App\Auth\MfaEnforcement;
use App\Domains\DnsInstructions;
use App\Models\Component;
use App\Models\ComponentMount;
use App\Models\ComponentSource;
use App\Models\Domain;
use App\Models\DomainClaim;
use App\Models\DomainMount;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\Repository;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Support\Uuid;

/**
 * The shape of every API v3 response body, in one place.
 *
 * 🛑 In `App\Api` rather than beside the controllers, because the Pest `laravel`
 * preset holds everything under `App\Http\Controllers` to the resource verbs —
 * correctly: a class in that namespace with ten public methods reads as a
 * controller with ten routes. The response contract is not a controller, and
 * §8.19.1's OpenAPI document will want a home next to it.
 *
 * 🛑 **One home, because §8.19.1 requires the OpenAPI document to be validated
 * in CI against live responses.** A `present()` private per controller is the
 * same body written eight times, and the first one to drift from the schema
 * drifts silently — a resource whose `GET` and `POST` disagree about a field
 * name is a contract a generated client cannot satisfy. It also means an action
 * extracted to its own controller (§8.7.7's ceiling, §8.10.4's proof) keeps
 * returning the body its sibling returns, rather than a second rendering of the
 * same row.
 *
 * 🛑 **Identifiers are canonical UUID text, never raw bytes.** §9.1 makes every
 * primary key a `BINARY(16)`, which is not valid UTF-8 and would make the
 * response unserialisable — so the conversion happens here, once, rather than
 * being remembered per field.
 *
 * Static methods rather than an injected service: this has no state and no
 * dependencies, and making it injectable would invite a future author to put a
 * database read in it.
 */
final class Presenter
{
    /** @return array<string, mixed> */
    public static function organisation(Organisation $organisation): array
    {
        return [
            'id' => $organisation->uuid,
            'name' => $organisation->name,
            'slug' => $organisation->slug,
            'default_timezone' => $organisation->default_timezone,
            /*
             * Both halves of §8.13.4, because one of them alone is misleading:
             * the tenant's own switch, and whether the installation requires
             * enforcement regardless. An operator reading `false` with no
             * second field would conclude enforcement is off. Read through
             * {@see MfaEnforcement} because §8.13.4's ordering rule has one
             * home and an architecture test keeps it there.
             */
            'mfa_required' => MfaEnforcement::organisationRequires($organisation),
            'mfa_required_by_installation' => MfaEnforcement::installationRequires(),
            'created_at' => $organisation->created_at?->toJSON(),
        ];
    }

    /** @return array<string, mixed> */
    public static function project(Project $project): array
    {
        return [
            'id' => $project->uuid,
            'slug' => $project->slug,
            'name' => $project->name,
            'description' => $project->description,
            'visibility' => $project->visibility->value,
            'merge_policy' => $project->merge_policy,
            'created_at' => $project->created_at?->toJSON(),
        ];
    }

    /** @return array<string, mixed> */
    public static function version(ProjectVersion $version): array
    {
        return [
            'id' => $version->uuid,
            'project_id' => Uuid::toText($version->project_id),
            'slug' => $version->slug,
            'kind' => $version->kind,
            'language' => $version->language,
            'active' => $version->active,
            'listed' => $version->listed,
            'published' => $version->published,
            'visibility' => $version->visibility->value,
            'publish_mode' => $version->publish_mode,
            'pinned' => $version->pinned,
            'published_manifest_id' => $version->published_manifest_id === null
                ? null
                : Uuid::toText($version->published_manifest_id),
            'created_at' => $version->created_at?->toJSON(),
        ];
    }

    /** @return array<string, mixed> */
    public static function repository(Repository $repository): array
    {
        return [
            'id' => $repository->uuid,
            'provider' => $repository->provider->value,
            'provider_host' => $repository->provider_host,
            'provider_repo_id' => $repository->provider_repo_id,
            /*
             * 🛑 `clone_url` is published and the credential is not, which is
             * the §8.3.8 distinction: the normalised URL is `host[:port]/path`
             * with no userinfo, and `clone_url` is what was typed minus
             * anything the policy stripped. Neither can carry a secret —
             * `GitUrlPolicy` refuses a URL with userinfo in it (§14.2) — so
             * publishing them is safe, and saying so here is cheaper than
             * somebody checking again.
             */
            'normalised_url' => $repository->normalised_url,
            'clone_url' => $repository->clone_url,
            'submodules_enabled' => $repository->submodules_enabled,
            'state' => $repository->state,
            'webhook_state' => $repository->webhook_state,
            'created_at' => $repository->created_at?->toJSON(),
        ];
    }

    /** @return array<string, mixed> */
    public static function component(Component $component): array
    {
        return [
            'id' => $component->uuid,
            'key' => $component->key,
            'name' => $component->name,
            'min_access' => $component->min_access->value,
            'owner_team_id' => $component->owner_team_id === null
                ? null
                : Uuid::toText($component->owner_team_id),
            'default_base_url_mode' => $component->default_base_url_mode,
            'state' => $component->state,
            'created_at' => $component->created_at?->toJSON(),
        ];
    }

    /** @return array<string, mixed> */
    public static function componentSource(ComponentSource $source): array
    {
        return [
            'id' => $source->uuid,
            'component_id' => Uuid::toText($source->component_id),
            'repository_id' => Uuid::toText($source->repository_id),
            'source_path' => $source->source_path,
            'module' => $source->module,
            'priority' => $source->priority,
            'path_filters' => $source->path_filters,
            'state' => $source->state,
            'created_at' => $source->created_at?->toJSON(),
        ];
    }

    /** @return array<string, mixed> */
    public static function componentMount(ComponentMount $mount): array
    {
        return [
            'id' => $mount->uuid,
            'component_id' => Uuid::toText($mount->component_id),
            'mount_path' => $mount->mount_path,
            'is_primary' => $mount->is_primary,
            'is_required' => $mount->is_required,
            'base_url_mode' => $mount->base_url_mode,
            'selector_kind' => $mount->selector_kind,
            'selector_value' => $mount->selector_value,
            'mirror_fallback' => $mount->mirror_fallback,
            'shadowing_override' => $mount->shadowing_override,
            /*
             * §8.7.7's snapshot, not the component's current ceiling. A caller
             * comparing the two is asking the question that requirement's
             * re-validation exists to answer.
             */
            'min_access_snapshot' => $mount->min_access_snapshot->value,
        ];
    }

    /** @return array<string, mixed> */
    public static function domain(Domain $domain): array
    {
        return [
            'id' => $domain->uuid,
            'host' => $domain->host,
            'kind' => $domain->kind,
            'state' => $domain->state,
            'verification_method' => $domain->verification_method,
            /*
             * The challenge token is returned on purpose. §8.10.4 has the
             * operator publish it in DNS, so it is public by construction —
             * {@see \App\Domains\Challenge} is where the comment explaining
             * that it is not a secret lives.
             */
            'verification_token' => $domain->verification_token,
            'shared_origin' => $domain->shared_origin,
            'verified_at' => $domain->verified_at?->toJSON(),
            'last_checked_at' => $domain->last_checked_at?->toJSON(),
            'failing_since' => $domain->failing_since?->toJSON(),
        ];
    }

    /** @return array<string, mixed> */
    public static function domainClaim(DomainClaim $claim): array
    {
        return [
            'id' => $claim->uuid,
            'apex' => $claim->apex,
            'state' => $claim->state,
            // Published in DNS by design — see self::domain()'s note.
            'token' => $claim->token,
        ];
    }

    /** @return array<string, mixed> */
    public static function domainMount(DomainMount $mount): array
    {
        /** @var list<string>|null $scope */
        $scope = is_string($mount->version_scope)
            ? (array) json_decode($mount->version_scope, true, 512, JSON_THROW_ON_ERROR)
            : null;

        return [
            'id' => $mount->uuid,
            'domain_id' => Uuid::toText($mount->domain_id),
            'project_id' => Uuid::toText($mount->project_id),
            'path_prefix' => $mount->path_prefix,
            'mode' => $mount->mode,
            'exposure' => $mount->mount_exposure,
            'is_indexable' => $mount->is_indexable,
            'version_scope' => $scope,
            'position' => $mount->position,
        ];
    }

    /**
     * An outgoing webhook endpoint (§8.19.4, §8.19.1).
     *
     * 🛑 **No secret, ever.** The signing secret is returned exactly once, by
     * the call that minted or rotated it, and this method is the reason that
     * promise holds everywhere else: every read path in the API goes through
     * here, so there is one place to check rather than four.
     * `secret_rotated_at` and `secret_overlap_until` publish what an operator
     * needs to reason about a rotation without publishing the thing itself.
     *
     * @return array<string, mixed>
     */
    public static function webhookEndpoint(WebhookEndpoint $endpoint): array
    {
        return [
            'id' => $endpoint->uuid,
            'url' => $endpoint->url,
            'label' => $endpoint->label,
            'events' => $endpoint->events,
            'project_id' => $endpoint->project_id === null ? null : Uuid::toText($endpoint->project_id),
            'state' => $endpoint->state,
            'consecutive_failures' => $endpoint->consecutive_failures,
            'secret_rotated_at' => $endpoint->rotated_at?->toJSON(),
            'secret_overlap_until' => $endpoint->hasOverlappingSecret()
                ? $endpoint->previous_expires_at?->toJSON()
                : null,
            'last_delivery_at' => $endpoint->last_delivery_at?->toJSON(),
            'last_success_at' => $endpoint->last_success_at?->toJSON(),
            'created_at' => $endpoint->created_at?->toJSON(),
        ];
    }

    /**
     * One row of §8.19.4's delivery log.
     *
     * 🛑 The **body is published** and that is deliberate: an operator
     * debugging a receiver needs to see what was sent, byte for byte, and
     * §8.19.4's replay is only meaningful if they can tell what they are
     * replaying. `App\Webhooks\Outgoing\NotificationPayload` is what makes it
     * safe to publish — the body carries identifiers and never a credential —
     * and the capability required to read this is the same
     * `organisation.webhook.manage` that could read it off the receiver.
     *
     * @return array<string, mixed>
     */
    public static function webhookDelivery(WebhookDelivery $delivery): array
    {
        return [
            'id' => $delivery->uuid,
            'endpoint_id' => Uuid::toText($delivery->endpoint_id),
            'event' => $delivery->event,
            'state' => $delivery->state,
            'attempts' => $delivery->attempts,
            'response_status' => $delivery->response_status,
            'failure' => $delivery->failure,
            'next_attempt_at' => $delivery->next_attempt_at?->toJSON(),
            'last_attempt_at' => $delivery->last_attempt_at?->toJSON(),
            'delivered_at' => $delivery->delivered_at?->toJSON(),
            'dead_lettered_at' => $delivery->dead_lettered_at?->toJSON(),
            'replay_of' => $delivery->replay_of_id === null
                ? null
                : Uuid::toText($delivery->replay_of_id),
            'body' => $delivery->body,
            'created_at' => $delivery->created_at?->toJSON(),
        ];
    }

    /**
     * §8.10.8's per-case DNS instructions for a hostname.
     *
     * The apex and the advertised ingress addresses come from configuration,
     * never from the request: they describe *this installation*, and a caller
     * who could name them would be told where to point their CNAME by their own
     * input.
     *
     * @return array<string, mixed>
     */
    public static function dns(Domain $domain): array
    {
        $apex = config('docup.origins.docs');

        /** @var list<string> $addresses */
        $addresses = array_values(array_map('strval', (array) config('domains.ingress_addresses', [])));

        $instructions = DnsInstructions::for(
            $domain,
            is_string($apex) && $apex !== '' ? $apex : 'localhost',
            $addresses,
        );

        return [
            'host' => $instructions->host,
            'is_apex' => $instructions->isApex,
            'records' => $instructions->records,
            'alternatives' => $instructions->alternatives,
        ];
    }
}
