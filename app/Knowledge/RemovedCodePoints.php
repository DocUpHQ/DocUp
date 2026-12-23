<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Knowledge;

/**
 * What {@see InvisibleCodePoints} removed from one section (§8.24.9).
 *
 * Two counts, because only some removals are suspicious. A zero-width space is
 * how Thai marks a word break and how Material's search plugin segments
 * Chinese, so it is removed without comment. A tag character, a bidirectional
 * control or a run of variation selectors has no use in documentation prose
 * and is how text is hidden from the person reviewing a page, so those are
 * counted again as `flagged`, and a page with any is shown to its project's
 * administrators.
 *
 * Mutable on purpose: one tally is threaded through a section's text nodes as
 * the extractor walks them, and an immutable value would be rebuilt per node.
 */
final class RemovedCodePoints
{
    /** Every code point removed, flagged or not. */
    public int $removed = 0;

    /** The code points that raise §8.24.9's flag: tags, bidirectional controls, variation-selector runs. */
    public int $flagged = 0;

    /** Add another tally's counts to this one. */
    public function add(self $other): void
    {
        $this->removed += $other->removed;
        $this->flagged += $other->flagged;
    }

    /** Whether the section lost anything that raises the flag. */
    public function isFlagged(): bool
    {
        return $this->flagged > 0;
    }
}
