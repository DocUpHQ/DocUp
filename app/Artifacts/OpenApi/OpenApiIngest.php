<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Artifacts\OpenApi;

use App\Artifacts\ArtifactIngestor;
use App\Artifacts\Exceptions\IngestRejected;
use App\Artifacts\RejectionCode;

/**
 * 🛑 §8.23.1–§8.23.2: the OpenAPI documents of an artifact, checked, parsed,
 * versioned and bundled.
 *
 * Not a second ingest path. {@see ArtifactIngestor} is still the one gate
 * (§8.8.2) and calls this twice: {@see self::assertTree()} from its first
 * pass, on names and declared sizes, before it reads a byte; and
 * {@see self::ingest()} from its second, on the bytes, before it writes one.
 * Both refuse by throwing, so a refused document leaves nothing in the store.
 */
final readonly class OpenApiIngest
{
    /** §8.23.1's grammar for `<name>`, which becomes a URL segment and a setting's key. */
    public const string NAME = '/^[a-z0-9][a-z0-9-]{0,62}$/';

    /** The output directory, as the first segment of a manifest path. */
    public const string DIRECTORY = 'openapi/';

    /**
     * §8.23.3's reserved directory: DocUp writes the reference pages and the
     * bundles here, so a generator may not.
     */
    public const string RESERVED = 'html/openapi/';

    /** Every flag {@see json_encode()} is given, for a stable and inert bundle. */
    private const int JSON_FLAGS = JSON_UNESCAPED_SLASHES
        | JSON_UNESCAPED_UNICODE
        | JSON_PRESERVE_ZERO_FRACTION
        | JSON_HEX_TAG
        | JSON_HEX_AMP
        | JSON_THROW_ON_ERROR;

    /**
     * @param  OpenApiCaps  $caps  §8.23.2's caps on the bytes
     * @param  AdvisoryValidator  $validator  §8.23.2's advisory schema check
     * @param  MemoryBudget  $budget  the memory the parse may use
     */
    public function __construct(
        private OpenApiCaps $caps = new OpenApiCaps,
        private AdvisoryValidator $validator = new AdvisoryValidator,
        private MemoryBudget $budget = new MemoryBudget,
    ) {}

    /** With the caps and the memory an operator configured. */
    public static function fromConfig(): self
    {
        return new self(OpenApiCaps::fromConfig(), budget: MemoryBudget::fromConfig());
    }

    /**
     * Pass one: §8.23.1's names and §8.23.2's caps, from the archive's
     * declared sizes, before anything is read.
     *
     * @param  array<string, int>  $declared  manifest path => declared size, for every file in the tree
     * @return bool whether the tree holds a reference, which makes
     *              `html/index.html` optional (§8.4.5 as amended)
     *
     * @throws IngestRejected
     */
    public function assertTree(array $declared): bool
    {
        $files = 0;
        $total = 0;
        $names = [];

        foreach ($declared as $path => $bytes) {
            // 🛑 §8.23.3: html/openapi/ is DocUp's to write.
            if (str_starts_with($path, self::RESERVED)) {
                throw IngestRejected::because(RejectionCode::OpenApiReservedPath, $path);
            }

            if (! str_starts_with($path, self::DIRECTORY)) {
                continue;
            }

            if (++$files > $this->caps->files) {
                throw IngestRejected::because(
                    RejectionCode::OpenApiTooManyFiles,
                    detail: 'more than '.$this->caps->files.' files under openapi/',
                );
            }

            if ($bytes > $this->caps->fileBytes) {
                throw IngestRejected::because(
                    RejectionCode::OpenApiFileTooLarge,
                    $path,
                    $bytes.' declared bytes, cap is '.$this->caps->fileBytes,
                );
            }

            $total += $bytes;

            if ($total > $this->caps->totalBytes) {
                throw IngestRejected::because(
                    RejectionCode::OpenApiTotalTooLarge,
                    detail: $total.' declared bytes under openapi/, cap is '.$this->caps->totalBytes,
                );
            }

            $relative = substr($path, strlen(self::DIRECTORY));

            // Files in subdirectories are only $ref targets (§8.23.1).
            if (str_contains($relative, '/')) {
                continue;
            }

            if (preg_match('/^(.+)\.(json|yaml|yml)$/', $relative, $match) !== 1 || preg_match(self::NAME, $match[1]) !== 1) {
                throw IngestRejected::because(
                    RejectionCode::OpenApiInvalidName,
                    $path,
                    'expected <name>.json, <name>.yaml or <name>.yml, with <name> matching '.self::NAME,
                );
            }

            if (isset($names[$match[1]])) {
                throw IngestRejected::because(
                    RejectionCode::OpenApiDuplicateName,
                    $path,
                    'openapi/'.$names[$match[1]].' has the same name',
                );
            }

            $names[$match[1]] = $relative;
        }

        return $names !== [];
    }

    /**
     * Pass two: parse, version and bundle every reference, writing nothing.
     *
     * @param  array<string, string>  $files  path relative to `openapi/` => bytes
     * @return list<BundledReference> by name
     *
     * @throws IngestRejected
     */
    public function ingest(array $files): array
    {
        if ($files === []) {
            return [];
        }

        return $this->budget->within(function () use ($files): array {
            $references = [];

            /*
             * Fresh sources for each reference. The root document is bundled
             * in place (see Bundler::members()), so a tree one reference
             * rewrote must not be read by the next; and each reference's
             * trees are garbage once it is bundled, so the memory budget is
             * one reference's, not the whole directory's.
             */
            foreach ((new OpenApiSources($files))->references() as $name => $path) {
                // `(string)`: `openapi/2024.yaml` is a valid name, and its key is an integer (RM-790, B10-11).
                $references[] = $this->reference(new OpenApiSources($files, $this->caps, $this->budget), (string) $name, (string) $path);
            }

            return $references;
        });
    }

    /** @throws IngestRejected */
    private function reference(OpenApiSources $sources, string $name, string $path): BundledReference
    {
        $entry = self::DIRECTORY.$path;
        $document = $sources->tree($path);

        if (! $document instanceof \stdClass) {
            throw IngestRejected::because(RejectionCode::OpenApiUnparseable, $entry, 'the document root is not an object');
        }

        [$version, $major] = self::version($document, $entry);

        $bundled = Bundler::bundle($sources, $path, $document, $major);

        // A Swagger 2.0 document's `swagger: 2.0`, unquoted in YAML, is the
        // number 2; the renderers want the string the specification names.
        if ($major === 2) {
            $bundled->swagger = '2.0';
        }

        try {
            $bytes = json_encode($bundled, self::JSON_FLAGS, Bundler::MAX_DEPTH + 8);
        } catch (\JsonException $exception) {
            throw IngestRejected::because(
                $exception->getCode() === JSON_ERROR_DEPTH ? RejectionCode::OpenApiBundleTooLarge : RejectionCode::OpenApiUnparseable,
                $entry,
                'the bundle could not be written as JSON: '.$exception->getMessage(),
            );
        }

        $index = OperationIndex::of($bundled);
        $title = self::title($bundled, $name);

        return new BundledReference(
            name: $name,
            source: $entry,
            version: $version,
            title: $title,
            operations: count($index->operations),
            bundle: $bytes,
            findings: $this->validator->findings($bytes, $version),
            nav: $index->nav($name, $title),
            servers: self::servers($bundled),
        );
    }

    /**
     * §8.23.1: "Swagger 2.0 and OpenAPI 3.0, 3.1 and 3.2 MUST be accepted, read
     * from the document's `swagger` or `openapi` field; any other value is
     * refused."
     *
     * @return array{0: string, 1: int} the version as written, and its major
     *
     * @throws IngestRejected
     */
    private static function version(\stdClass $document, string $entry): array
    {
        $openapi = $document->openapi ?? null;

        // At most 32 bytes, the column's width (RM-547): longer, the build row was refused after its files were stored.
        if (is_string($openapi) && strlen($openapi) <= 32 && preg_match('/^3\.[0-2]\.\d+(-[0-9A-Za-z.-]+)?$/', $openapi) === 1) {
            return [$openapi, 3];
        }

        $swagger = $document->swagger ?? null;

        // 2.0 unquoted in YAML parses as a number; it is still 2.0.
        if ($openapi === null && ($swagger === '2.0' || $swagger === 2.0)) {
            return ['2.0', 2];
        }

        $found = $openapi ?? $swagger;

        throw IngestRejected::because(
            RejectionCode::OpenApiUnsupportedVersion,
            $entry,
            is_scalar($found) ? 'version '.json_encode($found) : 'no swagger or openapi field',
        );
    }

    /**
     * The https origins a document's `servers` (3.x) or `host` (2.0) name,
     * at most ten, for the dashboard to suggest (§8.23.7).
     *
     * @return list<string>
     */
    private static function servers(\stdClass $document): array
    {
        $urls = [];

        foreach (is_array($document->servers ?? null) ? $document->servers : [] as $server) {
            if ($server instanceof \stdClass && is_string($server->url ?? null)) {
                $urls[] = $server->url;
            }
        }

        if (is_string($document->host ?? null)) {
            $urls[] = 'https://'.$document->host;
        }

        $origins = [];

        foreach ($urls as $url) {
            $parts = parse_url($url);

            if (is_array($parts) && ($parts['scheme'] ?? null) === 'https' && is_string($parts['host'] ?? null)) {
                $origins['https://'.strtolower($parts['host']).(isset($parts['port']) ? ':'.$parts['port'] : '')] = true;
            }
        }

        return array_slice(array_keys($origins), 0, 10);
    }

    /**
     * `info.title` on one line and at most 200 characters, or the reference's
     * name. Public because search reads the same title from the stored bundle.
     */
    public static function title(\stdClass $document, string $name): string
    {
        $info = $document->info ?? null;
        $title = $info instanceof \stdClass ? ($info->title ?? null) : null;

        if (! is_string($title)) {
            return $name;
        }

        $title = trim((string) preg_replace('/\s+/u', ' ', $title));

        return $title === '' ? $name : mb_substr($title, 0, 200);
    }
}
