<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Auth\Providers\Oidc;

use App\Audit\ActorType;
use App\Audit\Audit;
use App\Audit\SecurityEvent;
use App\Audit\SecurityEvents;
use App\Auth\Providers\BindingContext;
use App\Auth\Providers\RefusalDetail;
use App\Support\Uuid;

/**
 * 🛑 §17's "each rejected with **distinct audit events**", in one place.
 *
 * One function, so that every refusal in the OIDC flow produces an event with
 * the *same shape* and a *different action*. Both halves matter:
 *
 * - **Different action** is the requirement. `OidcRejection::auditAction()`
 *   derives it from the case, so a new rejection cannot be added without
 *   getting its own event, and an operator can query for one cause.
 * - **Same shape** is what makes the events usable. An auditor correlating a
 *   burst of refusals needs the binding and the reason in the same fields every
 *   time; a per-call-site payload would give them seven schemas.
 *
 * 🛑 **Nothing here reaches the reader.** §8.12.23 makes a failed login the
 * project's `deny_status` with no body, and that is what the controllers
 * return. This is the other side of that split: the reason goes where the
 * person who can fix it will see it.
 *
 * 🛑 **And nothing provider-supplied reaches the chain.** §8.22.5 keeps free
 * text out, so there is no `error_description` field and no claim values — the
 * payload is identifiers and fixed vocabulary, which is what makes a chain
 * verifiable rather than a log.
 */
final readonly class OidcAudit
{
    /**
     * Record a refusal.
     *
     * @param  BindingContext|null  $binding  null where the failure happened
     *                                        before a binding was resolved —
     *                                        an unknown `state`, say
     * @param  array<string, string>  $also  fixed vocabulary and identifiers
     *                                       this flow adds to the payload
     */
    public static function refused(
        OidcRefused $refused,
        ?BindingContext $binding,
        ?string $organisationId,
        array $also = [],
    ): void {
        /*
         * The callback's own context first, and the refusal's where the
         * callback had none: a refusal raised before a binding was resolved
         * can still know whose exchange it refused
         * ({@see OidcRefused::ofExchange()}), and its event belongs in that
         * organisation's chain, naming that binding.
         */
        $organisationId ??= $refused->organisationId;
        $bindingId = $binding !== null ? $binding->id : $refused->bindingId;
        $subjectType = $bindingId === null ? 'oidc_exchange' : 'auth_provider_binding';

        $eventId = Audit::record(
            /* 🛑 One action per cause. §17's "distinct" lives here. */
            action: $refused->rejection->auditAction(),
            /*
             * `System`, not `User`: nobody is authenticated at the point a
             * login is refused, and §8.12.1 would forbid naming a reader
             * identity as an actor even if one were known.
             */
            actorType: ActorType::System,
            organisationId: $organisationId,
            subjectType: $subjectType,
            subjectId: $bindingId,
            /*
             * The reason in its own field as well as in the action, because an
             * audit reader filtering on `reason_code` across providers should
             * find OIDC's refusals beside SAML's.
             */
            reasonCode: $refused->rejection->value,
            payload: [
                'driver' => 'oidc',
                'binding' => $bindingId === null ? 'unresolved' : Uuid::toText($bindingId),
            ] + $also,
        );

        RefusalDetail::log('oidc', $refused->rejection->value, $refused->getMessage(), $eventId);

        /*
         * 🛑 A replay is the refusal whose source matters: the same redeemed
         * response arriving again is an attack in progress or a client bug,
         * and an operator needs the address to tell which. §8.22.2 allows a
         * raw address in one place, so it goes there, linked to this event,
         * and the chain keeps only identifiers (§8.22.5). C-14's exit
         * criterion: a reused nonce writes its own `security_events` row.
         */
        $replay = match ($refused->rejection) {
            OidcRejection::NonceReplayed => SecurityEvent::OidcNonceReplayed,
            OidcRejection::AssertionReplayed => SecurityEvent::OidcAssertionReplayed,
            default => null,
        };

        if ($replay !== null) {
            SecurityEvents::record(
                $replay,
                organisationId: $organisationId,
                subjectType: $subjectType,
                subjectId: $bindingId,
                auditEventId: $eventId,
            );
        }
    }

    /** Record a successful login, so the chain holds both outcomes. */
    public static function succeeded(BindingContext $binding, string $readerIdentityId): void
    {
        Audit::record(
            action: 'oidc.login.succeeded',
            actorType: ActorType::System,
            organisationId: $binding->organisationId,
            subjectType: 'reader_identity',
            subjectId: $readerIdentityId,
            payload: [
                'driver' => 'oidc',
                'binding' => Uuid::toText($binding->id),
            ],
        );
    }
}
