<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Retention;

use Illuminate\Support\Facades\DB;

/**
 * §20.3's `manifest_revisions` class: the last N revisions of each version,
 * and every older one something still needs.
 *
 * 🛑 The count alone would break two promises, so three revisions are kept
 * whatever their age: the published one, which is what readers are served;
 * the one it replaced, which §8.8.6 keeps resolvable for its window; and the
 * one before the published one, which is where §8.8.5's rollback goes. They
 * fall outside the last N only after rollbacks, which is exactly when
 * somebody is about to want them.
 *
 * A live preview and an unpromoted candidate (§20.3) need no rule of their
 * own: each is a version, and what it serves is its published revision.
 */
final readonly class ManifestRevisions
{
    /** Versions examined per run, so one night cannot run unbounded. */
    public const int MAX_VERSIONS = 5_000;

    /** @param  Retention  $retention  how many revisions are kept (§20.3) */
    public function __construct(private Retention $retention) {}

    /**
     * Delete the revisions nothing needs, or count them.
     *
     * @return array{class: string, deleted: int, incomplete: bool, detail: string}
     */
    public function prune(bool $dryRun): array
    {
        $keep = $this->retention->figure(RetentionClass::ManifestRevisions) ?? 20;

        $versions = DB::table('project_version_manifests')
            ->select('project_version_id')
            ->groupBy('project_version_id')
            ->havingRaw('COUNT(*) > ?', [$keep])
            ->orderByRaw('COUNT(*) DESC')
            ->limit(self::MAX_VERSIONS)
            ->pluck('project_version_id');

        $deleted = 0;

        foreach ($versions as $version) {
            if (is_string($version)) {
                $deleted += $this->pruneVersion($version, $keep, $dryRun);
            }
        }

        return [
            'class' => RetentionClass::ManifestRevisions->value,
            'deleted' => $deleted,
            'incomplete' => $versions->count() === self::MAX_VERSIONS,
            'detail' => 'revisions before the last '.$keep.' of a version, except any it serves or could roll back to',
        ];
    }

    /**
     * @param  string  $version  raw 16 bytes
     */
    private function pruneVersion(string $version, int $keep, bool $dryRun): int
    {
        /*
         * 🛑 Under the lock a publish and a rollback take on the same row, so
         * the pointers read here are the pointers while the rows go. Without
         * it a rollback could land on a revision between this reading which
         * ones are needed and deleting the rest.
         */
        return DB::transaction(static function () use ($version, $keep, $dryRun): int {
            $pointers = DB::table('project_versions')
                ->where('id', $version)
                ->lockForUpdate()
                ->first(['published_manifest_id', 'previous_manifest_id']);

            $revisions = DB::table('project_version_manifests')->where('project_version_id', $version);

            $oldestKept = (clone $revisions)->orderByDesc('revision')->offset($keep - 1)->limit(1)->value('revision');

            $published = $pointers->published_manifest_id ?? null;

            $rollbackTarget = (clone $revisions)
                ->where('revision', '<', (clone $revisions)->where('id', $published)->select('revision'))
                ->orderByDesc('revision')
                ->value('id');

            $needed = array_filter([$published, $pointers->previous_manifest_id ?? null, $rollbackTarget], is_string(...));

            $doomed = $revisions->where('revision', '<', $oldestKept)->whereNotIn('id', $needed);

            return $dryRun ? $doomed->count() : $doomed->delete();
        });
    }
}
