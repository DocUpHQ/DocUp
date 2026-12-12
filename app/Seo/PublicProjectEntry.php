<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Seo;

/**
 * One row of §8.2.7's visibility-filtered project index.
 *
 * 🛑 Three fields, and the omissions are the point. No organisation name, no
 * identifier, no counts, no dates, no visibility — nothing a reader of the
 * page could use to infer that anything else exists. §8.2.7 requires a private
 * project's absence to be "indistinguishable from non-existence", and the
 * cheapest way to honour that is for the row to have nowhere to put the
 * information in the first place.
 *
 * The URL is the project's **canonical** location (§8.11.9), not a URL built
 * from the serving host, because the index is published to crawlers and a
 * serving alias published as the original is exactly what §8.11.6's
 * `robots.txt` rules exist to prevent.
 */
final readonly class PublicProjectEntry
{
    /**
     * @param  string  $name  the project's name
     * @param  string|null  $description  its description; null when it has none
     * @param  string  $url  where it is read
     */
    public function __construct(
        public string $name,
        public ?string $description,
        public string $url,
    ) {}
}
