<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Builds;

use App\Automation\AutomationAction;
use App\Automation\AutomationEngine;
use App\Automation\FiredRule;
use App\Composition\SourceDirtiness;
use App\Models\BuildRequest;
use App\Models\ComponentMount;
use App\Models\ComponentSource;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Models\Repository;
use App\Versions\DiscoveredRef;
use App\Versions\ProjectRefs;
use App\Versions\RefKind;
use App\Versions\RefSync;
use App\Webhooks\DeliveryLedger;
use App\Webhooks\PushEvent;
use Illuminate\Database\Eloquent\Builder;

/**
 * §8.5.3's `repository_fanout` and `poll`: one repository change, every
 * project that consumes it.
 *
 * 🛑 **Capped**, by §8.20.3's `preview_fanout_cap` and `preview_policy`:
 * "one push to a shared component can otherwise trigger previews in every
 * consuming project." The same cap and the same policy govern an ordinary
 * push, because the problem is the same one and two settings would mean an
 * operator who capped their previews discovering that ordinary pushes were
 * never capped at all. §17 gives Phase 11 "repository-change fan-out with
 * the preview cap"; P32 reuses it for previews.
 *
 * The order of operations is §8.5.4's own:
 *
 *   1. **Sync the refs** for each consuming project, which is what creates
 *      a version for a newly pushed tag (§8.6.1).
 *   2. **Fire the automation rules** on what the sync created or lost
 *      (§8.6.8) — before any build request, because a rule may activate the
 *      version that is about to be built, or delete it.
 *   3. **Evaluate the skip rules** (§8.5.4 layer 2), per project, against
 *      the change.
 *   4. **Record a request** and enqueue, within the cap.
 *
 * 🛑 Step 3 before step 4 is what "pre-dispatch" means, and it is what the
 * exit criterion asserts: a skipped project leaves a `skipped`
 * `build_requests` row and **nothing in the queue**.
 */
