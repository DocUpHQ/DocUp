<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\OAuth;

use App\Audit\ActorType;
use App\Audit\Audit;
use App\Auth\OrganisationContext;
use App\Auth\Providers\BindingContext;
use App\Auth\Providers\Bindings;
use App\Models\Organisation;
use App\Support\Uuid;
use Illuminate\Support\Facades\DB;

/**
 * §8.24.12's setting: which of an organisation's identity providers, if any,
 * may connect AI applications for its people. The one writer of it.
 *
 * 🛑 Off until an administrator names a provider. Once one is named, whoever
 * runs it decides who connects what, and nobody here is asked.
 */
final readonly class EnterpriseAuthorization
{
    /** The reason on the grants a change ends (§8.24.14). */
    private const string ENDED = 'identity_provider_changed';

    /**
     * @param  Bindings  $bindings  the organisation's identity providers
     * @param  Grants  $grants  ends what the last provider agreed to
     * @param  OrganisationContext  $context  an installation's binding belongs to no organisation
     */
    public function __construct(private Bindings $bindings, private Grants $grants, private OrganisationContext $context) {}

    /**
     * The providers an administrator may choose from: the OIDC bindings an
     * agent's reader could sign in through, so never a project's own.
     *
     * @return list<BindingContext>
     */
    public function choices(Organisation $organisation): array
    {
        $offered = $this->context->acrossAllOrganisations(fn (): array => $this->bindings->forAgents($organisation->id));

        return array_values(array_filter($offered, static fn (BindingContext $binding): bool => $binding->type === 'oidc'));
    }

    /**
     * The provider in force, or null.
     *
     * 🛑 Looked up among the choices as they are now, so a binding that was
     * disabled, degraded or deleted since it was chosen connects nobody.
     */
    public function binding(Organisation $organisation): ?BindingContext
    {
        $chosen = self::chosen($organisation);

        return $chosen === null ? null : $this->among($this->choices($organisation), $chosen);
    }

    /**
     * Choose a provider, or none, audited.
     *
     * 🛑 Changing it ends every connection the last one agreed to, at once.
     *
     * @param  string|null  $bindingId  raw 16 bytes; null turns this off
     * @param  string|null  $actorId  raw 16 bytes
     *
     * @throws \InvalidArgumentException for a binding that is not one of the choices
     */
    public function configure(Organisation $organisation, ?string $bindingId, ?string $actorId): void
    {
        $before = self::chosen($organisation);

        if ($before === $bindingId) {
            return;
        }

        if ($bindingId !== null && $this->among($this->choices($organisation), $bindingId) === null) {
            throw new \InvalidArgumentException('That is not an active OpenID Connect provider of this organisation or this installation.');
        }

        DB::transaction(function () use ($organisation, $bindingId, $before, $actorId): void {
            DB::table('organisations')->where('id', $organisation->id)->update(['agent_idp_binding_id' => $bindingId]);
            $ended = $this->grants->revokeAgreedByProvider($organisation->id, self::ENDED, $actorId);

            Audit::record(
                action: 'organisation.agent_idp_updated',
                actorType: $actorId === null ? ActorType::System : ActorType::User,
                organisationId: $organisation->id,
                actorId: $actorId,
                subjectType: 'organisation',
                subjectId: $organisation->id,
                reasonCode: $actorId === null ? 'changed_by_operator' : 'changed_by_administrator',
                payload: [
                    'before' => $before === null ? 'none' : Uuid::toText($before),
                    'after' => $bindingId === null ? 'none' : Uuid::toText($bindingId),
                    'connections_ended' => $ended,
                ],
            );
        });

        $organisation->setAttribute('agent_idp_binding_id', $bindingId);
    }

    /**
     * What the dashboard, the API and the CLI show.
     *
     * @return array{binding_id: string|null, active: bool, choices: list<array{id: string, name: string, issuer: string|null}>}
     */
    public function view(Organisation $organisation): array
    {
        $choices = $this->choices($organisation);
        $chosen = self::chosen($organisation);

        return [
            'binding_id' => $chosen === null ? null : Uuid::toText($chosen),
            'active' => $chosen !== null && $this->among($choices, $chosen) !== null,
            'choices' => array_map(static fn (BindingContext $binding): array => [
                'id' => Uuid::toText($binding->id),
                'name' => $binding->name,
                'issuer' => $binding->string('issuer'),
            ], $choices),
        ];
    }

    /** @return string|null raw 16 bytes */
    private static function chosen(Organisation $organisation): ?string
    {
        $value = $organisation->getAttribute('agent_idp_binding_id');

        return is_string($value) && strlen($value) === 16 ? $value : null;
    }

    /** @param  list<BindingContext>  $choices */
    private function among(array $choices, string $bindingId): ?BindingContext
    {
        foreach ($choices as $binding) {
            if (hash_equals($binding->id, $bindingId)) {
                return $binding;
            }
        }

        return null;
    }
}
