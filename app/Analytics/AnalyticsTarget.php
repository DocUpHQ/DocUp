<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Analytics;

use App\Models\Project;
use App\Serving\SnapshotProject;

/**
 * The project a measurement is about, and its two switches.
 *
 * 🛑 A value object rather than a `Project` model, because the two places that
 * record are the two places that must not run a query.
 *
 * The beacon is one POST per page view and the broken-link capture sits on the
 * 404 path, which §9.3.5 names as a rate-limited abuse class. Both already hold
 * a {@see SnapshotProject} — the routing snapshot carries the switches for
 * exactly this reason — so {@see self::fromSnapshot()} is free. The dashboard
 * and the search endpoint hold a model instead, and {@see self::fromModel()} is
 * for them.
 *
 * Two constructors, one shape, and the recorder below never learns which it
 * came from: that is what stops a hot path from quietly acquiring a query
 * because the only available constructor needed a model.
 */
final readonly class AnalyticsTarget
{
    /**
     * @param  string  $projectId  raw 16 bytes
     * @param  bool  $analyticsEnabled  §8.17.1's per-project switch
     * @param  bool  $brokenLinkReportsEnabled  §8.17.7's separate switch
     */
    public function __construct(
        public string $projectId,
        public bool $analyticsEnabled,
        public bool $brokenLinkReportsEnabled,
    ) {}

    /** From the routing snapshot — the no-query path. */
    public static function fromSnapshot(SnapshotProject $project): self
    {
        return new self(
            projectId: $project->id,
            analyticsEnabled: $project->analyticsEnabled,
            brokenLinkReportsEnabled: $project->brokenLinkReportsEnabled,
        );
    }

    /**
     * From a loaded model.
     *
     * 🛑 `getRawOriginal('id')` rather than `$project->id`: the key is
     * `BINARY(16)` and the model casts it to text for display, so the attribute
     * is a 36-character string and the column wants 16 bytes. Writing the cast
     * value would insert a row whose `project_id` matches nothing and whose
     * foreign key would be refused — which is the loud failure, and the reason
     * this is a named constructor rather than an inline array at each call
     * site.
     *
     * 🛑 Narrowed, not cast, and it throws rather than defaulting. The raw
     * key is a string on every persisted model, so a non-string here means
     * either an unsaved model or a schema that no longer matches - and `(string)`
     * would turn both into `''`, which is a 0-byte `project_id` the foreign key
     * refuses on insert. The docblock above explains that the loud failure is
     * the point; this makes it loud HERE, at the line that knows why, instead
     * of several frames later as an integrity-constraint violation.
     *
     * @throws \LogicException if the project has no raw key
     */
    public static function fromModel(Project $project): self
    {
        $id = $project->getRawOriginal('id');

        if (! is_string($id)) {
            throw new \LogicException(
                'AnalyticsTarget::fromModel needs a persisted project; `id` is '.get_debug_type($id),
            );
        }

        return new self(
            projectId: $id,
            analyticsEnabled: $project->analytics_enabled === true,
            brokenLinkReportsEnabled: $project->broken_link_reports_enabled === true,
        );
    }
}
