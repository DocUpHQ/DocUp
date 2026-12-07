<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Features;

/**
 * The three scopes §8.22.10 names, in resolution order.
 *
 * Narrowest first, and that order is the whole semantics: a project override
 * beats its organisation's, which beats the installation's. Anything else
 * would make a tenant-level rollout unable to exclude one project, or an
 * installation-level switch unable to be tried on one tenant.
 */
enum FeatureScope: string
{
    case Project = 'project';
    case Organisation = 'organisation';
    case Installation = 'installation';

    /**
     * The scopes a per-row override can carry.
     *
     * Installation scope is NOT one of them: it lives in the environment, in
     * `config/features.php`, where an operator with a shell sets it. Storing
     * it in a row as well would give the same value two homes and no rule
     * about which wins.
     *
     * @return list<self>
     */
    public static function storable(): array
    {
        return [self::Project, self::Organisation];
    }
}
