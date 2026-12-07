<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Retention;

use App\Models\Component;
use App\Models\ComponentSource;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\Repository;
use App\Models\Team;

/**
 * Every soft-deletable model the §8.22.6 hard purge must reach, in purge order.
 *
 * ## 🛑 What this list is for, and the defect that produced it
 *
 * §8.22.6 makes `deleted_at` "a **recovery window, not a state**", with the
 * reason stated outright: "Soft-deleted rows otherwise retain personal data
 * indefinitely while the product claims erasure."
 *
 * Phase 02 shipped `docup:purge` against `projects` and `organisations`, which
 * were the two soft-deletable models that existed. By Phase 34 there were
 * **seven**, and the purge still reached two: `components`,
 * `component_sources`, `project_versions`, `repositories` and `teams` soft-
 * deleted and were never hard-purged. A deleted team's membership rows — which
 * §8.22.7 classifies as personal — sat behind a `deleted_at` for ever, while
 * `docup:purge` reported success every night and the operator documentation
 * said thirty days.
 *
 * The shape is the one this build keeps finding: a control that is correct
 * everywhere it is called and is not called everywhere. Nothing was wrong with
 * the purge. The list it worked from was written once and the schema kept
 * growing.
 *
 * So the list is declared here and an architecture test asserts that **every**
 * model using `SoftDeletes` appears in it. Adding the trait to a new model and
 * forgetting this file fails the build, which is the only arrangement in which
 * forgetting is visible.
 *
 * ## Order
 *
 * Children before parents. A parent's `forceDelete()` cascades, so purging the
 * parent first would take the child's rows without the child's audit event —
 * and §8.22.4 wants an event per state-changing action, not per surviving row.
 * Ordering it this way means every row that goes is described by an event
 * written while its subject still existed, which is also the only order in
 * which §8.22.1's retention of events past their data is actually possible.
 */
final class Purgeable
{
    /**
     * Soft-deletable models, in purge order, with the audit action each emits.
     *
     * The action names follow the `project.purged` event Phase 02 established.
     *
     * @var array<class-string, array{action: string, note: string}>
     */
    public const array MODELS = [
        ProjectVersion::class => [
            'action' => 'version.purged',
            'note' => 'a version holds no personal data itself, but its manifests and build rows reference one',
        ],
        ComponentSource::class => [
            'action' => 'component_source.purged',
            'note' => 'carries the repository reference and the credential binding that fetched it',
        ],
        Component::class => [
            'action' => 'component.purged',
            'note' => 'purged after its sources so a cascade never takes a source silently',
        ],
        Repository::class => [
            'action' => 'repository.purged',
            'note' => 'a repository URL can name a person; §8.22.7 classifies it accordingly',
        ],
        Team::class => [
            'action' => 'team.purged',
            'note' => '🛑 the membership rows are personal data, and this is the model the purge used to miss',
        ],
        Project::class => [
            'action' => 'project.purged',
            'note' => 'cascades its remaining rows; the slug reservation is already in place from Deletions',
        ],
        Organisation::class => [
            'action' => 'organisation.purged',
            'note' => 'last, because everything above can belong to one',
        ],
    ];

    /**
     * The audit action for a model.
     *
     * @param  class-string  $model
     *
     * @throws \InvalidArgumentException when the model is not declared
     */
    public static function actionFor(string $model): string
    {
        $entry = self::MODELS[$model] ?? null;

        if ($entry === null) {
            throw new \InvalidArgumentException(
                $model.' is soft-deletable but is not in Purgeable::MODELS (§8.22.6)',
            );
        }

        return $entry['action'];
    }
}
