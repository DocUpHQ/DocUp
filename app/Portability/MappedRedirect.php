<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Portability;

use App\Redirects\RedirectKind;

/**
 * One Read the Docs redirect, expressed in §8.11.2's vocabulary.
 *
 * A value object rather than a direct call to `Redirects::create()`, because
 * one Read the Docs redirect can become **two** DocUp rules (§8.21.2's URL
 * compatibility: a non-wildcard Read the Docs redirect matches with and
 * without a trailing slash, and DocUp's `exact` is matched byte for byte), and
 * because `docup:import:rtd --dry-run` has to be able to print what it would
 * write without writing it.
 */
final readonly class MappedRedirect
{
    /**
     * @param  RedirectKind  $kind  the §8.11.2 rule type
     * @param  string  $from  the path the rule matches, in DocUp's grammar
     * @param  string  $to  where it sends the reader
     * @param  int  $status  the HTTP status it answers with
     * @param  bool  $forced  whether it runs in §8.11.1's first pass, before a page
     *                        that exists is served
     * @param  string|null  $description  the source rule's description
     * @param  string|null  $note  why this rule is not a byte-for-byte reproduction
     *                             of the source rule, where it is not. Carried into
     *                             the import report rather than logged, because the
     *                             operator reading the report is the person who can
     *                             say whether the difference matters for their
     *                             project.
     */
    public function __construct(
        public RedirectKind $kind,
        public string $from,
        public string $to,
        public int $status,
        public bool $forced,
        public ?string $description = null,
        public ?string $note = null,
    ) {}
}
