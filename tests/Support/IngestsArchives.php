<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Support;

use App\Artifacts\ArchiveEntry;
use App\Artifacts\ArchiveReader;
use App\Artifacts\ArtifactIngestor;
use App\Artifacts\ChromeInjector;
use App\Artifacts\Exceptions\IngestRejected;
use App\Artifacts\IngestCaps;
use App\Artifacts\LocalArtifactStore;
use App\Support\Uuid;
use Illuminate\Support\Facades\Storage;

/**
 * What a test of the artifact ingestor needs: a fixture directory, a fake
 * store, the configured caps, and two ways in.
 *
 * Whole, through an archive on disk, is the default and the one that proves
 * a rule holds. In part, through {@see self::step()} and a stand-in
 * {@see self::reader()}, is for the guards no real archive can reach because
 * a real reader refuses first — the ingestor keeps them so that it does not
 * depend on every reader, present and future, counting the same way.
 */
trait IngestsArchives
{
    protected string $fixtures;

    protected IngestCaps $caps;

    protected ChromeInjector $chrome;

    protected string $buildId;

    protected function bootIngest(): void
    {
        Storage::fake('artifacts');

        $this->fixtures = sys_get_temp_dir().'/docup-ingest-'.getmypid();

        if (! is_dir($this->fixtures)) {
            mkdir($this->fixtures, 0o755, true);
        }

        $this->caps = IngestCaps::fromConfig();
        $this->chrome = ChromeInjector::fromConfig();
        $this->buildId = Uuid::v7();
    }

    protected function removeFixtures(): void
    {
        if (! is_dir($this->fixtures)) {
            return;
        }

        foreach ((array) glob($this->fixtures.'/*') as $file) {
            if (is_string($file)) {
                @unlink($file);
            }
        }

        @rmdir($this->fixtures);
    }

    protected function ingestor(?IngestCaps $caps = null, ?ChromeInjector $chrome = null): ArtifactIngestor
    {
        return new ArtifactIngestor(new LocalArtifactStore('artifacts'), $caps ?? $this->caps, $chrome ?? $this->chrome);
    }

    /**
     * A tar of `$files`, written in the order given.
     *
     * @param  array<int|string, string>  $files  path => bytes; a name of digits is an int key in PHP
     */
    protected function tar(string $name, array $files): string
    {
        $writer = new ArchiveWriter;

        foreach ($files as $path => $bytes) {
            $writer->add((string) $path, $bytes);
        }

        return $writer->toTar($this->fixtures.'/'.$name.'.tar');
    }

    /** The refusal an ingest of `$archive` ends in. Fails the test if it is accepted. */
    protected function refusal(ArtifactIngestor $ingestor, string $archive): IngestRejected
    {
        try {
            $ingestor->ingest(Uuid::v7(), $archive);
        } catch (IngestRejected $rejection) {
            return $rejection;
        }

        $this->fail("The archive [{$archive}] was accepted.");
    }

    /** The bytes stored for one path of a build. */
    protected function stored(string $buildId, string $path): string
    {
        return (string) Storage::disk('artifacts')->get('builds/'.Uuid::toText($buildId).'/'.$path);
    }

    /** Call one of the ingestor's private steps with the arguments given. */
    protected static function step(ArtifactIngestor $ingestor, string $method, mixed ...$arguments): mixed
    {
        return (new \ReflectionMethod($ingestor, $method))->invoke($ingestor, ...$arguments);
    }

    /**
     * A reader that reports what it is told to.
     *
     * @param  list<ArchiveEntry>  $entries
     * @param  resource|null  $stream
     */
    protected static function reader(int $archiveBytes = 0, array $entries = [], $stream = null): ArchiveReader
    {
        return new StandInArchiveReader($archiveBytes, $entries, $stream);
    }

    /**
     * `$bytes` as an in-memory stream, rewound.
     *
     * @return resource
     */
    protected static function memory(string $bytes)
    {
        $stream = fopen('php://memory', 'w+b');

        if ($stream === false) {
            throw new \RuntimeException('No memory stream.');
        }

        fwrite($stream, $bytes);
        rewind($stream);

        return $stream;
    }
}
