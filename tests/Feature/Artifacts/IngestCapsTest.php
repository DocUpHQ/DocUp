<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Artifacts;

use App\Artifacts\ArchiveEntry;
use App\Artifacts\ArchiveReaderFactory;
use App\Artifacts\RejectionCode;
use App\Support\Uuid;
use Tests\Support\HostileArchives;
use Tests\Support\IngestsArchives;
use Tests\TestCase;

/**
 * §8.8.2's caps and name rules, each at its boundary and each named in its
 * refusal.
 *
 * 🛑 A cap is tested at the limit and one past it, never only far beyond:
 * `>` written as `>=` refuses an obvious bomb just as well and is still
 * wrong. And each refusal's detail is asserted, because the same code comes
 * from more than one check — a declared size and a stored size are both
 * `total_size_exceeded` — and only the detail says which check refused.
 */
final class IngestCapsTest extends TestCase
{
    use IngestsArchives;

    /** A page the chrome is injected into. */
    private const PAGE = "<!doctype html><html><head><title>ok</title></head><body>ok</body></html>\n";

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

    public function test_a_file_at_the_per_file_cap_is_accepted_and_one_byte_over_is_refused_by_its_declared_size(): void
    {
        $ingestor = $this->ingestor($this->caps->with(fileBytes: 1024));

        $at = $this->tar('at', ['html/index.html' => self::PAGE, 'html/at.bin' => str_repeat('x', 1024)]);
        $file = $ingestor->ingest($this->buildId, $at)->manifest->get('html/at.bin');

        $this->assertNotNull($file);
        $this->assertSame(1024, $file['bytes']);

        $rejection = $this->refusal(
            $ingestor,
            $this->tar('over', ['html/index.html' => self::PAGE, 'html/over.bin' => str_repeat('x', 1025)]),
        );

        // Declared, not actual: pass one refuses it before a byte is read.
        $this->assertSame(RejectionCode::FileSizeExceeded, $rejection->rejection);
        $this->assertSame('html/over.bin', $rejection->entry);
        $this->assertSame('1025 declared bytes, cap is 1024', $rejection->detail);
    }

    public function test_a_tree_at_the_total_cap_is_accepted_and_one_byte_over_is_refused_by_its_declared_sizes(): void
    {
        // Nothing injected, so what is stored is what was declared and the
        // declared total is the only one in play.
        config(['artifacts.chrome.max_html_bytes' => 0]);

        $archive = $this->tar('total', ['html/index.html' => self::PAGE, 'html/a.txt' => str_repeat('x', 1000)]);
        $total = strlen(self::PAGE) + 1000;

        $accepted = $this->ingestor($this->caps->with(totalBytes: $total))->ingest($this->buildId, $archive);
        $this->assertSame($total, $accepted->totalBytes);

        $rejection = $this->refusal($this->ingestor($this->caps->with(totalBytes: $total - 1)), $archive);

        $this->assertSame(RejectionCode::TotalSizeExceeded, $rejection->rejection);
        $this->assertSame($total.' declared bytes exceeds '.($total - 1), $rejection->detail);
    }

    public function test_a_tree_that_injection_carries_past_the_total_cap_is_refused_by_its_stored_size(): void
    {
        $archive = $this->tar('stored', ['html/index.html' => self::PAGE]);
        $declared = strlen(self::PAGE);
        $stored = strlen($this->chrome->inject(self::PAGE, Uuid::toText($this->buildId))->bytes);

        $this->assertGreaterThan($declared, $stored, 'The page must be one the chrome is injected into.');

        // Within the cap once injected: accepted, and the total counts what was stored.
        $accepted = $this->ingestor($this->caps->with(totalBytes: $stored))->ingest($this->buildId, $archive);
        $this->assertSame($stored, $accepted->totalBytes);

        // Within it as declared but not as stored: pass one lets it through,
        // and the stored total is what refuses it.
        $rejection = $this->refusal($this->ingestor($this->caps->with(totalBytes: $declared)), $archive);

        $this->assertSame(RejectionCode::TotalSizeExceeded, $rejection->rejection);
        $this->assertSame("{$stored} stored bytes exceeds {$declared}", $rejection->detail);
    }

