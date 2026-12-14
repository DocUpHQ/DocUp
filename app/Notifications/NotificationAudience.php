<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Notifications;

use App\Models\NotificationSubscription;

/**
 * Who a §8.18.1 event reaches when nobody has said otherwise.
 *
 * 🛑 **An enum asked of the event, not a decision taken at the send.** Before
 * this, four producers each chose their own recipients — `BuildGovernor`
 * looped over project owners, `BreakGlass` called the facade with
 * organisation owners, and `DomainFailing` and `PolicyReachabilityChanged`
 * each carried a static `dispatch()` that looked them up again. Four rules,
 * four places to forget an unsubscribe, and nothing that could be read to
 * answer "who gets told about a certificate failure". The event is the only
 * thing that knows; {@see NotificationEvent::defaultAudience()} is where it
 * says so, and the match there is exhaustive so a case added later is a
 * compile error rather than a silent nobody.
 *
 * 🛑 This is the **default**, not the policy. An explicit
 * {@see NotificationSubscription} replaces it entirely — see
 * {@see Notifications::recipientsFor()} for why replacing rather than adding
 * is the only honest reading of a preference centre.
 */
enum NotificationAudience: string
{
    /**
     * §8.18.2's floor: the owners of the project the event names.
     *
     * Reaches nobody when the event carries no project, which is why
     * {@see NotificationEvent::isProjectScoped()} and this must agree — a test
     * asserts they do rather than leaving the pair to be noticed when a build
     * failure mails nobody.
     */
    case ProjectOwners = 'project_owners';

    /** The organisation's owners: a domain, a certificate, a quota. */
    case OrganisationOwners = 'organisation_owners';

    /**
     * Only the person the event is about.
     *
     * 🛑 An invitation, a password reset, a second factor and an erasure
     * receipt are addressed to one mailbox and fanning them out to owners
     * would disclose the subject's own security events to their colleagues.
     * {@see Notifications::dispatch()} refuses this audience without a
     * subject rather than falling back to owners.
     */
    case Subject = 'subject';

    /**
     * §8.12.20's operator alert: whoever holds `installation_owner`.
     *
     * 🛑 Not the project's owners, even for an event that names a project.
     * A break-glass grant is access somebody took **over** a project's own
     * policy, so telling only that project's owners would tell the people
     * whose policy was bypassed and nobody above them. The audience is a
     * property of who needs to act, not of what the event is attached to.
     */
    case InstallationOwners = 'installation_owners';

    /** @return list<string> */
    public static function identifiers(): array
    {
        return array_map(static fn (self $audience): string => $audience->value, self::cases());
    }
}