final readonly class RepositoryFanout
{
    /**
     * @param  RefSync  $sync  the repository's refs, and the versions they make
     * @param  AutomationEngine  $automation  the project's version automation rules
     * @param  SkipRuleEvaluator  $skipRules  the project's rules for skipping a build
     * @param  BuildTrigger  $trigger  where each build request is recorded
     * @param  SourceDirtiness  $dirtiness  whether the push touched a component's source
     * @param  FollowedRefs  $followed  the refs a version takes through its mounts
     */
    public function __construct(
        private RefSync $sync,
        private AutomationEngine $automation,
        private SkipRuleEvaluator $skipRules = new SkipRuleEvaluator,
        private BuildTrigger $trigger = new BuildTrigger,
        private SourceDirtiness $dirtiness = new SourceDirtiness,
        private ProjectRefs $known = new ProjectRefs,
        private VersionBuildRequests $requests = new VersionBuildRequests,
        private FollowedRefs $followed = new FollowedRefs,
    ) {}

    /**
     * Fan one push out to every project the repository feeds.
     *
     * @param  string  $triggerKind  one of §8.5.3's eight; `webhook` here
     * @param  string|null  $integrationId  raw 16 bytes, for §8.5.4's first layer
     */
    public function dispatch(
        Repository $repository,
        PushEvent $event,
        string $triggerKind = 'webhook',
        ?string $integrationId = null,
    ): FanoutOutcome {
        /*
         * 🛑 The pushed ref is handed to the sync rather than re-advertised.
         * A webhook payload already names the ref and its SHA, so an
         * `ls-remote` here would be a second round trip for information the
         * provider just sent — and §8.5.1 re-pins with `ls-remote` at `plan`
         * time anyway, which is where the pin has to be authoritative.
         *
         * 🛑 One ref is not a list of refs (RM-461). `sync()` is told so, or
         * it would take every other version of the project for gone, hide it,
         * and run the `version_disappeared` rules on it.
         *
         * A deletion does ask for the whole list, once for every project. What
         * the repository has now is the only proof that the ref is gone.
         */
        $refs = $event->refDeleted
            ? $this->sync->discover($repository)
            : [new DiscoveredRef($event->refName, $event->refKind, $event->commitSha)];

        return $this->fanOut(
            $repository,
            $event,
            $refs,
            $triggerKind,
            $integrationId,
            fn (Project $project, array $snapshot): array => $this->versionsForPush($project, $repository, $event),
            complete: $event->refDeleted,
        );
    }

    /**
     * §8.5.3's `ls-remote` poll: advertise once, sync everywhere, build
     * what moved.
     *
     * 🛑 **One advertisement per repository, not one per project.** Forty
     * projects on one monorepo would otherwise be forty `ls-remote` calls
     * per tick against one provider, which is how a poll becomes the thing
     * that gets an installation rate-limited — and the poll exists for
     * repositories that have no other trigger, so losing it to a rate limit
     * costs them everything.
     *
     * @param  list<DiscoveredRef>|null  $refs  already-advertised refs, or null to advertise.
     *                                          The seam {@see RefSync::sync()} has for the same
     *                                          reason: what is under test here is what a poll
     *                                          does with refs, and driving that from a live
     *                                          repository would make it depend on somebody
     *                                          else's tagging habits.
     */
    public function poll(Repository $repository, ?array $refs = null): FanoutOutcome
    {
        $refs ??= $this->sync->discover($repository);

        /*
         * An advertisement carries refs and SHAs and says nothing about
         * files, so the synthesised change is marked truncated — §8.5.4's
         * case (c), "absence of the changed-file arrays altogether". A poll
         * therefore builds what the ref moved rather than what a path
         * filter thinks changed, which is the only honest reading.
         */
        $event = new PushEvent(
            deliveryId: null,
            event: 'poll',
            repositoryIdentifier: null,
            refName: '',
            refKind: RefKind::Branch,
            commitSha: '',
            payloadTruncated: true,
        );

        return $this->fanOut(
            $repository,
            $event,
            $refs,
            'poll',
            null,
            fn (Project $project, array $snapshot): array => $this->movedVersions($project, $repository, $refs, $snapshot),
            // Snapshotted before the sync overwrites `ref_commit_sha`.
            complete: true,
            beforeSync: fn (Project $project): array => $this->shaSnapshot($project, $repository),
        );
    }

    /**
     * Record a request for one version and queue it, for a preview (§8.20.3).
     *
     * @param  list<string>|null  $changed  the components to build, raw 16 bytes; null for all
     */
    public function requestBuild(ProjectVersion $version, string $trigger, ?array $changed = null): BuildRequest
    {
        return $this->requests->requestAll($version, $trigger, changed: $changed)[0];
    }

    /**
     * Every project with a version mounting a component sourced from this
     * repository — narrowed to the ones this push could have changed.
     *
     * 🛑 §17 Phase 13's "path-filter rebuild gating", and its exit
     * criterion: "One push triggers exactly the matching projects, asserted
     * on enqueued jobs."
     *
     * The narrowing happens HERE, on the component sources, rather than in
     * `SkipRuleEvaluator`. The two are different questions and both run:
     * this one asks "did the push touch this component's subtree?", which
     * is a fact about `component_sources.source_path`; `SkipRuleEvaluator`'s asks
     * "does this project want to build at all?", which is a fact about the
     * project's own rules. A monorepo needs the first — it is what makes
     * three components in one repository three independent build triggers —
     * and no per-project rule can express it, because the same project may
     * mount two components from the same repository.
     *
     * 🛑 §18.15 is the assumption this rests on, and its pre-decided
     * consequence if it fails is "default to rebuilding every component in
     * a repository on push". {@see SourceDirtiness} is written so that is
     * the behaviour whenever the evidence is incomplete, and whenever a
     * source declares no `path_filters` (RM-73).
     *
     * @param  PushEvent|null  $event  null means every source is in scope
     * @return list<Project>
     */
    public function consumingProjects(Repository $repository, ?PushEvent $event = null): array
    {
        $componentIds = collect($this->changedComponents($repository, $event));

        if ($componentIds->isEmpty()) {
            return [];
        }

        $versionIds = ComponentMount::query()
            ->whereIn('component_id', $componentIds)
            ->pluck('project_version_id');

        if ($versionIds->isEmpty()) {
            return [];
        }

        $projectIds = ProjectVersion::query()
            ->whereIn('id', $versionIds)
            ->pluck('project_id')
            ->unique();

        /** @var list<Project> $projects */
        $projects = array_values(
            Project::query()->whereIn('id', $projectIds)->orderBy('id')->get()->all(),
        );

        return $projects;
    }

    /**
     * The components this push could have changed, or every one the repository feeds.
     *
     * @return list<string> raw 16 bytes
     */
    private function changedComponents(Repository $repository, ?PushEvent $event): array
    {
        $changed = [];

        $sources = ComponentSource::query()->where('repository_id', $repository->id)->where('state', 'active')->get();

        foreach ($sources as $source) {
            if ($this->dirtiness->isDirty($source, $event)) {
                $changed[] = $source->component_id;
            }
        }

        return array_values(array_unique($changed));
    }

    /**
     * The shared body of both entry points.
     *
     * 🛑 Every project has its turn (RM-450). They share a repository and
     * nothing else, so one whose sync fails must not stop the documentation of
     * the rest. The failure is still thrown, after the last of them: the
     * provider's delivery page and the poll's output are where an operator looks.
     *
     * @param  list<DiscoveredRef>  $refs
     * @param  \Closure(Project, array<string, string>): list<ProjectVersion>  $pick  which versions to build
     * @param  bool  $complete  whether `$refs` is everything the repository has
     * @param  \Closure(Project): array<string, string>|null  $beforeSync  state to capture first
     *
     * @throws \Throwable the first project's failure, once every project has been tried
     */
    private function fanOut(
        Repository $repository,
        PushEvent $event,
        array $refs,
        string $triggerKind,
        ?string $integrationId,
        \Closure $pick,
        bool $complete,
        ?\Closure $beforeSync = null,
    ): FanoutOutcome {
        $enqueued = [];
        $skipped = [];
        $syncs = [];
        $failure = null;
        $changed = $this->changedComponents($repository, $event);

        foreach ($this->consumingProjects($repository, $event) as $project) {
            try {
                // Captured before the sync, because the sync overwrites the
                // very commit the poll compares against.
                $snapshot = $beforeSync === null ? [] : $beforeSync($project);

                $outcome = $this->sync->sync($project, $repository, $refs, $complete);
                $syncs[] = $outcome;

                $fired = $this->automation->apply($project, $outcome, $event);

                $picked = $this->withoutThoseARuleBuilt($pick($project, $snapshot), $fired);

                [$queued, $settled] = $this->requestBuilds($project, $picked, $changed, $event, $triggerKind, $integrationId);

                $enqueued = [...$enqueued, ...$queued];
                $skipped = [...$skipped, ...$settled];
            } catch (\Throwable $thrown) {
                report($thrown);
                $failure ??= $thrown;
            }
        }

        if ($failure instanceof \Throwable) {
            throw $failure;
        }

        if ($complete) {
            // §8.6.15: from here on, a ref no list has recorded is not one of these.
            $repository->forceFill(['refs_compared_at' => now()])->save();
        }

        return new FanoutOutcome($enqueued, $skipped, $syncs);
    }

    /**
     * A version a `build` rule has just built is not built again by the push that
     * created it.
     *
     * @param  list<ProjectVersion>  $picked
     * @param  list<FiredRule>  $fired
     * @return list<ProjectVersion>
     */
    private function withoutThoseARuleBuilt(array $picked, array $fired): array
    {
        $built = [];

        foreach ($fired as $entry) {
            if ($entry->rule->action === AutomationAction::Build) {
                $built[$entry->version->id] = true;
            }
        }

        return array_values(array_filter(
            $picked,
            static fn (ProjectVersion $version): bool => ! isset($built[$version->id]),
        ));
    }

    /**
     * Record a request for each changed component of each version, and queue those nothing refuses.
     *
     * @param  list<ProjectVersion>  $versions
     * @param  list<string>  $changed  the components the push touched, raw 16 bytes (RM-455)
     * @return array{0: list<BuildRequest>, 1: list<BuildRequest>} queued, and settled without a build
     */
    private function requestBuilds(
        Project $project,
        array $versions,
        array $changed,
        PushEvent $event,
        string $triggerKind,
        ?string $integrationId,
    ): array {
        $enqueued = [];
        $skipped = [];

        $decision = $this->skipRules->decide($project, $event);
        $cap = $this->capFor($project);

        // The cap is on versions; the components of one version are one site.
        $building = [];

        foreach ($versions as $version) {
            foreach (BuildTargets::of($version, $changed) as $componentId) {
                $request = $this->trigger->record(
                    version: $version,
                    trigger: $triggerKind,
                    componentId: $componentId,
                    integrationId: $integrationId,
                    deliveryId: $this->deliveryKeyFor($event, $version, $componentId),
                    payloadTruncated: $event->payloadTruncated,
                );

                if ($request->isTerminal()) {
                    /*
                     * §8.5.17's governor refused, or this is a redelivery
                     * whose first attempt already settled. Either way
                     * there is nothing to enqueue.
                     */
                    $skipped[] = $request;

                    continue;
                }

                if ($decision->skips()) {
                    /*
                     * 🛑 §8.5.4: "resolving to `skipped` and never
                     * `failed`". The request is still RECORDED — the first
                     * question anybody asks about a project that stopped
                     * building is "did the webhook arrive?", and a skip
                     * that left no row answers it wrong.
                     */
                    $request->settle('skipped', $decision->identifier());
                    $skipped[] = $request;

                    continue;
                }

                if (! isset($building[$version->id]) && count($building) >= $cap) {
                    /*
                     * Over the cap. Not an error and not a rule's doing, so
                     * it gets its own identifier: an operator looking at a
                     * version that did not build needs to tell "my rule
                     * said no" from "the cap was reached".
                     */
                    $request->settle('skipped', 'skipped.fanout_cap_reached');
                    $skipped[] = $request;

                    continue;
                }

                Jobs\RunBuild::dispatch($request->id);
                $building[$version->id] = true;
                $enqueued[] = $request;
            }
        }

        return [$enqueued, $skipped];
    }

    /**
     * Which of a project's versions one push should build.
     *
     * §8.20.3's three policies, applied to an ordinary push:
     *
     *   - `none` builds nothing; the push updates versions and fires rules
     *     and stops there.
     *   - `default_version_only` builds the default version (§8.6.14's
     *     stored pointer) when the push touched it, which is the sane
     *     default for a shared component.
     *   - `all_dependent_versions` builds every version whose ref the push
     *     moved — capped.
     *
     * @return list<ProjectVersion>
     */
    private function versionsForPush(Project $project, Repository $repository, PushEvent $event): array
    {
        if ($project->preview_policy === 'none') {
            return [];
        }

        /*
         * 🛑 A disappeared ref builds nothing. §8.6.15 deactivates the
         * version and leaves its URLs serving; building it would fetch a
         * ref the provider no longer has and fail at `plan`, every time.
         */
        if ($event->refDeleted) {
            return [];
        }

        /*
         * 🛑 Not the previews. A fork's branch is often called `main` too, and a
         * push to this repository's `main` is not a reason to build it. Its own
         * pull request event does that (§8.20.3).
         */
        $pushed = ProjectVersion::query()
            ->where('project_id', $project->id)
            ->where('kind', '!=', 'preview')
            ->where('ref_name', $event->refName)
            ->where('ref_kind', $event->refKind->value)
            ->orderBy('id')
            ->get()
            ->concat($this->followersOf($project, $repository, $event));

        if ($project->preview_policy === 'default_version_only') {
            /** @var list<ProjectVersion> $matching */
            $matching = array_values(
                $pushed->filter(
                    static fn (ProjectVersion $version): bool => $version->id === $project->default_version_id,
                )->all(),
            );

            return $matching;
        }

        /** @var list<ProjectVersion> $all */
        $all = array_values($pushed->all());

        return $all;
    }

    /**
     * The versions with another name that take this ref through a mount (RM-455).
     *
     * @return list<ProjectVersion>
     */
    private function followersOf(Project $project, Repository $repository, PushEvent $event): array
    {
        $ref = $event->refKind->value.':'.$event->refName;

        /** @var list<ProjectVersion> $others */
        $others = array_values(ProjectVersion::query()
            ->where('project_id', $project->id)
            ->where('kind', '!=', 'preview')
            ->where(static fn (Builder $named): Builder => $named
                ->whereNull('ref_name')
                ->orWhere('ref_name', '!=', $event->refName)
                ->orWhere('ref_kind', '!=', $event->refKind->value))
            ->orderBy('id')
            ->get()
            ->all());

        $followed = $this->followed->of($project, $repository, $others);

        return array_values(array_filter(
            $others,
            static fn (ProjectVersion $version): bool => in_array($ref, $followed[$version->id] ?? [], true),
        ));
    }

    /**
     * Which of a project's versions a poll should build: the ones whose
     * commit changed, and the ones the sync has just created.
     *
     * 🛑 Not "every tracked version". §8.5.2's digest short-circuit would
     * resolve the unchanged ones to `unchanged` in under a second, so
     * building them all would be correct — and would write one
     * `build_requests` row per version per tick for ever, which turns an
     * operator's build history into noise and the table into the largest
     * one in the schema.
     *
     * @param  list<DiscoveredRef>  $refs
     * @param  array<string, string>  $snapshot  commit SHAs as they were before the sync
     * @return list<ProjectVersion>
     */
    private function movedVersions(Project $project, Repository $repository, array $refs, array $snapshot): array
    {
        if ($project->preview_policy === 'none') {
            return [];
        }

        $advertised = [];

        foreach ($refs as $ref) {
            $advertised[$ref->kind->value.':'.$ref->name] = $ref->commitSha;
        }

        $moved = [];

        /** @var list<ProjectVersion> $versions */
        $versions = array_values(ProjectVersion::query()
            ->where('project_id', $project->id)
            ->where('kind', '!=', 'preview')
            ->whereNotNull('ref_name')
            ->orderBy('id')
            ->get()
            ->all());

        $followed = $this->followed->of($project, $repository, $versions);

        foreach ($versions as $version) {
            $refs = [(string) $version->ref_kind.':'.(string) $version->ref_name, ...$followed[$version->id] ?? []];

            // Absent from the snapshot means the sync created it on this
            // tick, which is a change by definition.
            $changed = array_filter(
                $refs,
                static fn (string $ref): bool => isset($advertised[$ref]) && ($snapshot[$ref] ?? null) !== $advertised[$ref],
            );

            if ($changed === []) {
                continue;
            }

            if ($project->preview_policy === 'default_version_only'
                && $version->id !== $project->default_version_id) {
                continue;
            }

            $moved[] = $version;
        }

        return $moved;
    }

    /**
     * `(kind:name) => commit sha`, read before the sync overwrites it.
     *
     * 🛑 This repository's own commits (§8.7). Two repositories of one project
     * usually both have a `main`, and a version holds one commit: comparing with
     * that found `main` moved on every poll of either, and built it every time.
     * The version's commit is used only for a ref this repository has not been
     * recorded as showing.
     *
     * @return array<string, string>
     */
    private function shaSnapshot(Project $project, Repository $repository): array
    {
        $snapshot = [];

        /** @var list<ProjectVersion> $versions */
        $versions = array_values(ProjectVersion::query()
            ->where('project_id', $project->id)
            ->where('kind', '!=', 'preview')
            ->whereNotNull('ref_name')
            ->get()
            ->all());

        foreach ($versions as $version) {
            $snapshot[(string) $version->ref_kind.':'.(string) $version->ref_name] = (string) $version->ref_commit_sha;
        }

        // Only for versions there are: one this sync creates has no "before".
        $wanted = $snapshot + array_fill_keys(array_merge(...array_values($this->followed->of($project, $repository, $versions))), true);

        return [...$snapshot, ...array_intersect_key($this->known->commits($project, $repository), $wanted)];
    }

    /**
     * §8.20.3's cap, read per project.
     *
     * 🛑 **Per project, bounding that project's own versions**, which is
     * where §10.4 puts the column and what "a per-project policy" implies.
     * The cross-project half of §8.20.3's concern — "one push to a shared
     * component can otherwise trigger previews in every consuming project"
     * — is answered by the POLICY rather than by this number: a project
     * that does not want a shared component's pushes rebuilding it sets
     * `none`. A second, installation-wide total would be a different
     * setting with a different failure mode, and P32 can add one for pull
     * requests if previews need it.
     *
     * Zero is a legitimate value meaning "never fan out", so the fallback
     * applies only when the column is absent — which is what a model built
     * in memory by a test looks like.
     */
    private function capFor(Project $project): int
    {
        /*
         * `getAttribute`, not the property, because the fallback is for a
         * model that does not CARRY the column — one built in memory by a
         * test, or loaded by a `select()` that did not ask for it. Reading
         * the typed property there returns null and PHPStan is right that
         * the typed read can never be anything else.
         */
        $cap = $project->getAttribute('preview_fanout_cap');

        return is_int($cap) ? $cap : 5;
    }

    /**
     * §8.5.4's first layer needs a key per (delivery, version).
     *
     * 🛑 One delivery fanning out to six projects is six build requests,
     * and `UNIQUE (integration_id, delivery_id)` would collapse five of
     * them into the first project's row. The version id makes the key
     * unique per request while keeping a REDELIVERY of the same push
     * colliding with its first attempt, which is what the layer is for.
     *
     * Bounded after the suffix is added (RM-176): the suffix is 33
     * characters, so any provider id over 158 used to overflow
     * `build_requests.delivery_id` and fail the whole delivery with a 500.
     */
    private function deliveryKeyFor(PushEvent $event, ProjectVersion $version, ?string $componentId): ?string
    {
        if ($event->deliveryId === null) {
            return null;
        }

        return DeliveryLedger::key($event->deliveryId.':'.bin2hex($version->id).($componentId === null ? '' : ':'.bin2hex($componentId)));
    }
}
