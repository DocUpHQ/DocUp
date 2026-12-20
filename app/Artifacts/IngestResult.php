<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Artifacts;

use App\Artifacts\OpenApi\BundledReference;

/**
 * What one successful ingest produced.
 *
 * Returned rather than written to `build_outputs` by the ingestor itself,
 * because §8.8.4 makes publication a compare-and-swap that may **lose** — a
 * build whose ingest succeeded can still terminate as `success_unpublished`. An
 * ingestor that wrote the rows would have decided the outcome of a race it is
 * not party to.
 *
 * Every field maps onto a `builds` or `build_outputs` column (§10.3), which is
 * the point: the caller persists this, and nothing has to be recomputed from
 * the stored bytes to do it.
 */
final class IngestResult
{
    /**
     * @param  string  $buildId  raw 16 bytes
     * @param  string  $archiveFormat  what the upload actually was, for provenance
     * @param  string  $manifestKey  key of the stored `manifest.json`
     * @param  list<ArtifactOutput>  $outputs  one per format directory present
     * @param  string  $contentSha256  digest of the canonical manifest bytes
     * @param  InjectionCoverage  $coverage  §8.15.3's per-build record, which the
     *                                       caller persists and may have to warn about
     * @param  CrossReferences  $references  §8.7.16's outgoing `/_/x/…` set,
     *                                       collected during the same pass that injects
     */
    public function __construct(
        public readonly string $buildId,
        public readonly string $archiveFormat,
        public readonly string $manifestKey,
        public readonly FileManifest $manifest,
        public readonly array $outputs,
        public readonly int $fileCount,
        public readonly int $totalBytes,
        public readonly string $contentSha256,
        public readonly InjectionCoverage $coverage,
        public readonly CrossReferences $references = new CrossReferences,
        /**
         * §8.11.5: whether `html/404.html` references anything by a
         * root-absolute path. Null when there is no such page, or when it was
         * too large to read; the serving path reads null as true.
         */
        public readonly ?bool $notFoundRootAbsolute = null,
        /**
         * §8.23.1's references, bundled, in name order. Empty when the
         * artifact carries no OpenAPI document.
         *
         * @var list<BundledReference>
         */
        public readonly array $apiReferences = [],
        /**
         * Whether `html/index.html` is DocUp's own list of references
         * (§8.23.3) rather than the artifact's. A re-ingest leaves it out
         * and lets ingest write it again.
         */
        public readonly bool $openApiIndexGenerated = false,
    ) {}

    /**
     * The formats this build published, sorted.
     *
     * @return list<string>
     */
    public function formats(): array
    {
        $formats = array_map(static fn (ArtifactOutput $output): string => $output->format, $this->outputs);
        sort($formats, SORT_STRING);

        return $formats;
    }

    /** The output in this format, or null when the build produced none. */
    public function output(string $format): ?ArtifactOutput
    {
        foreach ($this->outputs as $output) {
            if ($output->format === $format) {
                return $output;
            }
        }

        return null;
    }
}
