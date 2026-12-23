<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Notifications;

/**
 * What became of one person's digest (RM-677, §8.18.4).
 *
 * The digest command acts on the difference: a refused recipient's items are
 * spent, as a bounce stops the next mail anyway, while items the mail server
 * never took are released, so the next run sends them.
 */
enum DigestOutcome
{
    /** The mail server took it. */
    case Sent;

    /** The mail server refused the recipient; the bounce is recorded. */
    case RecipientRefused;

    /** The mail server failed for some other reason, about itself. */
    case NotSent;
}
