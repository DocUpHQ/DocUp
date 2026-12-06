<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Previews\Announce;

/**
 * What the pull request is told about its preview (§8.20.5).
 *
 * 🛑 Four cases rather than the two a status check has, because the provider
 * vocabularies do not agree and the mapping must be made once, visibly.
 * GitHub wants `pending|success|failure|error`, GitLab
 * `pending|running|success|failed|canceled`, Bitbucket Cloud
 * `INPROGRESS|SUCCESSFUL|FAILED|STOPPED`. A dialect that mapped these
 * ad-hoc would eventually send one provider a state another provider's
 * vocabulary allows, and the provider's answer to that is a 422 the build
 * would then be told about.
 */
enum AnnouncementState: string
{
    /** The preview exists and its build has not published yet. */
    case Pending = 'pending';

    /** The preview is published and the link serves. */
    case Ready = 'ready';

    /** The preview's build failed; the link would 404. */
    case Failed = 'failed';

    /** The pull request closed and the preview is gone (§8.20.4). */
    case Removed = 'removed';

    /**
     * The one-line summary a status check carries.
     *
     * Short on purpose: GitHub truncates a status description at 140
     * characters and Bitbucket Server at 255, and a sentence cut in half is
     * worse than a short one.
     */
    public function description(): string
    {
        return match ($this) {
            self::Pending => 'Building documentation preview',
            self::Ready => 'Documentation preview ready',
            self::Failed => 'Documentation preview failed to build',
            self::Removed => 'Documentation preview removed',
        };
    }
}
