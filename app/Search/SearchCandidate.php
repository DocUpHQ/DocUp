<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Search;

/**
 * One engine hit under one mount context, before the reader has been asked
 * about its path.
 *
 * {@see AuthorisedScope} decides which **builds** a reader may search; it
 * cannot decide which **pages** of them, because a path rule (§8.12.6) names
 * pages. This is the unit that second question is asked about: the hit, the
 * fact it is shown under, and the version-relative path its result URL will
 * name.
 *
 * 🛑 `$remainder` is the same string the result's href is built from, so the
 * path {@see SearchScopes::readable()} decides and the path the reader is
 * handed cannot drift apart (§8.12.9, C-02).
 */
final readonly class SearchCandidate
{
    /**
     * @param  string  $remainder  version-relative, a file name and not
     *                             percent-encoded, no leading slash, in §8.9.7's
     *                             directory form — the remainder serving will
     *                             resolve when the reader follows the result
     */
    public function __construct(
        public DocumentHit $hit,
        public ScopeFact $fact,
        public string $remainder,
    ) {}
}
