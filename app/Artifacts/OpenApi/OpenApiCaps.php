<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Artifacts\OpenApi;

/**
 * 🛑 §8.23.2's hard caps on the OpenAPI documents of one artifact.
 *
 * > "at most 16 MiB per file, 64 MiB and 200 files under `openapi/`, nesting
 * > depth 128, one YAML document per file, and no YAML anchors or aliases."
 *
 * Applied to the bytes before any parser runs, as §8.4.9's are to
 * configuration. **An operator may lower them and never raise them**: the
 * defaults are what the ingest's memory was measured against, so a raised
 * cap would be an untested one. {@see self::fromConfig()} takes the smaller
 * of the configured value and the default for that reason.
 */
final readonly class OpenApiCaps
{
    public const int FILE_BYTES = 16 * 1024 * 1024;

    public const int TOTAL_BYTES = 64 * 1024 * 1024;

    public const int FILES = 200;

    public const int DEPTH = 128;

    /**
     * @param  int  $fileBytes  the most bytes one file under `openapi/` may hold
     * @param  int  $totalBytes  the most bytes every file under `openapi/` may hold together
     * @param  int  $files  the most files `openapi/` may hold, at any depth
     * @param  int  $depth  the deepest one document may nest
     */
    public function __construct(
        public int $fileBytes = self::FILE_BYTES,
        public int $totalBytes = self::TOTAL_BYTES,
        public int $files = self::FILES,
        public int $depth = self::DEPTH,
    ) {}

    /** Read from `config/artifacts.php`, each clamped to its default. */
    public static function fromConfig(): self
    {
        return new self(
            fileBytes: self::lowered('file_bytes', self::FILE_BYTES),
            totalBytes: self::lowered('total_bytes', self::TOTAL_BYTES),
            files: self::lowered('files', self::FILES),
            depth: self::lowered('depth', self::DEPTH),
        );
    }

    /** The configured value when it is lower than the default, and at least 1. */
    private static function lowered(string $key, int $default): int
    {
        $configured = config('artifacts.openapi.'.$key);

        if (! is_numeric($configured)) {
            return $default;
        }

        return max(1, min((int) $configured, $default));
    }
}
