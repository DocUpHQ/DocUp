<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Audit;

/**
 * The events that earn a raw IP address a row in `security_events`.
 *
 * 🛑 A closed vocabulary, and that is a privacy control rather than tidiness.
 * §8.22.2 confines raw addresses to one table for seven days; an open `string`
 * parameter would let any caller widen what reaches that table — up to an
 * address per page view — without anyone deciding to. Here each new kind of
 * event is a new case, which is a line a reviewer reads.
 *
 * 🛑 Each value is the **same identifier** the audit chain records as the
 * refusal's reason code, so a `security_events` row joins its chained event on
 * the event name as well as on `audit_event_id`.
 */
enum SecurityEvent: string
{
    /**
     * §8.12.18: an OIDC authorisation response presented to the callback after
     * it was redeemed. Its `nonce` has already answered one login, so this is
     * a replay rather than an expiry (C-14).
     */
    case OidcNonceReplayed = 'oidc.nonce_replayed';

    /**
     * §8.24.12: an ID-JAG presented to the token endpoint after it was used.
     * It is single-use and lives five minutes, so this is a client that
     * retries wrongly or somebody who captured one, and the address says which.
     */
    case OidcAssertionReplayed = 'oidc.assertion_replayed';

    /*
     * SAML's attacks, whose source an operator is told to find (saml.md).
     * They recorded none (RM-788, B06-14).
     */
    case SamlSignatureWrapped = 'saml.signature_wrapped';

    case SamlEntityDeclarationRefused = 'saml.entity_declaration_refused';

    case SamlCommentInValueRefused = 'saml.comment_in_value_refused';

    case SamlAssertionReplayed = 'saml.assertion_replayed';
}
