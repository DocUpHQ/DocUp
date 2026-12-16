<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Source\Hosting;

/** One page of §8.3.7's list, and how to ask for the next. */
final readonly class RepositoryPage
{
    /**
     * @param  list<ListedRepository>  $repositories
     * @param  string|null  $next  the cursor of the next page, or null on the last
     * @param  int  $refused  entries left out because they could not be trusted
     */
    private function __construct(
        public array $repositories,
        public ?string $next,
        public int $refused,
    ) {}

    /**
     * A page from a provider's entries, each already read or refused.
     *
     * @param  list<ListedRepository|null>  $entries
     */
    public static function of(array $entries, ?string $next): self
    {
        $read = array_values(array_filter($entries));

        return new self($read, $next, count($entries) - count($read));
    }
}