    public function test_a_path_at_the_length_cap_is_accepted_and_one_byte_over_is_refused(): void
    {
        $at = self::pathOf(900);
        $over = self::pathOf(901);

        $accepted = $this->ingestor()->ingest($this->buildId, $this->tar('long', ['html/index.html' => self::PAGE, $at => 'x']));
        $this->assertNotNull($accepted->manifest->get($at));

        $rejection = $this->refusal($this->ingestor(), $this->tar('longer', ['html/index.html' => self::PAGE, $over => 'x']));

        $this->assertSame(RejectionCode::FilenameTooLong, $rejection->rejection);
        $this->assertSame($over, $rejection->entry);
        $this->assertSame('901 bytes, cap is 900', $rejection->detail);
    }

    public function test_a_segment_at_the_length_cap_is_accepted_and_one_byte_over_is_refused(): void
    {
        $at = 'html/'.str_repeat('s', 255);
        $over = 'html/'.str_repeat('s', 256);

        $accepted = $this->ingestor()->ingest($this->buildId, $this->tar('segment', ['html/index.html' => self::PAGE, $at => 'x']));
        $this->assertNotNull($accepted->manifest->get($at));

        $rejection = $this->refusal($this->ingestor(), $this->tar('segment-over', ['html/index.html' => self::PAGE, $over => 'x']));

        $this->assertSame(RejectionCode::FilenameTooLong, $rejection->rejection);
        $this->assertSame('segment of 256 bytes', $rejection->detail);
    }

    public function test_an_empty_segment_is_refused_as_an_escape(): void
    {
        // `html//guide.html` names a file with no directory between the
        // slashes; a store joining paths would quietly make it something else.
        $rejection = $this->refusal($this->ingestor(), $this->tar('empty-segment', [
            'html/index.html' => self::PAGE,
            'html//guide.html' => self::PAGE,
        ]));

        $this->assertSame(RejectionCode::PathEscapesRoot, $rejection->rejection);
        $this->assertSame('html//guide.html', $rejection->entry);
    }

    public function test_a_reserved_name_is_refused_in_any_case(): void
    {
        // Apache matches `.htaccess` case-insensitively on a case-insensitive
        // filesystem, so the rule has to as well.
        $rejection = $this->refusal($this->ingestor(), $this->tar('reserved', [
            'html/index.html' => self::PAGE,
            'html/.HTAccess' => "Options +Indexes\n",
        ]));

        $this->assertSame(RejectionCode::ReservedFilename, $rejection->rejection);
        $this->assertSame('html/.HTAccess', $rejection->entry);
    }

    public function test_a_drive_letter_is_refused_as_an_absolute_path(): void
    {
        $rejection = $this->refusal($this->ingestor(), $this->tar('drive', [
            'html/index.html' => self::PAGE,
            'C:/Windows/evil.html' => self::PAGE,
        ]));

        $this->assertSame(RejectionCode::AbsolutePath, $rejection->rejection);
        $this->assertSame('C:/Windows/evil.html', $rejection->entry);
    }

    public function test_an_entry_with_no_name_is_refused(): void
    {
        $rejection = $this->refusal($this->ingestor(), $this->tar('nameless', [
            'html/index.html' => self::PAGE,
            '' => 'x',
        ]));

        $this->assertSame(RejectionCode::UnreadableArchive, $rejection->rejection);
        $this->assertSame('entry with an empty name', $rejection->detail);
    }

    public function test_an_archive_declaring_far_more_than_it_holds_is_refused_by_its_ratio(): void
    {
        $archive = HostileArchives::build('sparse_member', $this->fixtures);

        $reader = ArchiveReaderFactory::open($archive, $this->caps);
        $declared = array_sum(array_map(static fn (ArchiveEntry $entry): int => $entry->declaredSize, $reader->entries()));
        $reader->close();

        $rejection = $this->refusal($this->ingestor(), $archive);

        $this->assertSame(RejectionCode::CompressionRatioExceeded, $rejection->rejection);
        $this->assertSame(
            sprintf('archive expands %.1f:1, cap is %.1f:1', $declared / (int) filesize($archive), $this->caps->compressionRatio),
            $rejection->detail,
        );
    }

    /** A path of exactly `$bytes` bytes below `html/`, no segment of it longer than 255. */
    private static function pathOf(int $bytes): string
    {
        $path = 'html/'.str_repeat('a', 255).'/'.str_repeat('b', 255).'/'.str_repeat('c', 255).'/';

        return $path.str_repeat('d', $bytes - strlen($path));
    }
}
