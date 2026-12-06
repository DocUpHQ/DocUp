<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Previews\Announce;

use App\Previews\PreviewAnnouncer;

/**
 * What came of one announcement (§8.20.5).
 *
 * 🛑 **Every case here is a non-failure**, and that is the requirement
 * rather than a design preference: §8.20.5 says the posting must degrade
 * gracefully, "**never failing a build**". So this enum has no error case
 * that a caller could reasonably turn into one — a refusal, a rate limit and
 * an absent credential are all reported, audited and returned, and the
 * preview is unaffected by all three.
 *
 * The thing that makes this real is that nothing reads the return value as a
 * gate. {@see PreviewAnnouncer} is called for its effect and
 * the outcome exists for the audit trail and the tests.
 */
enum AnnouncementOutcome: string
{
    /** A status check, and a comment that did not exist before. */
    case Posted = 'posted';

    /** A status check, and the existing comment edited in place. */
    case Updated = 'updated';

    /**
     * 🛑 §8.20.5's named degradation. The provider is rate-limiting us, the
     * preview is fine, and the build is not told.
     */
    case RateLimited = 'rate_limited';

    /** The provider has no API dialect — `generic`, by §8.3's design. */
    case Unsupported = 'unsupported';

    /**
     * No **usable** credential is attached to the repository.
     *
     * Either none at all, or one of a kind no provider API accepts: a
     * `deploy_key` is an SSH key, and a `github_app` credential needs a
     * signed-JWT exchange for an installation token that is a flow of its
     * own. The kind travels in the audit payload, so an operator sees why
     * nothing was posted.
     */
    case NoCredential = 'no_credential';

    /** The provider answered, and not with a success or a rate limit. */
    case Refused = 'refused';
}
