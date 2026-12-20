<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Search;

use App\Artifacts\Exceptions\IngestRejected;
use App\Artifacts\OpenApi\MemoryBudget;
use App\Artifacts\OpenApi\OpenApiIngest;
use App\Artifacts\OpenApi\OperationIndex;

/**
 * §8.23.9's search documents for a build's API references.
 *
 * > "Ingest MUST emit one search document per operation — method and path,
 * > `operationId`, summary, description, tags, parameter and body-property
 * > names — and one per tag description. Each is keyed to the build and the
 * > page's path, with the operation's address as its anchor (§8.16.5), and
 * > extracted from the bundled document, because a rendered reference holds
 * > no text until a script runs."
 *
 * Read from the bundle the build stored, `html/openapi/<name>/openapi.json`,
 * so a re-index needs nothing but the artifact. The anchor is §8.23.8's
 * address, so a hit lands on the operation whichever renderer draws it.
 *
 * 🛑 Under the OpenAPI memory budget, as ingest is: a bundle at the size
 * cap decodes to fifteen times its size. One that will not fit is skipped
 * and counted, never a worker killed mid-index.
 */
final readonly class OpenApiSections
{
    /** A bundle's manifest path, with the reference's name. */
    private const string BUNDLE = '#^html/openapi/([a-z0-9][a-z0-9-]{0,62})/openapi\.json$#';

    /** @param  MemoryBudget  $budget  the memory reading a bundle may use, as ingest's is bounded */
    public function __construct(private MemoryBudget $budget = new MemoryBudget) {}

    /** With the memory an operator configured. */
    public static function fromConfig(): self
    {
        return new self(MemoryBudget::fromConfig());
    }

    /**
     * Each reference's page path, build-relative: the HTML route leaves these
     * pages to this reader, since their HTML holds only a title.
     *
     * @return list<string>
     */
    public function pages(BuildFiles $files): array
    {
        $pages = [];

        foreach ($files->paths() as $path) {
            if (preg_match(self::BUNDLE, $path, $match) === 1) {
                $pages[] = 'openapi/'.$match[1].'/index.html';
            }
        }

        return $pages;
    }

    /**
     * The sections of every reference in the build.
     *
     * @return array{0: list<Section>, 1: int} the sections, and how many
     *                                         references could not be read
     */
    public function read(BuildFiles $files, SearchRanking $ranking): array
    {
        $sections = [];
        $skipped = 0;

        foreach ($files->paths() as $path) {
            if (preg_match(self::BUNDLE, $path, $match) !== 1) {
                continue;
            }

            $page = 'openapi/'.$match[1].'/index.html';

            if ($ranking->ignores($page)) {
                continue;
            }

            $read = $this->budget->within(fn (): ?array => $this->reference($files, $path, $match[1], $page, $ranking));

            if ($read === null) {
                $skipped++;

                continue;
            }

            $sections = [...$sections, ...$read];
        }

        return [$sections, $skipped];
    }

    /** @return list<Section>|null */
    private function reference(BuildFiles $files, string $path, string $name, string $page, SearchRanking $ranking): ?array
    {
        try {
            $this->budget->admit($path, (int) $files->bytes($path), yaml: false);
        } catch (IngestRejected) {
            return null;
        }

        $bytes = $files->raw($path);
        $document = $bytes === null ? null : json_decode($bytes, false, 1100);
        unset($bytes);

        if (! $document instanceof \stdClass) {
            return null;
        }

        $title = OpenApiIngest::title($document, $name);
        $index = OperationIndex::of($document);
        $rank = $ranking->rankFor($page);
        $sections = [];
        $position = 0;

        foreach ($index->operations as $operation) {
            $heading = strtoupper($operation['method']).' '.$operation['path'];
            $tag = $operation['tags'][0] ?? null;

            $sections[] = new Section(
                path: $page,
                anchor: $operation['address'],
                title: $operation['summary'] !== '' ? $operation['summary'] : $heading,
                headingPath: $tag === null ? $title : $title.Section::HEADING_SEPARATOR.$tag,
                pageTitle: $title,
                content: implode(' ', array_filter([
                    $heading,
                    $operation['operation_id'],
                    $operation['summary'],
                    $operation['description'],
                    implode(' ', $operation['tags']),
                    implode(' ', $operation['parameters']),
                    implode(' ', $operation['properties']),
                ], static fn (?string $part): bool => $part !== null && $part !== '')),
                rank: $rank,
                position: $position++,
            );
        }

        foreach ($index->tags as $tag) {
            if ($tag['description'] === '') {
                continue;
            }

            $sections[] = new Section(
                path: $page,
                anchor: $tag['address'],
                title: $tag['name'],
                headingPath: $title,
                pageTitle: $title,
                content: $tag['description'],
                rank: $rank,
                position: $position++,
            );
        }

        return $sections;
    }
}
