<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Webhooks;

use App\Previews\PreviewVersions;

/**
 * What a provider says happened to a pull request (§8.20).
 *
 * 🛑 Four cases, because five providers send about thirty event names between
 * them and only these four change what a preview must do. Normalising here
 * rather than per provider is what lets {@see PreviewVersions}
 * be tested without a payload fixture per provider per action.
 *
 * `Reopened` is kept distinct from `Opened` deliberately. A reopened pull
 * request already has a preview row and a version — recreating either would
 * fail on the unique index — so the two cases reach the same method and the
 * difference is only in what gets audited. Collapsing them would be fine
 * today and wrong the moment either needs its own status check.
 */
enum PullRequestAction: string
{
    case Opened = 'opened';

    /** A push to the head branch of an open pull request. */
    case Synchronised = 'synchronised';

    case Reopened = 'reopened';

    /**
     * Closed, merged or declined.
     *
     * 🛑 One case for all three, because §8.20.4 makes no distinction:
     * "Previews MUST expire after the pull request closes." A merged pull
     * request's preview is as finished as a rejected one's, and treating
     * merge as special is how a merged branch's preview stays up for ever.
     */
    case Closed = 'closed';

    /** Whether this action should produce or move a preview. */
    public function opensPreview(): bool
    {
        return $this !== self::Closed;
    }
}
