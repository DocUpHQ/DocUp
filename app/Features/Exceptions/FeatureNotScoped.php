<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Features\Exceptions;

use App\Features\Feature;
use App\Features\FeatureScope;

/**
 * An override at a scope the flag does not declare.
 *
 * Refused rather than ignored: a row written for a scope nothing consults is
 * a setting an administrator can see, set, and watch have no effect.
 */
final class FeatureNotScoped extends \LogicException
{
    /** An override at a scope the flag does not declare, which would never be read. */
    public static function for(Feature $feature, FeatureScope $scope): self
    {
        return new self(sprintf(
            '§8.22.10: feature flag "%s" declares no %s scope, so an override there would never be '
            .'consulted. Add the scope to config/features.php if it should be settable per %s.',
            $feature->value,
            $scope->value,
            $scope->value,
        ));
    }

    /** An installation-scope override written to a row, where it belongs in the environment. */
    public static function installation(Feature $feature): self
    {
        return new self(sprintf(
            '§8.22.10: installation scope for "%s" lives in the environment, not in a row. Set its '
            .'variable in `.env` — storing it here as well would give one value two homes and no '
            .'rule about which wins.',
            $feature->value,
        ));
    }
}
