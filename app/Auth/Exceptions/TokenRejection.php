<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Auth\Exceptions;

use App\Auth\ApiTokens;
use App\Support\Refusal;

/**
 * Why a token would not be minted, rotated or revoked, as a stable identifier
 * (§8.13.6, §8.19.2).
 *
 * 🛑 **These identifiers are the reason this enum exists at all.**
 * The dashboard renders {@see TokenRejected}'s *message*, and a message is all a
 * human needs, but §8.19.1's API reaches the minter too. `bootstrap/app.php` turns
 * a {@see Refusal}
 * into `{"error": "<identifier>"}` with a 422 and anything else into a 500 —
 * so without this enum the token endpoint would have answered **500** for
 * every refusal the service states perfectly well, and 500 is the answer a CI
 * script retries.
 *
 * 🛑 §8.1.11 public contract: these reach the API, an operator's tooling and
 * §9.4's corpus, so renaming one is a breaking change rather than a tidy-up.
 */
enum TokenRejection: string
{
    /** A token granting nothing can only ever fail. */
    case NoCapabilities = 'token.no_capabilities';

    /** 🛑 §8.13.6: no token may hold installation-scope administrative capability. */
    case InstallationAdministrative = 'token.installation_administrative';

    /** 🛑 A token may not exceed the capabilities of the **person** minting it. */
    case ExceedsMinter = 'token.exceeds_minter';

    /**
     * 🛑 A token may not exceed the capabilities of the **credential** minting
     * it (§8.19.2).
     *
     * The API-only half of the rule above, and a different question: through
     * the dashboard the actor is a user, and through §8.19.1's API the actor is
     * a token whose set may be deliberately narrower than its holder's. See
     * {@see ApiTokens::mintOnBehalfOf()}.
     */
    case ExceedsCredential = 'token.exceeds_credential';

    /**
     * 🛑 A token may not reach further than the credential minting it
     * (§8.13.6, §8.19.2).
     *
     * Scope, not capability. A credential narrowed to one project that could
     * mint an organisation-wide token would undo its own narrowing in one
     * call, and the capability clamp would not notice: the capability list
     * would be identical and only the reach would differ.
     */
    case ExceedsCredentialScope = 'token.exceeds_credential_scope';

    /**
     * 🛑 Network, not scope (RM-497). A credential bound to a range that could
     * mint an unbound token would undo its own binding in one call: the
     * binding exists so that a stolen credential is useless elsewhere.
     */
    case ExceedsCredentialNetwork = 'token.exceeds_credential_network';

    /** 🛑 A token may not outlive the credential that minted it (RM-497). */
    case ExceedsCredentialLifetime = 'token.exceeds_credential_lifetime';

    /**
     * A capability string this build does not define.
     *
     * A stable identifier rather than a framework validation body, because
     * `Capability::from()` on a typo is a 500 and a 500 is the answer a CI
     * script retries. The valid vocabulary is published by the endpoint's
     * index, so a client never has to guess.
     */
    case CapabilityUnknown = 'token.capability_unknown';

    /** A scope this build does not define. */
    case ScopeUnknown = 'token.scope_unknown';

    /** A project or collection scope with no project or collection named (RM-805, B19-13). */
    case ScopeIdMissing = 'token.scope_id_missing';

    /** The requested expiry has already passed. */
    case ExpiryInThePast = 'token.expiry_in_the_past';

    /** 🛑 §8.13.6's lifetime cap. */
    case ExpiryTooFar = 'token.expiry_too_far';

    /** 🛑 §8.13.6's CIDR binding, unparseable — refused rather than stored. */
    case CidrInvalid = 'token.cidr_invalid';

    /** The binding is longer than a credential binding should be. */
    case CidrTooMany = 'token.cidr_too_many';

    /** 🛑 Only a token's own holder may rotate it; rotation returns a plaintext. */
    case NotYours = 'token.not_yours';

    /** 🛑 An expired, revoked or undefinable token cannot be rotated. */
    case NotRotatable = 'token.not_rotatable';

    /** 🛑 Rotating twice would leave three live secrets in one family. */
    case AlreadyRotated = 'token.already_rotated';

    /** 🛑 An overlap window may only be shortened. */
    case OverlapExtended = 'token.overlap_extended';

    /** 🛑 Rotating a successor while its predecessor still works would leave three (RM-787, B58-4). */
    case PredecessorLive = 'token.predecessor_live';

    /** The stable identifier the API answers with: the case's value. */
    public function identifier(): string
    {
        return $this->value;
    }
}
