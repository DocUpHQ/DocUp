<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Builds;

use App\Support\Refusal;

/**
 * A build a person asked for that cannot start (RM-408): building is off, or
 * the version has nothing to build from. The identifier is
 * {@see ManualBuilds::DISABLED} or {@see ManualBuilds::NO_SOURCE}.
 */
final class ManualBuildRefused extends \RuntimeException implements Refusal
{
    /** @param  string  $identifier  {@see ManualBuilds::DISABLED} or {@see ManualBuilds::NO_SOURCE} */
    public function __construct(private readonly string $identifier)
    {
        parent::__construct($identifier);
    }

    /** The stable identifier, for an API response or a dashboard message. */
    public function identifier(): string
    {
        return $this->identifier;
    }
}
