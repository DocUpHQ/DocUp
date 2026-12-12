<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Features\Exceptions;

use App\Features\Feature;

/**
 * A flag declaration §8.22.10 forbids.
 *
 * 🛑 Thrown rather than logged, and thrown at RESOLUTION rather than only in a
 * test, because the invariant is "no security control sits behind a flag that
 * defaults open" and the failure mode is a one-character edit to
 * `config/features.php`. A warning would be read once by whoever deployed it;
 * the control would be off either way.
 *
 * `FeatureRegistryTest` catches it in CI, which is where it should be caught.
 * This is what happens if it reaches production anyway.
 */
final class FeatureRegistryInvalid extends \RuntimeException
{
    /** A security control whose default is its open value. */
    public static function defaultsOpen(Feature $feature): self
    {
        return new self(sprintf(
            '§8.22.10: feature flag "%s" is declared a security control and its default is its OPEN '
            .'value, so the control is absent until somebody turns it on. Either set `default` to '
            .'the safe value, or declare `security => false` if it governs no control.',
            $feature->value,
        ));
    }

    /**
     * A flag missing a declaration the registry requires.
     *
     * @param  string  $key  the key config/features.php does not declare
     */
    public static function undeclared(Feature $feature, string $key): self
    {
        return new self(sprintf(
            '§8.22.10: feature flag "%s" declares no `%s` in config/features.php. The registry is '
            .'configuration-driven, so an absent declaration is not a default — it is a flag '
            .'nobody can audit.',
            $feature->value,
            $key,
        ));
    }
}
