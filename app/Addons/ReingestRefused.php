<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Addons;

use App\Support\Refusal;

/**
 * 🛑 A chrome re-ingest that did not move the version onto the new build
 * (§8.15.4, RM-657).
 *
 * The job reported "published" and counted the version done while readers
 * kept the old injector: a rollback pin refused the publish, or the primary
 * mount selected by ref, commit or a pinned build and chose the old build
 * again. The next run found the same versions stale and stored another full
 * copy of each. A refusal names the reason, so the command can say what a
 * person has to do and count the version as not done.
 */
final class ReingestRefused extends \RuntimeException implements Refusal
{
    /**
     * @param  'pinned'|'not_selected'|'not_primary'|'awaiting_approval'|'awaiting_component'|'lost_race'  $reason
     */
    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }

    /** `reingest.<reason>`, the identifier a script matches. */
    public function identifier(): string
    {
        return 'reingest.'.$this->reason;
    }
}
