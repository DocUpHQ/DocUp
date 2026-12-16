<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Webhooks\Outgoing;

use App\Egress\HardenedEgressClient;
use App\Notifications\NotificationEvent;

/**
 * Why an outgoing-webhook write was refused, as a stable identifier.
 *
 * 🛑 §8.1.11 public contract: these reach the API's error bodies, the audit
 * log and an operator's tooling, so renaming one breaks something outside
 * this repository.
 */
enum EndpointRejection: string
{
    /** Not an absolute URL, or longer than the column. */
    case UrlMalformed = 'webhook.endpoint_url_malformed';

    /**
     * 🛑 The scheme allowlist, refused at the write rather than at the first
     * delivery.
     *
     * {@see HardenedEgressClient} would refuse `http://` on the
     * wire anyway (§8.3.9), and that is precisely the problem: an endpoint
     * saved with a scheme that can never deliver is a destination an operator
     * believes is configured, which they discover when the event that
     * mattered did not arrive. The write is where a human is present to read
     * the refusal.
     */
    case UrlSchemeUnsupported = 'webhook.endpoint_url_scheme_unsupported';

    /**
     * 🛑 §8.19.4's event list may not be empty, and an empty list is not a
     * wildcard.
     *
     * A destination receiving "everything" would start receiving events added
     * in a later phase without anybody deciding it should — a disclosure
     * decision made by a release note.
     */
    case NoEvents = 'webhook.endpoint_no_events';

    /** An identifier that is not in §8.18.1's catalogue. */
    case EventUnknown = 'webhook.endpoint_event_unknown';

    /**
     * 🛑 An event §8.18.3 keeps off this channel, named explicitly rather
     * than silently dropped.
     *
     * {@see NotificationEvent::deliverableToWebhook()} holds the rule and the
     * reason. Refusing at the write is the whole point: a mail-only event
     * accepted here and then filtered at delivery would be an operator
     * waiting for a `user.password_reset` webhook that was never going to come,
     * with nothing anywhere saying why.
     */
    case EventNotDeliverable = 'webhook.endpoint_event_not_deliverable';

    /**
     * 🛑 A state an operator may not declare.
     *
     * `active` and `disabled` are decisions; `auto_disabled` is a consequence
     * DocUp records after five dead-lettered deliveries. Accepting it here
     * would let a script reproduce the symptom of a broken receiver without
     * the failures that justify it — and an operator reading `auto_disabled`
     * would draw a conclusion about their receiver that nothing supports.
     */
    case StateNotSettable = 'webhook.endpoint_state_not_settable';
    /** The project named does not belong to this organisation (§8.2.1). */
    case ProjectUnknown = 'webhook.endpoint_project_unknown';

    /** The delivery cannot be replayed: it has not failed. */
    case DeliveryNotReplayable = 'webhook.delivery_not_replayable';

    /** The identifier §8.5.15 spells, which the case's value already is. */
    public function identifier(): string
    {
        return $this->value;
    }
}
