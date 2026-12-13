<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Versions;

use App\Models\Project;

/**
 * 🛑 §8.6.5's explicit custom order (Phase 43, RM-111 A-12): the project's
 * `version_order`, a list of version slugs, newest first.
 *
 * §8.6.4 requires the **same** comparator to drive `stable` and the flyout,
 * so this is consulted by every place that orders versions —
 * {@see VersionOrder}, {@see ChannelResolver} and the old-version banner —
 * and never by one of them alone. Each asks {@see self::compare()} first and
 * falls back to {@see VersionComparator} only when it answers null.
 *
 * Keyed by slug, so one list orders every language of a translation group.
 */
final readonly class ExplicitVersionOrder
{
    /** @param  array<string, int>  $rank  slug => its index, 0 the newest */
    private function __construct(private array $rank) {}

    /** The project's explicit order, or null when its comparator is not `custom`. */
    public static function of(Project $project): ?self
    {
        if (VersionComparator::fromStored($project->version_comparator) !== VersionComparator::Custom) {
            return null;
        }

        return new self(array_flip(self::slugsOf($project->version_order)));
    }

    /**
     * The stored list, normalised: strings only, first occurrence kept.
     *
     * @return list<string>
     */
    public static function slugsOf(mixed $stored): array
    {
        if (is_string($stored)) {
            $stored = json_decode($stored, true);
        }

        if (! is_array($stored)) {
            return [];
        }

        return array_values(array_unique(array_filter($stored, 'is_string')));
    }

    /**
     * Compare two versions by slug, newest **last** (as
     * {@see VersionComparator::compare()}). Slugs rather than models, so the
     * serving path's snapshot versions and the database's rows are ordered by
     * the one method.
     *
     * Null when neither is listed, so the caller's comparator decides; a
     * listed version is newer than every unlisted one, so a branch nobody
     * placed cannot land in the middle of a curated list.
     */
    public function compare(string $a, string $b): ?int
    {
        $left = $this->rank[$a] ?? null;
        $right = $this->rank[$b] ?? null;

        if ($left === null && $right === null) {
            return null;
        }

        if ($left === null) {
            return -1;
        }

        if ($right === null) {
            return 1;
        }

        // A smaller index is newer, and newer compares greater.
        return $right <=> $left;
    }

    /** Whether the list names this slug at all. */
    public function lists(string $slug): bool
    {
        return array_key_exists($slug, $this->rank);
    }
}
