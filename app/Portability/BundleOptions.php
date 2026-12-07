<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Portability;

/**
 * What an operator asked `docup:import` to do.
 *
 * 🛑 Same inversion as {@see ImportOptions}: `dryRun` defaults to **true** and
 * the command's flag is `--commit`. Reading a bundle is the moment somebody
 * finds out whether it is the bundle they thought it was.
 */
final readonly class BundleOptions
{
    /**
     * @param  bool  $dryRun  read, report, write nothing
     * @param  bool  $preserveIds  🛑 §8.21.3's non-default policy: write the
     *                             bundle's own UUIDs, and refuse the whole
     *                             import if any of them is already taken
     * @param  string|null  $actorId  raw 16 bytes, for the audit trail
     */
    public function __construct(
        public bool $dryRun = true,
        public bool $preserveIds = false,
        public ?string $actorId = null,
    ) {}
}
