<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Features\Exceptions;

use App\Features\Feature;

/**
 * A flag whose decision another component owns.
 *
 * 🛑 The registry declares capabilities that are already gated elsewhere so
 * that the list is complete, and refuses to answer for them so the list does
 * not become a second answer. Analytics is the case that matters:
 * §8.17's consent hook and `AnalyticsGate`'s two-level check are the privacy
 * decision, and a registry that also answered "is analytics on" would be
 * consistent with them on the day it was written.
 */
final class FeatureDelegated extends \LogicException
{
    /**
     * The flag is decided elsewhere.
     *
     * @param  string  $owner  what decides it, to name in the message
     */
    public static function to(Feature $feature, string $owner): self
    {
        return new self(sprintf(
            '§8.22.10: feature flag "%s" is declared but delegated to %s, which owns the decision. '
            .'Ask it, not the registry: a second answer to the same question is how two sources of '
            .'truth begin.',
            $feature->value,
            $owner,
        ));
    }
}
