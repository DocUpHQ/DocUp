<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Serving;

use App\Models\ApiReference;
use App\Models\Build;
use App\Support\Uuid;
use Illuminate\Support\Facades\Cache;

/**
 * Which served files are §8.23.3's API reference pages, and which reference
 * each draws.
 *
 * The serving path asks so that a reference page gets §8.23.5's own
 * Content-Security-Policy, and the `/_/addons` payload asks so that the
 * loader learns its renderer. Both answers come from the build's
 * `api_references` rows, which are written once at ingest and immutable with
 * the build, so they are cached for ever and the hot path (§9.2) reads them
 * from the cache rather than the database.
 */
final class ApiReferencePages
{
    /** A reference page, relative to the build's `html/`. */
    private const string PAGE = '#^openapi/([a-z0-9][a-z0-9-]{0,62})/(?:index\.html)?$#';

    /**
     * A build's references: its component, their names, and whether its root
     * page is DocUp's own (§8.23.3).
     *
     * @param  string  $buildIdText  canonical UUID text
     * @return array{component_id: string|null, names: list<string>, index_generated: bool}
     */
    public function forBuild(string $buildIdText): array
    {
        /** @var array{component_id: string|null, names: list<string>, index_generated: bool} */
        return Cache::rememberForever('openapi:references:'.$buildIdText, static function () use ($buildIdText): array {
            $buildId = Uuid::tryToBytes($buildIdText) ?? str_repeat("\xff", 16);
            $names = array_values(array_filter(
                ApiReference::withoutGlobalScopes()->where('build_id', $buildId)->orderBy('name')->pluck('name')->all(),
                is_string(...),
            ));

            if ($names === []) {
                return ['component_id' => null, 'names' => [], 'index_generated' => false];
            }

            $build = Build::withoutGlobalScopes()->whereKey($buildId)->first(['component_id', 'openapi_index_generated']);

            return [
                'component_id' => is_string($build?->component_id) ? $build->component_id : null,
                'names' => $names,
                'index_generated' => $build?->openapi_index_generated === true,
            ];
        });
    }

    /**
     * The reference a served file draws, or null when it is not a reference
     * page: `openapi/<name>/index.html`, or the root page DocUp wrote for a
     * build whose only content is one reference.
     *
     * @param  string  $within  the file's path below the build's `html/`
     */
    public function referenceAt(string $buildIdText, string $within): ?string
    {
        $references = $this->forBuild($buildIdText);

        if (preg_match(self::PAGE, $within, $match) === 1) {
            return in_array($match[1], $references['names'], true) ? $match[1] : null;
        }

        if (($within === 'index.html' || $within === '') && $references['index_generated'] && count($references['names']) === 1) {
            return $references['names'][0];
        }

        return null;
    }
}
