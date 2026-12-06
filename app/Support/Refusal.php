<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Support;

/**
 * A refusal that carries a **stable identifier** a caller may branch on
 * (§8.19.1).
 *
 * 🛑 The interface arrives in Phase 33 and the identifiers do not: every
 * service that refuses something has had an `identifier()` method since the
 * phase that built it — `source.protocol_rejected`, `domain.confusable`,
 * `composition.path_collision`, `version.slug_reserved` and twenty more. What
 * was missing is the *type*. Eight unrelated `\RuntimeException` subclasses
 * with the same method and no common ancestor can only be mapped by a list of
 * `catch` branches, and a list of catch branches is a list somebody forgets to
 * extend — so the first API endpoint to call a service built in a later phase
 * would answer 500 for a refusal the service stated perfectly well.
 *
 * 🛑 Which is why `ApiController` catches **this** and the architecture test
 * asserts the implication in the other direction: a throwable in `app/` with an
 * `identifier(): string` method and no `Refusal` on it fails CI. The rule is
 * mechanical rather than curated, because the curated version is the list.
 *
 * The identifier is part of the public API contract: §8.19.1 requires an
 * OpenAPI document that validates against live responses, and §9.4's corpus
 * states expectations as "a status code or a stable error identifier". Renaming
 * one is a breaking change to a published interface, not a tidy-up.
 */
interface Refusal extends \Throwable
{
    /**
     * The stable, namespaced identifier for this refusal.
     *
     * Dotted, `area.reason`, and never a sentence: it is matched by scripts and
     * named in the abuse corpus. The human-readable half is the exception
     * message, which may be reworded freely.
     */
    public function identifier(): string;
}
