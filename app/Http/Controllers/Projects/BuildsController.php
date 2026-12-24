<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Projects;

use App\Auth\Capability;
use App\Builds\BuildAccess;
use App\Builds\BuildConfig;
use App\Builds\BuildProgress;
use App\Builds\FailureCatalogue;
use App\Builds\Log\BuildLog;
use App\Builds\Log\BuildLogArchive;
use App\Builds\Log\LogLine;
use App\Builds\Log\LogPage;
use App\Http\Controllers\Api\BuildLogController;
use App\Http\Controllers\Projects\Concerns\ResolvesProjectSubjects;
use App\Models\Build;
use App\Models\BuildRequest;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Projects\ProjectNavigation;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * A project's builds and each build's log, in the dashboard (§8.5.21,
 * §8.5.23, §17 P48 D2; RM-319).
 *
 * The project page showed the last ten builds and nothing led further: a
 * failed build's reason and its log were the API's alone. This is the whole
 * list, a page a build, and the log read through the classes the API's log
 * route reads through, so the two show the same lines.
 *
 * Reading only. `project.view`, which is what the API asks for a build and
 * its log ({@see BuildAccess}).
 */
final class BuildsController
{
    use ResolvesProjectSubjects;

    /** How many builds a page of the list holds. */
    public const int PER_PAGE = 25;

    /** How many refused requests the first page shows, and from how many days back. */
    public const int REFUSED_SHOWN = 10;

    public const int REFUSED_DAYS = 30;

    /** @param  BuildLogArchive  $archive  where a finished build's log is kept (§8.5.21) */
    public function __construct(private readonly BuildLogArchive $archive) {}

    /** The project's builds, newest first. */
    public function index(Request $request, string $organisationSlug, Project $project): Response
    {
        $actor = $this->authorised($request, $project, Capability::ProjectView);

        $page = Build::query()
            ->join('project_versions', 'project_versions.id', '=', 'builds.project_version_id')
            ->where('project_versions.project_id', $project->id)
            ->orderByDesc('builds.created_at')
            ->orderByDesc('builds.id')
            ->simplePaginate(self::PER_PAGE, ['builds.*', 'project_versions.slug as version_slug']);

        $rows = [];
        /** @var list<Build> $builds */
        $builds = array_values($page->items());
        $progresses = $builds === [] ? [] : BuildProgress::ofEach($builds);

        foreach ($builds as $i => $build) {
            $rows[] = $this->row($build, $organisationSlug, $project, $progresses[$i]);
        }

        return Inertia::render('Projects/Builds', [
            'nav' => ProjectNavigation::for($actor, $organisationSlug, $project, 'builds'),
            'project' => ['uuid' => $project->uuid, 'slug' => $project->slug, 'name' => $project->name],
            'builds' => $rows,
            'refused' => $page->currentPage() === 1 ? $this->refused($project) : [],
            'pages' => [
                'current' => $page->currentPage(),
                'previous' => $page->previousPageUrl(),
                'next' => $page->nextPageUrl(),
            ],
            // §9.5.2: the page's copy comes from the message file (RM-71).
            // The state names are the overview's: one name for a state.
            't' => [...(array) __('dashboard.builds'), 'states' => __('dashboard.overview.states')],
        ]);
    }

    /**
     * Recent requests refused before they made a build, with the reason.
     *
     * 🛑 A deleted branch or a repository with no credential is found while
     * the build is planned, before a build row exists, so there was no build,
     * no log and no e-mail. The reason was kept only on the request, which no
     * page showed (RM-791, B13-20).
     *
     * @return list<array{id: string, version: string, trigger: string, at: string|null, identifier: string, message: string}>
     */
    private function refused(Project $project): array
    {
        $requests = BuildRequest::query()
            ->join('project_versions', 'project_versions.id', '=', 'build_requests.project_version_id')
            ->where('project_versions.project_id', $project->id)
            ->whereIn('build_requests.state', ['failed', 'rejected'])
            ->whereNull('build_requests.build_id')
            ->where('build_requests.created_at', '>=', now()->subDays(self::REFUSED_DAYS))
            ->orderByDesc('build_requests.created_at')
            ->orderByDesc('build_requests.id')
            ->limit(self::REFUSED_SHOWN)
            ->get(['build_requests.*', 'project_versions.slug as version_slug']);

        $rows = [];

        foreach ($requests as $request) {
            $identifier = (string) $request->outcome_identifier;
            $version = $request->getAttribute('version_slug');

            $rows[] = [
                'id' => bin2hex($request->id),
                'version' => is_string($version) ? $version : '',
                'trigger' => $request->trigger,
                'at' => $request->created_at?->toJSON(),
                'identifier' => $identifier,
                'message' => FailureCatalogue::message($identifier),
            ];
        }

        return $rows;
    }

