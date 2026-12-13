<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Source;

/**
 * A repository URL that has passed both halves of §8.3.4: its shape, and where
 * its host actually points.
 *
 * The addresses its host resolved to travel with it as the inspection's
 * evidence; nothing connects to them. Each connection resolves again under
 * its own guard: the probe through `HardenedEgressClient`'s resolve-then-pin,
 * the fetch stage through §8.5.9's egress allowlist.
 */
final readonly class InspectedRepositoryUrl
{
    /** @param  list<string>  $addresses */
    public function __construct(
        public RepositoryUrl $url,
        public string $pinnedAddress,
        public array $addresses,
        public Provider $provider,
    ) {}
}
