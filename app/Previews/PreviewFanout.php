<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Previews;

use App\Builds\RepositoryFanout;
use App\Models\ComponentMount;
use App\Models\ComponentSource;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\Repository;
use App\Models\VersionPreview;
use App\Previews\Announce\AnnouncementState;
use App\Webhooks\PullRequestEvent;

/**
 * §8.20.3: one pull request, every project that consumes the repository —
 * capped.
 *
 * > "Preview fan-out MUST be capped per pull request (default 5) with a
 * > per-project policy of `all_dependent_versions`, `default_version_only`
 * > or `none`, because one push to a shared component can otherwise trigger
 * > previews in every consuming project."
 *
 * 🛑 **How the per-project column realises a per-pull-request cap**, because
 * the two halves of that sentence do not obviously fit: the cap is stored on
 * `projects.preview_fanout_cap` (default 5) and read as *"do not open a
 * preview for a pull request that has already produced this many previews
 * elsewhere"*. Candidate projects are visited in a deterministic order, so a
 * project's own setting only ever reduces its own participation and never
 * another project's — which a single installation-wide counter could not
 * promise, and which a per-project count of its own previews could not
 * enforce at all, because {@see VersionPreview}'s unique index already allows
 * exactly one preview per project per pull request.
 *
 * 🛑 **That index is also why `all_dependent_versions` cannot mean several
 * previews.** `UNIQUE (project_id, provider, repository_full_name, number)`
 * was chosen in §8.20.1's migration because a preview *is* a version and two
 * versions of one project cannot both be `pr-41`. So the policy selects the
 * **base** a project's single preview clones, not how many it opens:
 * `default_version_only` previews a pull request only when the affected
 * component is mounted in the project's default version, and
 * `all_dependent_versions` falls back to any version that mounts it. §8.20.3
 * is clarified in place to say so; the three names were written before
 * §8.20.1 made a preview a version.
 *
 * The same cap and policy govern an ordinary push, in
 * {@see RepositoryFanout} — see its own note on why two settings would be
 * worse than one.
 */
