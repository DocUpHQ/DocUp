<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Source\Hosting;

/** A webhook the provider says a repository has (§8.3.6). */
final readonly class InstalledHook
{
    /**
     * @param  string  $id  the provider's own identifier for it
     * @param  string  $url  where it delivers, compared and never requested
     */
    public function __construct(
        public string $id,
        public string $url,
    ) {}
}
