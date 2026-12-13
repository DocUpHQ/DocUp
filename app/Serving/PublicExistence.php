<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Serving;

/**
 * 🛑 §8.12.23's "the resource's existence is already public", as the serving
 * path asks it.
 *
 * The same two columns the reader gate gives the kernel for case (b), project
 * and version both public, plus §8.20.1's preview, which is never publicly
 * cached and whose paths are a pull request's contents: a cached "no such
 * page" on a preview tells anyone watching what the change has not added yet.
 *
 * 🛑 One definition for both doors. The document proxy and the addons payload
 * ask the same question about the same names (RM-240), and two copies of it
 * would be two doors that could disagree about what exists. A class of its
 * own because a controller exposes nothing but its actions (the Laravel
 * architecture preset).
 */
final class PublicExistence
{
    /**
     * Whether a refusal may say what it refused, rather than answer as if
     * nothing were there.
     */
    public static function of(?SnapshotMount $mount, ?SnapshotVersion $version): bool
    {
        return $mount !== null
            && $version !== null
            && $mount->project->visibility === 'public'
            && $version->visibility === 'public'
            && ! $version->isPreview();
    }
}