final readonly class PreviewFanout
{
    /**
     * @param  RepositoryFanout  $fanout  one repository change, every project that consumes it
     *                                    (§8.5.3)
     * @param  PreviewVersions  $previews  the one place a preview version is created or expired
     *                                     (§8.20)
     * @param  PreviewAnnouncer  $announcer  the pull request's status check and comment (§8.20.5)
     */
    public function __construct(
        private RepositoryFanout $fanout,
        private PreviewVersions $previews,
        private PreviewAnnouncer $announcer,
    ) {}

    /**
     * Open, re-point or close the previews one delivery implies.
     *
     * 🛑 A closure is answered from `version_previews` rather than from the
     * consuming-project set, and the difference matters: a pull request that
     * produced a preview six weeks ago must close it even if the component
     * has since been unmounted, the repository's sources deactivated, or the
     * project's policy changed to `none`. Deriving the close from today's
     * composition would leave exactly those previews standing — and
     * §8.20.4's artifact retention never starts for a preview that never
     * closes.
     *
     * @param  string|null  $integrationId  raw 16 bytes, for the audit trail
     */
    public function dispatch(
        Repository $repository,
        PullRequestEvent $event,
        ?string $integrationId = null,
    ): PreviewFanoutOutcome {
        if (! $event->isActionable()) {
            return new PreviewFanoutOutcome(refused: 'unactionable_delivery');
        }

        if (! $event->action->opensPreview()) {
            return $this->closeAll($repository, $event);
        }

        $request = new PreviewRequest(
            repositoryId: $repository->id,
            provider: $repository->provider->value,
            repositoryFullName: $event->repositoryFullName,
            number: $event->number,
            headRef: $event->headRef,
            headSha: $event->headSha,
            fromFork: $event->fromFork,
            baseRef: $event->baseRef,
            integrationId: $integrationId,
        );

        $componentIds = $this->componentIdsOf($repository);

        if ($componentIds === []) {
            return new PreviewFanoutOutcome(refused: 'no_active_source');
        }

        $acted = [];
        $declined = [];
        $capped = [];
        $failed = [];

        foreach ($this->fanout->consumingProjects($repository) as $project) {
            $base = $this->baseFor($project, $componentIds);

            if (! $base instanceof ProjectVersion) {
                $declined[] = $project;

                continue;
            }

            /*
             * 🛑 Counted from what this delivery has produced, not from the
             * table. A re-delivery of the same pull request re-points the
             * previews that exist and must reach the same projects it
             * reached the first time — counting rows already present would
             * make the sixth project's preview appear on the second
             * delivery and vanish on the third.
             */
            if (count($acted) >= $this->capFor($project)) {
                $capped[] = $project;

                continue;
            }

            /*
             * 🛑 One project's refusal is that project's alone. It escaped the
             * loop, so a `pr-41` deleted in the first project, or a host
             * another organisation had taken, failed the delivery and left
             * every later project's preview on the previous commit (RM-792,
             * B18-13). Recorded, announced as failed where a preview exists,
             * and the next project is served.
             */
            try {
                $outcome = $this->previews->openOrUpdate($project, $request, $base);
            } catch (PreviewRefused $refused) {
                $failed[] = ['project' => $project, 'reason' => $refused->reason];
                $this->announceRefusal($project, $repository, $request);

                continue;
            }

            $acted[] = $outcome;

            /*
             * 🛑 And built, or the preview is a hostname serving a 404.
             *
             * {@see PreviewOutcome::wantsBuild()} has existed since round
             * one and nothing called it, which left `pr-41` an active
             * unpublished version: the mounts were right, the host (once
             * §8.20.1's provisioning landed) resolved, and
             * `published = false` meant §8.8.4's pointer had never been
             * flipped. The reviewer saw a 404 and the pull request said the
             * preview was ready.
             *
             * `webhook` rather than a new `repository_fanout`-style trigger
             * value: the delivery genuinely is a webhook, and nothing needs
             * the trigger to say "preview" because the *version* does —
             * `BuildRequest::untrustedSource()` reads `kind === 'preview'`
             * (§8.5.10), which is the one decision that must not depend on
             * how the build was asked for.
             */
            if ($outcome->wantsBuild() && $outcome->version instanceof ProjectVersion) {
                // Only what the pull request changes: the rest is carried over from the base (§8.20.1).
                $this->fanout->requestBuild($outcome->version, 'webhook', $componentIds);
            }

            /*
             * 🛑 §8.20.5, and its return value is deliberately discarded.
             *
             * "Never failing a build" is only true if nothing treats the
             * announcement as a precondition, and the cheapest way to keep
             * that true is for the one call site to be unable to: there is
             * no variable here to test later. {@see PreviewAnnouncer} does
             * not throw, records every outcome, and the preview is already
             * open and building whatever a provider's API says.
             */
            $this->announcer->announce(
                $outcome->preview,
                $repository,
                $this->announcer->stateOf($outcome->preview, $outcome->version),
            );
        }

        return new PreviewFanoutOutcome($acted, $declined, $capped, failed: $failed);
    }

    /** A refused project's existing preview, if it has one, is told it failed (§8.20.5). */
    private function announceRefusal(Project $project, Repository $repository, PreviewRequest $request): void
    {
        $preview = VersionPreview::ofPullRequest($repository->id, $repository->provider->value, $request->repositoryFullName, $request->number)
            ->where('project_id', $project->id)
            ->first();

        if ($preview instanceof VersionPreview) {
            $this->announcer->announce($preview, $repository, AnnouncementState::Failed);
        }
    }

    /**
     * Every preview this pull request has anywhere, closed.
     *
     * Unscoped by project on purpose: the pull request is the subject, and
     * the row carries the project. A `closed` delivery for a pull request
     * that never produced a preview is not an error — it is the ordinary
     * case for the overwhelming majority of pull requests.
     */
    private function closeAll(Repository $repository, PullRequestEvent $event): PreviewFanoutOutcome
    {
        /** @var list<VersionPreview> $open */
        $open = array_values(
            VersionPreview::ofPullRequest($repository->id, $repository->provider->value, $event->repositoryFullName, $event->number)
                ->orderBy('id')
                ->get()
                ->all(),
        );

        $acted = [];

        foreach ($open as $preview) {
            $acted[] = $this->previews->close($preview);

            /* §8.20.5's teardown half: the pull request is told it is gone. */
            $this->announcer->announce($preview, $repository, AnnouncementState::Removed);
        }

        return new PreviewFanoutOutcome($acted);
    }

    /**
     * The version a project's single preview clones, by §8.20.3's policy.
     *
     * @param  list<string>  $componentIds  raw 16-byte component ids
     *
     * Null means "this project opens no preview", which is three different
     * answers the caller does not need to tell apart: the policy is `none`,
     * the default version does not mount the affected component under
     * `default_version_only`, or no version of the project mounts it at all.
     */
    private function baseFor(Project $project, array $componentIds): ?ProjectVersion
    {
        if ($project->preview_policy === 'none') {
            return null;
        }

        /** @var list<ProjectVersion> $dependent */
        $dependent = array_values(
            ProjectVersion::query()
                ->whereIn('id', ComponentMount::query()
                    ->whereIn('component_id', $componentIds)
                    ->select('project_version_id'))
                ->where('project_id', $project->id)
                ->where('kind', '!=', 'preview')
                ->where('active', true)
                ->orderBy('id')
                ->get()
                ->all(),
        );

        foreach ($dependent as $version) {
            if ($version->id === $project->default_version_id) {
                return $version;
            }
        }

        if ($project->preview_policy === 'default_version_only') {
            return null;
        }

        return $dependent[0] ?? null;
    }

    /**
     * §8.20.3's cap, read the way {@see RepositoryFanout::capFor()} reads it.
     *
     * `getAttribute`, not the typed property, for the reason that method
     * records: a model built in memory by a test, or loaded by a `select()`
     * that did not ask for the column, reads null from the property and
     * level 9 is right that it can never be anything else.
     */
    private function capFor(Project $project): int
    {
        $cap = $project->getAttribute('preview_fanout_cap');

        return is_int($cap) ? $cap : 5;
    }

    /**
     * The components this repository supplies, as raw 16-byte ids.
     *
     * @return list<string>
     */
    private function componentIdsOf(Repository $repository): array
    {
        $ids = [];

        $sources = ComponentSource::query()
            ->where('repository_id', $repository->id)
            ->where('state', 'active')
            ->get(['component_id']);

        foreach ($sources as $source) {
            /*
             * Iterated rather than plucked, and compared strictly, for the
             * reason {@see PreviewVersions} records at the same query: these
             * are raw 16-byte binary ids, and a value that arrived as
             * anything but a string would match nothing silently.
             */
            if (! in_array($source->component_id, $ids, true)) {
                $ids[] = $source->component_id;
            }
        }

        return $ids;
    }
}
