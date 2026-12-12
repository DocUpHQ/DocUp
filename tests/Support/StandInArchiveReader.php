<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Support;

use App\Artifacts\ArchiveEntry;
use App\Artifacts\ArchiveReader;

/**
 * A reader that reports what it is told to: an archive size, entries, and one
 * stream for whichever entry is asked for.
 *
 * For the ingestor's own guards, which a real archive cannot reach because a
 * real reader refuses first. See {@see IngestsArchives}.
 */
final class StandInArchiveReader implements ArchiveReader
{
    /**
     * @param  list<ArchiveEntry>  $entries
     * @param  resource|null  $stream
     */
    public function __construct(
        private readonly int $archiveBytes = 0,
        private readonly array $entries = [],
        private $stream = null,
    ) {}

    public function entries(): array
    {
        return $this->entries;
    }

    public function stream(ArchiveEntry $entry)
    {
        if (! is_resource($this->stream)) {
            throw new \LogicException('This reader was given no stream.');
        }

        return $this->stream;
    }

    public function archiveBytes(): int
    {
        return $this->archiveBytes;
    }

    public function format(): string
    {
        return 'stand-in';
    }

    public function close(): void {}
}
