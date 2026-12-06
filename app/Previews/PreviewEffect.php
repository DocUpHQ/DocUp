<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Previews;

/**
 * What {@see PreviewVersions} did, for a caller that must not guess.
 *
 * 🛑 Three cases rather than a boolean, because the three have different
 * consequences at the provider: an opened preview posts a comment, a
 * re-pointed one edits the comment it already posted, and a closed one says
 * the preview is gone. A caller given "true" would have to re-derive which
 * happened, and would re-derive it from the state the operation just changed.
 */
enum PreviewEffect: string
{
    case Opened = 'opened';
    case RePointed = 'repointed';
    case Closed = 'closed';
}
