<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Features;

/**
 * §8.22.10's registered flags.
 *
 * 🛑 The enum is the registry's key set, and `config/features.php` is its
 * declaration. Two halves of one thing: the enum makes a flag name a type, so
 * a caller cannot ask for `'telemetery'` and get a silent `false`, and the
 * config file holds the defaults, scopes and the security declaration that
 * `FeatureRegistryTest` and `doctor` check.
 *
 * A flag nothing reads does not belong here — see the config file's preamble
 * for what this phase learned about registries of promises.
 */
enum Feature: string
{
    case Telemetry = 'telemetry';
    case AdvisoryCheck = 'advisory_check';
    case Analytics = 'analytics';

    /** The audit action stem; `.enabled`, `.disabled` or `.cleared` is appended. */
    public function auditAction(): string
    {
        return 'feature_flag.'.$this->value;
    }
}
