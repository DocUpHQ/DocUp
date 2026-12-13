<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Previews;

use App\Builds\BuildPipeline;
use App\Builds\Jobs\RunBuild;
use App\Metrics\SwallowedErrors;
use App\Metrics\SwallowSite;
use App\Models\BuildRequest;
use App\Models\ComponentMount;
use App\Models\ComponentSource;
use App\Models\ProjectVersion;
use App\Models\Repository;
use App\Models\VersionPreview;
use App\Previews\Announce\AnnouncementState;

/**
 * §8.20.5's second half: the status check moves off `pending`.
 *
 * 🛑 **Without this the feature posts a signal and never updates it.**
 * {@see PreviewFanout} announces at *delivery* — the moment the webhook
 * arrives — and at that moment the build has only been enqueued, so the
 * honest state is `pending`. Nothing then told the provider the build had
 * finished, so `docup/preview` sat at `pending` until the contributor pushed
 * again. On a repository where the check is required that is a pull request
 * that can never merge; on one where it is not, it is a reviewer being shown
 * "pending" beside documentation that has been ready for an hour. §8.20.5
 * asks for a status check so a reviewer can trust it, and a signal that only
 * ever says "working" is worse than no signal, because it looks like
 * information.
 *
 * Hooked at {@see RunBuild} rather than inside
 * {@see BuildPipeline}, for two reasons that point the same way:
 *
 * - the pipeline must not know what a preview is. It knows §8.5.10's trust
 *   level, which is a property of a *build request*, and that is the whole
 *   extent of it — `app/Builds` importing `app/Previews` would make every
 *   future build-path change a §8.20 change too.
 * - the job is where a request becomes terminal. Every path through
 *   `run()` settles the request, so one call after it returns covers
 *   success, failure, reuse and refusal alike. Announcing from inside the
 *   pipeline would mean finding every `settle()` call site and would still
 *   miss the ones a later phase adds.
 *
 * 🛑 Like {@see PreviewAnnouncer::announce()}, this cannot fail a build. It
 * is called after the pipeline has already settled the request, so there is
 * nothing left to fail — but the lookups here are its own code and a
 * `QueryException` from one of them would surface in the worker as a failed
 * job for a build that succeeded. Hence the `\Throwable`.
 */
final readonly class PreviewProgress
{
    /**
     * @param  PreviewAnnouncer  $announcer  the pull request's status check and comment (§8.20.5)
     */
    public function __construct(private PreviewAnnouncer $announcer) {}

    /**
     * Re-announce the preview this build request belongs to, if any.
     *
     * Silent and harmless for every ordinary build, which is almost all of
     * them: the first check is the version's kind.
     *
     * @param  BuildRequest  $request  already settled by the pipeline
     */
    public function announce(BuildRequest $request): void
    {
        try {
            $this->post($request);
        } catch (\Throwable $failure) {
            /*
             * Not raised, and deliberately not audited here:
             * {@see PreviewAnnouncer} audits every announcement outcome it
             * reaches, so the only failures swallowed here are the lookups
             * above it — and a worker that failed a successful build
             * because a preview comment could not be addressed is the exact
             * outcome §8.20.5 forbids. Reported, though, so a lookup that
             * keeps failing is counted and logged rather than invisible (Q-18).
             */
            SwallowedErrors::report(SwallowSite::PreviewProgress, $failure);
        }
    }

    private function post(BuildRequest $request): void
    {
        $version = $request->version;

        if (! $version instanceof ProjectVersion || $version->kind !== 'preview') {
            return;
        }

        /*
         * 🛑 `superseded` and `skipped` announce nothing, and that is the
         * one piece of state logic here worth a comment.
         *
         * Both mean another build is responsible for this version: a newer
         * push arrived, or §8.5.4's deduplication sent this request away.
         * That other build announces when *it* settles. Announcing here
         * would post `pending` over a `success` the newer build had already
         * posted — a status check going backwards, which is how a reviewer
         * learns to ignore it.
         */
        if (in_array($request->state, ['superseded', 'skipped'], true)) {
            return;
        }

        $preview = VersionPreview::query()
            ->where('project_version_id', $version->id)
            ->first();

        if (! $preview instanceof VersionPreview) {
            return;
        }

        $repository = $this->repositoryFor($preview);

        if (! $repository instanceof Repository) {
            return;
        }

        $this->announcer->announce($preview, $repository, $this->stateFor($request, $preview, $version));
    }

    /**
     * The state to post, which is {@see PreviewAnnouncer::stateOf()} plus
     * the build's own verdict.
     *
     * 🛑 The override matters in one direction only. `stateOf()` reads
     * `published`, and an unpublished preview version is `Pending` — which
     * is right at delivery and wrong here, because a build that reached
     * `failed` or `rejected` is never going to publish. Left as `Pending` a
     * failed preview build is indistinguishable from a queued one, so the
     * contributor waits for a build that already gave up.
     */
    private function stateFor(
        BuildRequest $request,
        VersionPreview $preview,
        ProjectVersion $version,
    ): AnnouncementState {
        $state = $this->announcer->stateOf($preview, $version);

        if ($state === AnnouncementState::Ready || $state === AnnouncementState::Removed) {
            return $state;
        }

        return in_array($request->state, ['failed', 'rejected'], true)
            ? AnnouncementState::Failed
            : $state;
    }

    /**
     * The repository the pull request is on.
     *
     * 🛑 Resolved through the **mount**, not by matching
     * `repository_full_name` against `normalised_url`. The preview records
     * the provider's own unparsed `owner/name` and nothing guarantees it
     * reappears verbatim in a repository's normalised URL — a Bitbucket
     * Server repository is addressed `scm/PROJ/repo` in its clone URL and
     * `PROJ/repo` in its API, and a string match would quietly find nothing
     * for exactly one provider. The mount is a foreign key, so it is both
     * exact and indexed.
     *
     * `component_mount_id` is §8.20.1's affected mount — the one re-pinned
     * to the head commit — so its component's source is on the repository
     * the pull request was opened against, which is the one whose API must
     * be told. The provider check is a guard rather than a filter: a
     * component with sources on two providers is legal, and announcing to
     * the wrong one would mean a status check on an unrelated repository.
     */
    private function repositoryFor(VersionPreview $preview): ?Repository
    {
        $mountId = $preview->component_mount_id;

        if ($mountId === null) {
            return null;
        }

        $componentId = ComponentMount::query()->whereKey($mountId)->value('component_id');

        if (! is_string($componentId)) {
            return null;
        }

        $repositoryIds = ComponentSource::query()
            ->where('component_id', $componentId)
            ->pluck('repository_id')
            ->all();

        if ($repositoryIds === []) {
            return null;
        }

        /** @var Repository|null $repository */
        $repository = Repository::query()
            ->whereIn('id', $repositoryIds)
            ->where('provider', $preview->provider)
            ->first();

        return $repository;
    }
}
