<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Seo;

use App\Auth\OrganisationContext;
use App\Models\Project;
use Illuminate\Support\Facades\DB;

/**
 * 🛑 §8.12.21's generated files, rebuilt when the authorised view changes
 * (Phase 40, RM-243).
 *
 * `sitemap.xml`, `llms.txt` and `llms-full.txt` are built from what an
 * anonymous reader may read. Until Phase 40 only a publish rebuilt them, so a
 * project made members-only, a version made private or a rule protecting
 * `/internal` left every URL and title they listed public until the next
 * publish — which, for a project withdrawn on purpose, may be never.
 *
 * Every one of those changes moves `projects.authz_epoch`, and every one goes
 * through `App\Support\Invalidation::bumpAuthz()`, which calls
 * {@see self::schedule()}. That is the whole hook: one call site, so a cause
 * added later is covered without anybody remembering this class.
 *
 * 🛑 **After the commit, never inside it.** The rebuild reads the project, its
 * versions and its policy as an anonymous reader would see them. Inside the
 * transaction it would read the uncommitted change, and a rollback would leave
 * a sitemap built from a state that never existed. `DB::afterCommit()` runs the
 * callback once the outermost transaction commits, drops it on a rollback, and
 * runs it at once when there is no transaction.
 *
 * 🛑 **Not the defence on its own.** A rebuild can fail (the store is down) or
 * lose a race with the next change. `GeneratedFileController`
 * refuses any copy stamped with an epoch other than the project's current one,
 * so a failure here leaves the files absent, never stale. That is why a failure
 * is reported and not rethrown: the change the operator made has committed and
 * is already in force, and turning its response into a 500 would tell them it
 * had not.
 */
final class RegenerateAfterAuthorisation
{
    /**
     * Rebuild a project's generated files once the current transaction commits.
     *
     * Not deduplicated. Two rule writes in one request rebuild twice, which
     * costs a second write of four small files. A per-process "already
     * scheduled" set would cost more: a rolled-back transaction drops its
     * callback but not the entry, and a long-running worker would then never
     * rebuild that project again.
     *
     * @param  string  $projectId  raw 16 bytes
     */
    public static function schedule(string $projectId): void
    {
        DB::afterCommit(static function () use ($projectId): void {
            try {
                $project = app(OrganisationContext::class)->acrossAllOrganisations(
                    static fn (): ?Project => Project::query()->find($projectId),
                );

                if ($project instanceof Project) {
                    GeneratedArtifacts::forProject($project);
                }
            } catch (\Throwable $failure) {
                report($failure);
            }
        });
    }
}
