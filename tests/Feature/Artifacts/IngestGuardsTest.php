<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Artifacts;

use App\Artifacts\ArchiveEntry;
use App\Artifacts\EntryType;
use App\Artifacts\Exceptions\IngestRejected;
use App\Artifacts\RejectionCode;
use Tests\Support\IngestsArchives;
use Tests\TestCase;

/**
 * The ingestor's guards that do not trust the reader, exercised through a
 * stand-in reader because a real one refuses first.
 *
 * 🛑 Each of these repeats a check a reader also makes, on purpose: the
 * ingestor is the one gate between an upload and the store (§8.8.2), and a
 * reader added later — or one that streams instead of buffering — must not
 * be able to open it by counting differently. A real archive cannot show
 * that the second check works, because it never gets past the first.
 */
final class IngestGuardsTest extends TestCase
{
    use IngestsArchives;

    protected function setUp(): void
    {
        parent::setUp();

        $this->bootIngest();
    }

    protected function tearDown(): void
    {
        $this->removeFixtures();

        parent::tearDown();
    }

    public function test_more_files_than_the_cap_are_refused_whatever_the_reader_counted(): void
    {
        $ingestor = $this->ingestor($this->caps->with(files: 2));

        // A directory is not a file: two files beside one are within a cap of two.
        $paths = self::step($ingestor, 'validate', [
            new ArchiveEntry(0, 'html/', EntryType::Directory, 0, 0),
            self::file(1, 'html/index.html'),
            self::file(2, 'html/a.txt'),
        ], self::reader(archiveBytes: 1024));

        $this->assertIsArray($paths);
        $this->assertSame(['html/index.html', 'html/a.txt'], array_keys($paths));

        try {
            self::step($ingestor, 'validate', [
                self::file(0, 'html/index.html'),
                self::file(1, 'html/a.txt'),
                self::file(2, 'html/b.txt'),
            ], self::reader(archiveBytes: 1024));
            $this->fail('Three files were accepted under a cap of two.');
        } catch (IngestRejected $rejection) {
            $this->assertSame(RejectionCode::FileCountExceeded, $rejection->rejection);
            $this->assertSame('more than 2 files', $rejection->detail);
        }
    }

    public function test_an_entry_at_the_ratio_cap_is_accepted_and_one_past_it_is_refused(): void
    {
        $ingestor = $this->ingestor($this->caps->with(compressionRatio: 100.0));

        // 1,000 bytes from 10 is exactly 100:1. The archive is given as large
        // as its contents, so the whole-archive ratio is 1:1 and not in play.
        $this->assertIsArray(self::step($ingestor, 'validate', [self::file(0, 'html/index.html', 1000, 10)], self::reader(archiveBytes: 1000)));

        try {
            self::step($ingestor, 'validate', [self::file(0, 'html/index.html', 1001, 10)], self::reader(archiveBytes: 1001));
            $this->fail('An entry past the ratio cap was accepted.');
        } catch (IngestRejected $rejection) {
            $this->assertSame(RejectionCode::CompressionRatioExceeded, $rejection->rejection);
            $this->assertSame('html/index.html', $rejection->entry);
            $this->assertSame('100.1:1, cap is 100.0:1', $rejection->detail);
        }
    }

    public function test_the_archive_ratio_holds_at_the_cap_and_is_measured_only_against_a_known_size(): void
    {
        $ingestor = $this->ingestor($this->caps->with(compressionRatio: 100.0));

        // An archive whose size the reader cannot give has no ratio, and
        // nothing to divide by.
        self::step($ingestor, 'assertArchiveRatio', 1000, self::reader(archiveBytes: 0));

        // Exactly at the cap.
        self::step($ingestor, 'assertArchiveRatio', 1000, self::reader(archiveBytes: 10));

        // A one-byte archive is a known size like any other.
        foreach ([[1, 101, '101.0'], [10, 1001, '100.1']] as [$archiveBytes, $declared, $ratio]) {
            try {
                self::step($ingestor, 'assertArchiveRatio', $declared, self::reader(archiveBytes: $archiveBytes));
                $this->fail("{$declared} bytes from {$archiveBytes} were accepted under a cap of 100:1.");
            } catch (IngestRejected $rejection) {
                $this->assertSame(RejectionCode::CompressionRatioExceeded, $rejection->rejection);
                $this->assertNull($rejection->entry);
                $this->assertSame("archive expands {$ratio}:1, cap is 100.0:1", $rejection->detail);
            }
        }
    }

