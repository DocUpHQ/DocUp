<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * §8.7.5 gains a ninth selector: `pinned_commit` (Phase 32).
 *
 * 🛑 A ref name is namespaced to a repository; a commit id is not. §8.20.1
 * re-pins a preview's affected mount at the pull request's head, and a head
 * named by ref is resolved against the *base* repository's builds — so a
 * fork pull request from a branch called `develop` resolves the base
 * repository's own `develop`. The preview builds, looks right, and shows a
 * reviewer content the contributor never wrote. None of §8.7.5's seven
 * selectors can express "this commit", so the amendment is additive rather
 * than a reinterpretation of one of them.
 *
 * No column is added, so there is no new data classification to register
 * (§8.22.7). `selector_value` already carries one and already holds
 * attacker-influenced strings: a ref name on `pinned_ref` is chosen by
 * whoever opened the pull request.
 */
return new class extends Migration
{
    /**
     * Enum members, in §8.7.5's order with the two local additions.
     *
     * @var list<string>
     */
    private const array KINDS = [
        'latest_success',
        'pinned_build',
        'pinned_ref',
        'pinned_commit',
        'track_branch',
        'track_tag_pattern',
        'track_semver_range',
        'latest_release',
        'mirror_label',
    ];

    public function up(): void
    {
        DB::statement($this->modify(self::KINDS));
    }

    /**
     * 🛑 Down rewrites `pinned_commit` mounts to `pinned_build` before
     * narrowing the enum, rather than letting MySQL coerce them to the empty
     * string.
     *
     * `pinned_build` because it is the only other selector that names one
     * immovable input, so a rolled-back preview mount resolves to nothing —
     * `selector_value` holds a commit id and no build has that id — instead
     * of resolving to whatever the base repository's branch of that name
     * built last. Unresolved is visible; wrong content is not.
     */
    public function down(): void
    {
        DB::table('component_mounts')
            ->where('selector_kind', 'pinned_commit')
            ->update(['selector_kind' => 'pinned_build']);

        DB::statement($this->modify(array_values(array_filter(
            self::KINDS,
            static fn (string $kind): bool => $kind !== 'pinned_commit',
        ))));
    }

    /** @param  list<string>  $kinds */
    private function modify(array $kinds): string
    {
        $members = implode(',', array_map(
            static fn (string $kind): string => "'".$kind."'",
            $kinds,
        ));

        return 'ALTER TABLE component_mounts MODIFY selector_kind ENUM('
            .$members.") NOT NULL DEFAULT 'latest_success'";
    }
};