    /** One build: its state, why it failed if it did, and its log. */
    public function show(Request $request, string $organisationSlug, Project $project, string $build): Response
    {
        $actor = $this->authorised($request, $project, Capability::ProjectView);
        $model = $this->buildOf($project, $build);

        $from = max(1, (int) $request->query('from', '1'));
        $log = $this->log($model, $from);

        $versionSlug = ProjectVersion::query()->whereKey($model->project_version_id)->value('slug');
        $model->setAttribute('version_slug', is_string($versionSlug) ? $versionSlug : '');

        return Inertia::render('Projects/Build', [
            'nav' => ProjectNavigation::for($actor, $organisationSlug, $project, 'builds'),
            'project' => ['uuid' => $project->uuid, 'slug' => $project->slug, 'name' => $project->name],
            'build' => [
                ...$this->row($model, $organisationSlug, $project, BuildProgress::of($model)),
                'kind' => (string) $model->getAttribute('kind'),
                'commit' => $model->commit_sha,
                'exit_code' => $model->exit_code,
                'files' => (int) $model->file_count,
                'bytes' => (int) $model->total_bytes,
                'cancel_requested_at' => $model->cancel_requested_at?->toJSON(),
                'failure' => $model->failure_identifier === null ? null : [
                    'identifier' => $model->failure_identifier,
                    'message' => FailureCatalogue::message($model->failure_identifier),
                ],
            ],
            'log' => [
                'from' => $from,
                'lines' => array_map(
                    static fn (LogLine $line): array => $line->jsonSerialize(),
                    $log->lines,
                ),
                'next' => $log->more ? $log->next : null,
                'omitted' => $log->omitted,
                'capped' => (bool) $model->log_capped,
                // A build still running has more to come: the page offers to
                // read again, and does not present a partial log as the whole.
                'complete' => $model->isTerminal(),
            ],
            'builds_href' => route('organisations.projects.builds.index', ['organisation' => $organisationSlug, 'project' => $project->slug], false),
            't' => [...(array) __('dashboard.builds'), 'states' => __('dashboard.overview.states')],
        ]);
    }

    /**
     * One build as the list and the build page both show it.
     *
     * @return array{id: string, href: string, version: string, state: string, queued_at: string|null, started_at: string|null, finished_at: string|null, queue_position: int|null, running: int, estimated_wait_seconds: int|null}
     */
    private function row(Build $build, string $organisationSlug, Project $project, BuildProgress $progress): array
    {
        // §8.5.23's queue position comes in $progress, the object the API serialises.
        $versionSlug = $build->getAttribute('version_slug');
        $id = bin2hex($build->id);

        return [
            'id' => $id,
            'href' => route('organisations.projects.builds.show', ['organisation' => $organisationSlug, 'project' => $project->slug, 'build' => $id], false),
            'version' => is_string($versionSlug) ? $versionSlug : '',
            'state' => (string) $build->state,
            'queued_at' => $build->queued_at?->toJSON(),
            'started_at' => $build->started_at?->toJSON(),
            'finished_at' => $build->finished_at?->toJSON(),
            'queue_position' => $progress->position,
            'running' => $progress->running,
            'estimated_wait_seconds' => $progress->estimatedWaitSeconds,
        ];
    }

    /**
     * A page of the log: the live file while the build runs, the archive
     * after, exactly as {@see BuildLogController}
     * chooses.
     */
    private function log(Build $build, int $from): LogPage
    {
        $limit = BuildConfig::positiveInt('log_page_lines', 2000);
        $live = BuildLog::open(bin2hex($build->id));

        return $live->exists() ? $live->read($from, $limit) : $this->archive->read($build, $from, $limit);
    }
}