    public function test_a_stream_that_outruns_its_cap_is_stopped_within_one_chunk(): void
    {
        $ingestor = $this->ingestor($this->caps->with(fileBytes: 262_144));

        // A header that claims 100 bytes over a stream of a mebibyte: the
        // reader would hand over whatever the stream holds.
        $entry = self::file(0, 'html/big.bin', 100, 100);

        try {
            self::step($ingestor, 'drain', self::reader(stream: self::memory(str_repeat('x', 1_048_576))), $entry);
            $this->fail('A stream past the per-file cap was read to its end.');
        } catch (IngestRejected $rejection) {
            // Two 256 KiB chunks of the four: refused at the first one past the
            // cap, not after reading the stream to its end.
            $this->assertSame(RejectionCode::FileSizeExceeded, $rejection->rejection);
            $this->assertSame('html/big.bin', $rejection->entry);
            $this->assertSame('524288 actual bytes, cap is 262144', $rejection->detail);
        }
    }

    public function test_a_stream_shorter_than_its_header_is_refused_with_both_sizes(): void
    {
        try {
            self::step($this->ingestor(), 'drain', self::reader(stream: self::memory('abc')), self::file(0, 'html/liar.html', 10, 10));
            $this->fail('A stream shorter than its header was accepted.');
        } catch (IngestRejected $rejection) {
            $this->assertSame(RejectionCode::UnreadableArchive, $rejection->rejection);
            $this->assertSame('html/liar.html', $rejection->entry);
            $this->assertSame('header declares 10 bytes, stream yielded 3', $rejection->detail);
        }
    }

    public function test_a_drained_stream_reports_the_digest_and_size_of_what_was_read(): void
    {
        $this->assertSame(
            [hash('sha256', 'hello'), 5],
            self::step($this->ingestor(), 'drain', self::reader(stream: self::memory('hello')), self::file(0, 'html/a.txt', 5, 5)),
        );
    }

    public function test_every_stream_is_closed_whatever_the_read_does(): void
    {
        $ingestor = $this->ingestor();
        $entry = self::file(0, 'html/a.txt');

        $stream = self::memory('x');
        $this->assertSame('x', self::step($ingestor, 'reading', self::reader(stream: $stream), $entry, self::contents(...)));
        $this->assertFalse(is_resource($stream), 'A stream read to its end was left open.');

        $stream = self::memory('x');

        try {
            self::step($ingestor, 'reading', self::reader(stream: $stream), $entry, self::refuse(...));
            $this->fail('A refusal inside the read did not reach the caller.');
        } catch (IngestRejected $rejection) {
            $this->assertSame(RejectionCode::UnreadableArchive, $rejection->rejection);
        }

        $this->assertFalse(is_resource($stream), 'A stream whose read was refused was left open.');

        // A read that closes the stream itself is not an error.
        $stream = self::memory('x');
        $this->assertTrue(self::step($ingestor, 'reading', self::reader(stream: $stream), $entry, fclose(...)));
        $this->assertFalse(is_resource($stream));
    }

    private static function file(int $index, string $name, int $declared = 1, int $compressed = 1): ArchiveEntry
    {
        return new ArchiveEntry($index, $name, EntryType::File, $declared, $compressed);
    }

    /** @param  resource  $stream */
    private static function contents($stream): string
    {
        return (string) stream_get_contents($stream);
    }

    /** @param  resource  $stream */
    private static function refuse($stream): never
    {
        throw IngestRejected::because(RejectionCode::UnreadableArchive, 'html/a.txt', 'refused mid-read');
    }
}
