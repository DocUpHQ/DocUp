<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Knowledge;

use App\Search\SearchBuildIndex;
use App\Support\Uuid;
use Illuminate\Support\Facades\DB;

/**
 * Pages' knowledge Markdown, read from `knowledge_sections` (§8.24.6).
 *
 * 🛑 This reads the database and never the artifact store: knowledge text is
 * what ingest put in the table, with invisible code points already removed
 * (§8.24.9), and a reader that fell back to the build's bytes would serve text
 * that never went through that cleaning.
 *
 * The generation is the build's live one (§8.16.7): a build re-extracted for
 * one project while another still points at the previous generation has the
 * same text in both, and the newest is the one search answers from.
 *
 * It decides nothing about access. Every caller has already authorised each
 * page through `EffectiveAccess` for the reader it is answering.
 */
final readonly class KnowledgePages
{
    /** @param  SearchBuildIndex  $builds  which generation of each build is live */
    public function __construct(private SearchBuildIndex $builds = new SearchBuildIndex) {}

    /**
     * One page, or null when the build holds no knowledge for it: the page
     * produced no section, was ignored by `search.ignore`, or the build has
     * not been extracted at an extractor that writes knowledge.
     *
     * @param  string  $buildIdText  canonical UUID text
     * @param  string  $path  relative to the build's `html/` root, as
     *                        `knowledge_sections.path` is
     */
    public function page(string $buildIdText, string $path): ?KnowledgePage
    {
        $generation = $this->builds->liveGenerationFor($buildIdText);

        if ($generation === null) {
            return null;
        }

        $rows = DB::table('knowledge_sections')
            ->where('build_id', Uuid::tryToBytes($buildIdText) ?? str_repeat("\xff", 16))
            ->where('build_generation', $generation)
            ->whereRaw('path_hash = UNHEX(SHA1(?))', [$path])
            ->where('path', $path)
            ->orderBy('position')
            ->get(['markdown', 'extractor_version']);

        if ($rows->isEmpty()) {
            return null;
        }

        $sections = [];
        $version = 0;

        foreach ($rows as $row) {
            if (is_string($row->markdown) && $row->markdown !== '') {
                $sections[] = $row->markdown;
            }

            $version = max($version, (int) $row->extractor_version);
        }

        return new KnowledgePage(implode("\n\n", $sections), $generation, $version);
    }

    /**
     * Whether a page has knowledge in its build's live generation: the
     * question the page's `rel="alternate"` link asks on every HTML response,
     * so one indexed query and nothing else.
     *
     * @param  string  $buildIdText  canonical UUID text
     * @param  string  $path  relative to the build's `html/` root
     */
    public function has(string $buildIdText, string $path): bool
    {
        return DB::table('knowledge_sections as k')
            ->join('search_build_index as b', static function ($join): void {
                $join->on('b.build_id', '=', 'k.build_id')
                    ->on('b.generation', '=', 'k.build_generation')
                    ->where('b.state', '=', 'live');
            })
            ->where('k.build_id', Uuid::tryToBytes($buildIdText) ?? str_repeat("\xff", 16))
            ->whereRaw('k.path_hash = UNHEX(SHA1(?))', [$path])
            ->exists();
    }

    /**
     * Several pages of one build at once, for `llms-full.txt`: one query per
     * build rather than one per page.
     *
     * @param  list<string>  $paths  relative to the build's `html/` root
     * @return array<string, string> path → Markdown, for the pages that have any
     */
    public function pages(string $buildIdText, array $paths): array
    {
        $generation = $this->builds->liveGenerationFor($buildIdText);

        if ($generation === null || $paths === []) {
            return [];
        }

        $bodies = [];

        foreach (array_chunk(array_values(array_unique($paths)), 500) as $chunk) {
            $rows = DB::table('knowledge_sections')
                ->where('build_id', Uuid::tryToBytes($buildIdText) ?? str_repeat("\xff", 16))
                ->where('build_generation', $generation)
                ->whereIn('path', $chunk)
                ->orderBy('path')
                ->orderBy('position')
                ->get(['path', 'markdown']);

            foreach ($rows as $row) {
                $path = (string) $row->path;
                $markdown = (string) $row->markdown;

                if ($markdown !== '') {
                    $bodies[$path] = isset($bodies[$path]) ? $bodies[$path]."\n\n".$markdown : $markdown;
                }
            }
        }

        return $bodies;
    }

    /**
     * One section of a page, by its anchor: what `fetch` returns for a
     * search hit's id (§8.24.5). Null when the build holds no such section.
     *
     * @param  string  $path  relative to the build's `html/` root
     */
    public function section(string $buildIdText, string $path, string $anchor): ?string
    {
        $generation = $this->builds->liveGenerationFor($buildIdText);

        if ($generation === null) {
            return null;
        }

        $markdown = DB::table('knowledge_sections')
            ->where('build_id', Uuid::tryToBytes($buildIdText) ?? str_repeat("\xff", 16))
            ->where('build_generation', $generation)
            ->whereRaw('path_hash = UNHEX(SHA1(?))', [$path])
            ->where('path', $path)
            ->where('anchor', $anchor)
            ->value('markdown');

        return is_string($markdown) ? $markdown : null;
    }

    /**
     * Every page a build holds knowledge for, in path order, with its title:
     * the resources and the outline an agent may list (§8.24.5), before each
     * is decided.
     *
     * @return array<string, string> path relative to the build's `html/` root → title
     */
    public function titles(string $buildIdText): array
    {
        $generation = $this->builds->liveGenerationFor($buildIdText);

        if ($generation === null) {
            return [];
        }

        $titles = [];

        foreach (DB::table('knowledge_sections')
            ->where('build_id', Uuid::tryToBytes($buildIdText) ?? str_repeat("\xff", 16))
            ->where('build_generation', $generation)
            ->groupBy('path')
            ->orderBy('path')
            ->selectRaw('path, MAX(page_title) AS title')
            ->get() as $row) {
            $titles[(string) $row->path] = (string) $row->title;
        }

        return $titles;
    }
}
