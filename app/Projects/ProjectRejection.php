<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Projects;

use App\Collections\CollectionAlias;

/**
 * Why a project write was declined (§8.2).
 *
 * The identifiers are part of the public API contract once they have shipped
 * (§8.1.11): §8.19.1's OpenAPI document names them and §9.4's abuse corpus
 * states expectations as "a status code or a stable error identifier". Renaming
 * one breaks a caller's `if`.
 */
enum ProjectRejection: string
{
    /** The slug cannot be a URL path segment — see {@see CollectionAlias}. */
    case SlugUnusable = 'project.slug_unusable';

    /**
     * 🛑 Reported from the database's own unique index, never from a prior
     * SELECT.
     *
     * Two requests creating `docs` in one organisation at the same moment both
     * pass a look-before-you-leap check and one of them then violates the
     * index — so the check would turn a clean 422 into a 500 under exactly the
     * concurrency a provisioning script produces.
     */
    case SlugTaken = 'project.slug_taken';

    /**
     * A project may not be deleted while it still carries published content.
     *
     * 🛑 Not a convenience. §8.2's deletion is the operator's decision and
     * §8.22 keeps a tombstone, but a project deleted out from under a live
     * domain mount leaves §8.9.3's resolver with a mount pointing at nothing —
     * which is a 500 on a reader's URL, not a 404.
     */
    case StillMounted = 'project.still_mounted';

    /**
     * 🛑 §8.1.5: under `DOCUP_UNSAFE_SINGLE_ORIGIN` every project is public, so
     * a write that would make one anything else is refused (A-01).
     * Refused rather than corrected: an operator who asked for `members` and
     * silently got `public` would believe the project private.
     */
    case PublicOnly = 'project.public_only';

    /**
     * A reader-chrome or version-order setting outside its vocabulary
     * (RM-55 D1-03, RM-111 A-12): an unknown `chrome_mode` or
     * comparator, a takeover selector outside the conservative grammar, or a
     * version order that is not a list of this project's slugs.
     */
    case SettingRefused = 'project.setting_refused';

    /**
     * §8.8.10's projects-per-organisation quota (RM-45): the organisation
     * already holds the installation's limit of live projects.
     */
    case QuotaExceeded = 'project.quota_exceeded';
}
