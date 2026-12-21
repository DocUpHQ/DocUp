<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Projects;

use App\Audit\ActorType;
use App\Audit\Audit;
use App\Models\Project;
use App\Seo\AiCrawlers;
use App\Seo\GeneratedArtifacts;
use Illuminate\Support\Facades\DB;

/**
 * §8.24.17's per-project AI crawler policy: the one reader and writer, behind
 * the dashboard, API v3 and the CLI alike (§8.19.1's parity).
 *
 * A write is audited, and regenerates the project's generated files at once,
 * so `robots.txt` and `tdmrep.json` say what the administrator just chose.
 * The `tdm-reservation` header follows on the next request, because the
 * routing snapshot carries the choice and is read per request. A public page
 * a shared cache already holds carries the old header until it expires, as
 * every header change does (no purge, §9.3).
 */
final readonly class AiCrawlerSettings
{
    /**
     * The project's choices, what each comes to, and the list they apply to.
     *
     * @return array{kinds: list<array{kind: string, choice: string, effective: string, installation: string, agents: list<string>}>, reviewed: string}
     */
    public function describe(Project $project): array
    {
        $list = AiCrawlers::list();
        $kinds = [];

        foreach (AiCrawlers::KINDS as $kind => $column) {
            $choice = $this->choiceOf($project, $column);

            $kinds[] = [
                'kind' => $kind,
                'choice' => $choice,
                'effective' => AiCrawlers::effective($kind, $choice),
                'installation' => AiCrawlers::installationDefault($kind),
                'agents' => array_values(array_map(
                    static fn (array $agent): string => $agent['token'],
                    array_filter($list['agents'], static fn (array $agent): bool => $agent['category'] === $kind),
                )),
            ];
        }

        return ['kinds' => $kinds, 'reviewed' => $list['reviewed']];
    }

    /**
     * The project's three choices, keyed by kind.
     *
     * @return array<string, string>
     */
    public function choices(Project $project): array
    {
        $choices = [];

        foreach (AiCrawlers::KINDS as $kind => $column) {
            $choices[$kind] = $this->choiceOf($project, $column);
        }

        return $choices;
    }

    /**
     * Change any of the three choices, audited, and regenerate the files that
     * carry them.
     *
     * @param  array<string, string>  $choices  kind => `inherit`, `allow` or `refuse`; kinds left out are unchanged
     * @param  string|null  $actorId  raw 16 bytes, or null when the system did it
     *
     * @throws \InvalidArgumentException for an unknown kind or choice
     */
    public function set(Project $project, array $choices, ?string $actorId): void
    {
        $update = [];

        foreach ($choices as $kind => $choice) {
            if (! isset(AiCrawlers::KINDS[$kind]) || ! in_array($choice, AiCrawlers::CHOICES, true)) {
                throw new \InvalidArgumentException('Unknown AI crawler kind or choice.');
            }

            $update[AiCrawlers::KINDS[$kind]] = $choice;
        }

        if ($update === []) {
            return;
        }

        $before = $this->choices($project);

        DB::transaction(function () use ($project, $update, $before, $choices, $actorId): void {
            DB::table('projects')->where('id', $project->id)->update($update);

            Audit::record(
                action: 'project.ai_crawler_policy_updated',
                actorType: $actorId === null ? ActorType::System : ActorType::User,
                organisationId: $project->organisation_id,
                actorId: $actorId,
                subjectType: 'project',
                subjectId: $project->id,
                payload: ['before' => array_intersect_key($before, $choices), 'after' => $choices],
            );
        });

        $project->forceFill($update);

        /*
         * Not a failure of the write if it fails: the choice is stored and
         * audited, and the next publish or indexing pass writes the files
         * again. Reported, so an operator sees it.
         */
        try {
            app(GeneratedArtifacts::class)->regenerate($project);
        } catch (\Throwable $failure) {
            report($failure);
        }
    }

    /** One column's value, `inherit` when it holds anything unexpected. */
    private function choiceOf(Project $project, string $column): string
    {
        $value = $project->getAttribute($column);

        return is_string($value) && in_array($value, AiCrawlers::CHOICES, true) ? $value : 'inherit';
    }
}
