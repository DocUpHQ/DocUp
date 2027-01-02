<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Builds;

use App\Artifacts\ArtifactReaper;
use App\Artifacts\ArtifactStore;
use App\Artifacts\Exceptions\IngestRejected;
use App\Artifacts\Publisher;
use App\Artifacts\PublishOutcome;
use App\Artifacts\StoredTree;
use App\Artifacts\TarArchiveWriter;
use App\Audit\ActorType;
use App\Audit\Audit;
use App\Builds\Admission\Dispatcher;
use App\Builds\Fragments\FragmentCache;
use App\Builds\Fragments\FragmentDigest;
use App\Builds\Log\BuildLog;
use App\Builds\Log\BuildLogAppended;
use App\Builds\Log\BuildLogArchive;
use App\Builds\Log\LogLine;
use App\Builds\Runner\RunOutcome;
use App\Builds\Runner\Spool;
use App\Builds\Sandbox\SandboxPolicy;
use App\Builds\Toolchain\ToolchainPlan;
use App\Composition\CompositionRefused;
use App\Composition\CompositionRejection;
use App\Composition\MountSuggestions;
use App\Composition\Navigation\NavFragment;
use App\Composition\SelectorKind;
use App\Composition\SinglePass\Composer;
use App\Composition\SinglePass\SourceSlot;
use App\Composition\SinglePass\SourceSlots;
use App\Config\ConfigDiscovery;
use App\Config\ConfigParser;
use App\Config\ConfigRefused;
use App\Config\ConfigRejection;
use App\Config\DocupConfig;
use App\Config\HtmlContext;
use App\Config\ShellSemantics;
use App\Config\YamlGate;
use App\Credentials\SecretRedactor;
use App\Logging\RequestId;
use App\Metrics\BuildDurations;
use App\Models\ApiReference;
use App\Models\Build;
use App\Models\BuildRequest;
use App\Models\BuildSource;
use App\Models\BuildStep;
use App\Models\Component;
use App\Models\ComponentMount;
use App\Models\ComponentSource;
use App\Models\ManifestBuild;
use App\Models\ProjectVersion;
use App\Models\Repository;
use App\Models\VersionPreview;
use App\Search\SearchRanking;
use App\Source\GitLogin;
use App\Source\GitLogins;
use App\Source\Submodules;
use App\Support\Uuid;
use App\Versions\RefSync;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * §8.5.6's twelve stages, driven from the worker.
 *
 * 🛑 **Nine stages run here and three run in containers**, and the split is
 * §11.2's trust zones rather than convenience. This class holds the database
 * credentials and the `APP_KEY`; it must therefore never execute repository
 * code, so `fetch`, `environment` and `build` are handed to the runner as
 * typed specifications (§8.5.13). The runner holds the container-runtime
 * socket and no credentials. Neither process holds both, which is the whole
 * of the containment argument and is asserted by `RunnerIsolationTest`.
 *
 * 🛑 **`plan` runs before anything is fetched, and that ordering is a
 * requirement, not an optimisation** (§8.5.1): "every contributing ref pinned
 * to an immutable commit SHA ... **before any repository code executes**". A
 * plan resolved afterwards is a plan the repository could have influenced.
 * §8.5.2 then adds that the short-circuit must happen "with no container
 * started", which is why {@see RefResolver} reaches the provider over HTTP
 * through the §8.3.9 client instead of running `git ls-remote` in a box.
 */
final class BuildPipeline
{
    /**
     * @param  RefResolver  $refs  a ref's commit, and a repository's default branch
     * @param  Spool  $spool  the job directory the runner works from
     * @param  Publisher  $publisher  publishes what a build produced
     * @param  GitLogins  $logins  a repository's credential, as the git login it is
     * @param  SecretRedactor  $redactor  keeps the build's secrets out of its log
     * @param  SandboxPolicy|null  $policy  null for the configured one
     * @param  Dispatcher|null  $dispatcher  null for the configured one
     * @param  BuildLogArchive|null  $archive  null for one on the container's
     *                                         artifact store
     * @param  BuildGovernor  $governor  counts consecutive failures for §8.5.17
     * @param  FragmentCache|null  $fragments  §8.5.19's cache; null for a new one
     * @param  Composer  $composer  composes the components' outputs into one artifact
     * @param  BuildDurations  $durations  records each build's duration (§15.1)
     * @param  RequestId|null  $correlation  null for the container's
     */
    public function __construct(
        private readonly RefResolver $refs,
        private readonly Spool $spool,
        private readonly Publisher $publisher,
        private readonly GitLogins $logins,
        private readonly SecretRedactor $redactor,
        ?SandboxPolicy $policy = null,
        ?Dispatcher $dispatcher = null,
        ?BuildLogArchive $archive = null,
        private readonly BuildGovernor $governor = new BuildGovernor,
        ?FragmentCache $fragments = null,

        /*
         * §8.7.12's generated playbook. Defaulted rather than injected for
         * the reason `Publisher`'s collaborators are: there are several
         * construction sites and a pipeline built without one would run a
         * `single_pass` project with no composition at all.
         */
        private readonly Composer $composer = new Composer,

        /*
         * §15.1's build-duration observation. Defaulted for the same reason as the
         * collaborators above: the pipeline is constructed directly in several
         * places, and a build that could not be constructed because monitoring
         * was unavailable would be the instrument taking the product down.
         */
        private readonly BuildDurations $durations = new BuildDurations,

        /*
         * 🛑 §15.1's correlation identifier. Resolved from the container
         * below, NOT defaulted with `new`, and the distinction is the whole
         * mechanism rather than a style choice: the Monolog processor that
         * stamps log lines resolves the container's scoped instance, so a
         * pipeline holding its own object would adopt the request's identifier
         * into something nothing else can see. The build log would carry it and
         * every other line of the same build would not.
         */
        ?RequestId $correlation = null,
    ) {
        $this->policy = $policy ?? SandboxPolicy::fromConfig();
        $this->dispatcher = $dispatcher ?? Dispatcher::fromConfig();
        $this->fragments = $fragments ?? new FragmentCache;

        /*
         * Resolved from the container, not constructed: §11.4's
         * `ArtifactStore` seam is how an installation chooses local or S3,
         * and a log archive that picked one itself would put a build's log
         * somewhere its artifacts are not.
         */
        $this->archive = $archive ?? new BuildLogArchive(app(ArtifactStore::class));
        $this->correlation = $correlation ?? app(RequestId::class);
    }

    /** §15.1's correlation identifier, scoped per job. {@see self::correlate()} */
    private readonly RequestId $correlation;

    /** §10.3's `logs/<project>/<build>/log.ndjson.gz`, once the build ends. */
    private readonly BuildLogArchive $archive;

    /** §8.5.5's admission control, resolved once for the same reason. */
    private readonly Dispatcher $dispatcher;

    /**
     * The build's log, while one is running.
     *
     * 🛑 Held on the pipeline rather than passed through fifteen call
     * sites, because §8.5.21's redaction and §8.5.22's sequence numbering
     * are both properties of ONE writer. Two writers on the same build
     * would hand two different lines the same address, which is precisely
     * what every client cursor assumes cannot happen.
     */
    private ?BuildLog $log = null;

    /** The hold on the step being run, renewed while the runner works on it. */
    private ?StepLease $lease = null;

    /** Which attempt of the current stage is running (§8.5.16). */
    private int $attempt = 1;

    /** The build being run, so the cancel check knows which row to read. */
    private ?Build $running = null;

    /** §8.4.6's scoped variables, resolved once per build. See {@see resolveBaseEnvironment()}. */
    private ?BuildEnvironment $baseEnvironment = null;

    /**
     * The `build.apt_packages` this build listed and DocUp did not install,
     * so a failing build step can point back at them (RM-369).
     *
     * @var list<string>
     */
    private array $uninstalledPackages = [];

    /**
     * Why each source of the plan was built from the ref it was, one line
     * per source, for the build log (RM-406).
     *
     * Kept beside the plan rather than inside it: the plan's sources are
     * what {@see BuildPlan} digests, and a sentence explaining a ref would
     * change every digest without changing a single input.
     *
     * @var list<string>
     */
    private array $plannedFrom = [];

    /** §8.5.19's cache. One object, because it is the only reader of `fragments`. */
    private readonly FragmentCache $fragments;

    /**
     * 🛑 Resolved once per pipeline rather than read per stage.
     *
     * The failure this prevents is a build whose `fetch` ran under one
     * isolation posture and whose `build` ran under another because a
     * configuration cache was warmed in between — two halves of one build
     * in two trust zones, with nothing in the record to show it happened.
     */
    private readonly SandboxPolicy $policy;

    /**
     * Take a request to a terminal state.
     *
     * Returns the build, or null when the request settled without one — which
     * §8.5.2 and §8.5.4 both require to be possible and neither treats as a
     * failure.
     */
    public function run(BuildRequest $request, ?int $waitSeconds = null): ?Build
    {
        /*
         * 🛑 §15.1's request identifier, adopted before anything can log.
         *
         * This is the propagation half of "a request identifier propagated
         * into build logs". `BuildTrigger` wrote the web request's identifier
         * onto the row; from here on every Monolog line this worker writes
         * — and every line of the build log below — carries it, so an
         * operator who has the identifier from an HTTP access log can find the
         * build it caused, and the reverse.
         *
         * At the very top, not beside the build log: a build refused by the
         * hosting-only check immediately below produces log lines and no build
         * log at all, and those are exactly the lines somebody will be hunting.
         */
        $this->correlate($request);

        $version = $this->admissibleVersion($request);

        if (! $version instanceof ProjectVersion) {
            return null;
        }

        $target = $this->targetFor($request, $version);

        if ($target === null) {
            return null;
        }

        ['component' => $component, 'source' => $source, 'repository' => $repository, 'slots' => $slots] = $target;

        // ------------------------------------------------------------ plan
        //
        // Before the build row exists, because its outcome may be that no
        // build should exist (§8.5.2).
        try {
            $plan = $slots === []
                ? $this->resolvePlan($version, $component, $source, $repository, $request)
                : $this->resolveComposedPlan($version, $slots, $request);
        } catch (BuildFailure $failure) {
            $request->settle('failed', $failure->identifier());

            return null;
        }

        $identity = BuildIdentity::of($request, $version, $component, $plan, composed: $slots !== []);

        if ($this->isUnchanged($version, $component, $plan, $identity)) {
            /*
             * 🛑 §8.5.2's short-circuit: "a terminal `unchanged` state in
             * under a second, with no container started". Nothing below this
             * line has run, no volume exists, and the runner has not been
             * told anything.
             */
            $request->settle('unchanged', 'unchanged.plan_digest_matches_published');

            return null;
        }

        /*
         * 🛑 §8.7.9: "satisfied from an existing successful build with the
         * same key. This is what makes one repository feeding many projects
         * build **once**."
         *
         * Before the build row, because the whole point is that no build
         * row is created. A second project mounting a component another
         * project already built reaches here, finds that build, publishes
         * it, and starts no container at all — which is the difference
         * between a monorepo feeding forty projects being affordable and
         * not.
         *
         * Distinct from §8.5.2's `unchanged` immediately above, and the two
         * are easy to confuse: `unchanged` says "this version's published
         * build already has these inputs, so do nothing"; this says "some
         * build somewhere already has these inputs, so publish THAT one
         * here". The first produces no publish and the second produces one.
         */
        $reusable = $identity->reusable();

        if ($reusable instanceof Build) {
            return $this->publishReused($request, $version, $reusable);
        }

        $identity->release();
        $build = $this->openBuild($request, $version, $component, $source, $plan, $identity);

        if ($build === null) {
            /*
             * 🛑 Two different indexes can refuse here, and they mean
             * different things.
             *
             * §10.3's `inflight` index: another build for THIS version is
             * already queued or running — §8.5.4's fourth deduplication
             * layer, enforced by the database rather than by a check that
             * two jobs in one batch would both pass.
             *
             * §8.7.9's `content_key` index: another project's build of the
             * SAME component, with the same inputs, got there first. That
             * is not a supersession — nothing about this request is stale —
             * and the race is a normal consequence of a monorepo push
             * fanning out to three projects at once. So the reuse check is
             * re-run: if that build has finished in the interval, this
             * version publishes it, which is the outcome §8.7.9 asks for
             * and the one a plain `superseded` would have silently denied.
             */
            $raced = $identity->reusable();

            if ($raced instanceof Build) {
                return $this->publishReused($request, $version, $raced);
            }

            /*
             * 🛑 Still running: held, not thrown away (RM-572, §8.5.4). It
             * runs again once the build in flight ends, and then builds its
             * newer commit or reuses that build. See WaitingRequests.
             */
            WaitingRequests::hold($request);

            return null;
        }

        $steps = (new StepRecorder('pipeline'))->createPipeline($build);
        $recorder = StepRecorder::forThisProcess();

        // One conversion, used everywhere the spool is addressed. The run
        // specification is built from the same value, so the worker and the
        // runner cannot disagree about a job's name.
        $buildHex = bin2hex($build->id);

        /*
         * 🛑 Opened before the first stage, so a build that fails in
         * `admit` still has a log saying so. A log that only exists once a
         * container has started is a log that is absent for exactly the
         * failures an author cannot otherwise explain.
         */
        $this->log = BuildLog::open($buildHex, $this->redactor);
        $this->running = $build;
        $this->narrate('build '.$buildHex.' accepted');

        /*
         * 🛑 §15.1, in the build log itself and not only in `extra`.
         *
         * The build log is the one stream an AUTHOR reads — it is served by
         * §8.5.22's log endpoint to somebody who has no access to the
         * operator's aggregator at all. So the identifier is narrated as a
         * line: a author reporting "my build failed" can quote it, and the
         * operator can then find every other process that touched the same
         * request. Written as the second line, after the build id, because
         * those two together are the whole of what a support conversation
         * needs.
         */
        $this->narrate('request '.$this->correlation->value());

        // RM-406: which ref each source is built from, and why, before anything is fetched.
        foreach ($this->plannedFrom as $line) {
            $this->narrate($line);
        }

        try {
            $this->stage($recorder, $steps, Stage::Admit, function () use ($build): void {
                $this->admit($build);
            });

            // Recorded against the step that produced it, after the fact: the
            // work happened above, because its result decides whether there
            // is a build to record it against at all.
            $this->stage($recorder, $steps, Stage::Plan, function () use ($build, $plan, $source, $repository, $component): void {
                $this->recordPlan($build, $plan, $source, $repository);
                $this->resolveBaseEnvironment($component, $repository, $plan, $build->base_path);
            });

            $fetch = $this->stage($recorder, $steps, Stage::Fetch, fn (): RunOutcome => $slots === []
                ? $this->fetch(
                    $build,
                    $repository,
                    $source,
                    $plan->sources[0]['commit_sha'],
                    $plan->sources[0]['ref'],
                    $waitSeconds,
                )
                : $this->fetchComposed($build, $plan, $slots, $waitSeconds));

            /*
             * The §8.4 resolution: the file, the schema, the preset and the
             * two scripts. Captured by reference because every stage after
             * this one is a function of it and PHP closures bind by value.
             */
            $toolchain = null;

            $this->stage($recorder, $steps, Stage::ValidateConfig, function () use ($build, $fetch, $plan, $repository, &$toolchain): void {
                $toolchain = $this->validateConfig($build, $fetch, $plan, $repository);
            });

            /*
             * `stage()` rethrows anything the closure threw, so reaching
             * here means it returned — but the binding is by reference and
             * nothing in the type system says so. Thrown rather than
             * asserted: `assert()` compiles out under
             * `zend.assertions=-1`, which is the production setting, so the
             * one environment where a null would do real damage is the one
             * where the check would not run.
             */
            if (! $toolchain instanceof ToolchainPlan) {
                throw new \LogicException('validate_config returned no toolchain (§8.4)');
            }

            /*
             * 🛑 §8.7.12's playbook, generated from the resolved plan.
             *
             * After `validate_config`, because the preset is what decides
             * which file to write and `validate_config` is what resolves
             * the preset. Before the fragment digest below, because the
             * composition is an input to the build's output and a digest
             * that did not cover it would serve one composition's bytes
             * for another's — the §8.5.19 mistake once made with
             * `$DOCUP_BASE_PATH`, in a new place.
             */
            if ($slots !== []) {
                $toolchain = $this->composeSinglePass($toolchain, $slots, $plan->refsBySource());
            }

            $this->settleAddress($build, $identity, $toolchain);

            $archive = $this->produceArchive(
                $recorder,
                $steps,
                $build,
                $component,
                $repository,
                $plan,
                $toolchain,
                $slots !== [],
                $buildHex,
                $waitSeconds,
            );

            $this->collectAndPublish($recorder, $steps, $build, $version, $request, $plan, $archive, $toolchain->preset->image);

            return $build->refresh();
        } catch (BuildFailure $failure) {
            $this->failBuild($build, $request, $failure, $recorder, $steps);

            return $build->refresh();
        } catch (\Throwable $unexpected) {
            /*
             * 🛑 Outside any stage, and the build must still end (RM-453). A
             * build left `running` holds its version's one place, so nothing
             * would build that version again.
             */
            report($unexpected);
            $this->failBuild($build, $request, BuildFailure::of(FailureClass::Infra, 'unexpected_error'), $recorder, $steps);

            return $build->refresh();
        } finally {
            /*
             * 🛑 The log is sealed in the `finally`, so it happens on every
             * path — success, failure, and the `BuildFailure` that is
             * rethrown above. A log archived only on success is a log
             * missing from every build anybody wants to read.
             */
            $this->sealLog($build);

            /*
             * 🛑 §8.5.17's governor sees EVERY terminal build, including
             * the ones that failed, which is the whole point: it counts
             * consecutive failures. In the `finally` so that a build which
             * threw on its way out is still counted — a governor that only
             * saw the builds that reached the end of `run()` would be
             * blind to exactly the failures it exists to notice.
             */
            $this->governor->record($build->refresh());

            /*
             * 🛑 §15.1's "build duration by failure class", recorded in the
             * SAME `finally` and for the same reason the governor is: this is
             * the one place that sees every terminal build, the rethrown
             * `BuildFailure` included. A histogram fed from the success path
             * would be a histogram of the builds that worked, which is the half
             * nobody investigates.
             *
             * {@see BuildDurations} holds the rule about which builds have a
             * duration at all, and why this is recorded at event time rather
             * than read from `builds` at scrape time.
             */
            $this->durations->record($build->refresh());

            $this->spool->discardBuild($buildHex);

            // 🛑 RM-564: every finished build, not only one that reached the
            // build stage, so no checkout outlives its build.
            $this->spool->requestRelease($buildHex);
            $this->lease = null;
        }
    }

    /**
     * Collect, store, publish and finalise a build whose archive exists,
     * then mark its request completed.
     *
     * @param  array<string, BuildStep>  $steps
     *
     * @throws BuildFailure when the archive is empty, or a stage fails
     */
    private function collectAndPublish(
        StepRecorder $recorder,
        array $steps,
        Build $build,
        ProjectVersion $version,
        BuildRequest $request,
        BuildPlan $plan,
        string $archive,
        string $imageKey,
    ): void {
        $this->stage($recorder, $steps, Stage::Collect, function () use ($archive): void {
            if (! is_file($archive) || filesize($archive) === 0) {
                throw BuildFailure::of(FailureClass::Contract, 'no_output_directory', Stage::Collect);
            }
        });

        // Nothing to compose inside one build: `mount` mode composes the
        // version when it publishes (§8.7), and `single_pass` composed
        // before the build stage.
        $recorder->skip($steps[Stage::Compose->value], 'skipped.single_component');

        $outcome = $this->stage(
            $recorder,
            $steps,
            Stage::Store,
            fn () => $this->publish($build, $version, $archive, $request, $plan, $imageKey),
        );

        /*
         * Narrated by hand, because this step is marked succeeded
         * directly rather than through `stage()` — the work happened
         * inside `store`, which owns the compare-and-swap. Without
         * this line the log skips straight from `store` to
         * `finalise` and an author reading it cannot tell whether a
         * publish was attempted.
         */
        $recorder->succeed($steps[Stage::Publish->value]);
        $this->narrate('publish: ok');
        $this->narrateApiReferences($build);

        // §8.16's index is built after this build, by the search indexer.
        $recorder->skip($steps[Stage::Index->value], 'skipped.search_index_phase_29');

        $this->stage($recorder, $steps, Stage::Finalise, function () use ($build, $outcome): void {
            /*
             * 🛑 §8.8.4: losing the compare-and-swap is not failing. The
             * artifacts are valid and selectable; this build simply is
             * not the one being served, and `success_unpublished` is the
             * state §10.3 gives it so that nobody chases a phantom error
             * every time two builds finish together.
             */
            $build->forceFill([
                'state' => $outcome->published ? 'published' : 'success_unpublished',
                'finished_at' => now(),
            ])->save();
        });

        $this->narrate($outcome->narration());

        $request->forceFill(['state' => 'completed', 'build_id' => $build->id])->save();
    }

    /**
     * The version a trigger builds, once the request has passed the gates
     * checked before anything is read on its behalf.
     *
     * Each gate settles the request with its own identifier and returns
     * null: §8.5.4 treats a refused trigger as an outcome, not a failure.
     */
    private function admissibleVersion(BuildRequest $request): ?ProjectVersion
    {
        /*
         * 🛑 §8.1.7's hosting-only mode, refused at the top and before
         * anything is read. "with `DOCUP_BUILDS_ENABLED=false` the
         * application boots with no runner, and a build trigger is refused
         * with a stable identifier rather than queued forever."
         *
         * Queueing would be the kinder-looking failure and the worse one:
         * a request sitting in `queued` on an installation that has
         * deliberately removed its runner is indistinguishable from a busy
         * queue, and the author would wait for a build nothing will ever
         * claim.
         */
        if (! $this->policy->buildsEnabled) {
            $request->settle('rejected', 'rejected.builds_disabled');

            return null;
        }

        /*
         * 🛑 §8.5.12's verdict, read from the spool because this process
         * has no socket and cannot run the test itself. A sandbox that
         * failed its self-test is an installation whose isolation nobody
         * has verified, and §8.5.12 makes that a refusal rather than a
         * degraded mode.
         *
         * Absent is not the same as failed, and both refuse: no verdict
         * means no runner has started since this spool was created, so the
         * same thing is true — nothing has checked.
         */
        $selfTest = $this->spool->readSelfTest();

        if ($selfTest === null || ! $selfTest['passed']) {
            $request->settle('rejected', 'infra.sandbox_self_test_failed');

            return null;
        }

        $version = $request->version;

        /*
         * 🛑 And its project, which a soft delete hides. A deleted project's
         * schedules went on cloning with its credential and building for the
         * 30-day recovery window, for pages nobody could reach (RM-802,
         * B26-12). Here, so every trigger is covered. A fork build of a
         * deleted project goes on to the check below, which refuses it by
         * the fork rule's own name.
         */
        if (! $version instanceof ProjectVersion || ($request->from_fork !== true && $version->project === null)) {
            $request->settle('rejected', 'rejected.version_missing');

            return null;
        }

        /*
         * 🛑 §8.5.10: "Fork-PR builds MUST be **off by default** with an
         * explicit opt-in and a written threat statement."
         *
         * Before the component, the source and the plan — before anything
         * at all is read on behalf of this request. A fork build that got
         * as far as `fetch` would already have asked a provider for a ref
         * on somebody else's behalf, and a policy refusal that depends on
         * a repository being attached is a policy refusal that reports
         * something else entirely when one is not.
         *
         * `credentialFor()` independently withholds every secret from a
         * fork build, so the two controls do not depend on each other
         * being right.
         */
        if ($request->from_fork === true && $version->project?->fork_builds_enabled !== true) {
            $request->settle('rejected', 'rejected.fork_builds_disabled');

            return null;
        }

        return $version;
    }

    /**
     * What a request builds: its component, that component's source and
     * repository, and in `single_pass` every contributing slot.
     *
     * Settles the request and returns null when there is nothing to build,
     * with an identifier that names the remedy.
     *
     * @return array{component: Component, source: ComponentSource, repository: Repository, slots: list<SourceSlot>}|null
     */
    private function targetFor(BuildRequest $request, ProjectVersion $version): ?array
    {
        $component = $this->componentFor($request, $version);

        if (! $component instanceof Component) {
            $request->settle('rejected', 'rejected.no_component');

            return null;
        }

        /*
         * 🛑 §8.7.12's two modes diverge here, and only here.
         *
         * `mount` builds ONE component from ONE source, which is every
         * project by default and is what the pipeline was written around.
         * `single_pass` builds the whole version from every contributing
         * source "side by side in one sandbox", so the slot list is
         * resolved first and the primary slot supplies the
         * component, source and repository the pipeline is shaped around —
         * §8.7.3 gives the primary mount the root, which makes its
         * `.docup.yaml` the project's build configuration.
         *
         * `$slots` is empty in `mount` mode, and every difference in `run()` is
         * guarded on it being non-empty. One branch, named once.
         */
        $slots = $this->isSinglePass($version) ? SourceSlots::of($version) : [];

        if ($slots !== []) {
            $primary = $slots[0];

            return [
                'component' => $primary->component,
                'source' => $primary->source,
                'repository' => $primary->repository,
                'slots' => $slots,
            ];
        }

        if ($this->isSinglePass($version)) {
            /*
             * A composed version with nothing to compose. Refused with
             * its own identifier rather than `no_repository_attached`,
             * because the remedy is different: one is "attach a
             * repository", the other is "mount something".
             */
            $request->settle('rejected', CompositionRejection::SinglePassNoSources->value);

            return null;
        }

        $source = ComponentSource::query()
            ->where('component_id', $component->id)
            ->where('state', 'active')
            ->first();

        if (! $source instanceof ComponentSource) {
            // §8.3.2: a component with no attached repository is a component
            // nothing can build. Reported as a refusal rather than a failure,
            // because no build was ever possible.
            $request->settle('rejected', 'rejected.no_repository_attached');

            return null;
        }

        $repository = $source->repository;

        if (! $repository instanceof Repository) {
            $request->settle('rejected', 'rejected.no_repository_attached');

            return null;
        }

        return ['component' => $component, 'source' => $source, 'repository' => $repository, 'slots' => []];
    }

    /**
     * The build's output archive: rehydrated from §8.5.19's fragment cache,
     * or made by the environment and build stages and remembered there.
     *
     * @param  array<string, BuildStep>  $steps
     * @param  bool  $composed  a `single_pass` build, whose output no fragment may serve or be served by
     * @return string the archive's path in the spool
     *
     * @throws BuildFailure when the environment or build stage fails
     */
    private function produceArchive(
        StepRecorder $recorder,
        array $steps,
        Build $build,
        Component $component,
        Repository $repository,
        BuildPlan $plan,
        ToolchainPlan $toolchain,
        bool $composed,
        string $buildHex,
        ?int $waitSeconds,
    ): string {
        /*
         * 🛑 §8.5.25's component variables, read once and never during
         * `fetch`. A fork **or pull-request** build gets nothing at all
         * — "withheld entirely from fork and pull-request builds
         * regardless of the `public` flag" (§8.5.10, §8.20.2).
         *
         * This read `from_fork` alone, so a pull request from a branch
         * of the repository itself — the common case — received every
         * component variable including the secret ones.
         */
        $variables = ComponentEnvironment::forComponent(
            $component,
            $build->buildRequest?->untrustedSource() === true,
        );

        $fragment = $this->fragmentFor($plan, $toolchain, $variables);
        $cached = $this->fragments->lookup($repository->id, $fragment->bytes());

        if ($variables->makesFragmentUncacheable()) {
            // 🛑 §8.5.19: a configuration that referenced a secret may not
            // be served from the cache either, so the hit is discarded
            // rather than merely not recorded.
            $cached = null;
        }

        if ($composed) {
            /*
             * 🛑 §8.7.13's "fragment cacheability" row, made real:
             * `single_pass` is "not cacheable per source: the output of
             * one source depends on the others, which is what the
             * shared pass is for."
             *
             * §8.5.19's digest is per source and the cache is keyed per
             * repository, so a composed build's fragment would be
             * indexed under one contributing repository and be a
             * function of all of them. The hit is discarded rather than
             * the lookup skipped, so the one place that decides
             * cacheability stays one place.
             */
            $cached = null;
        }

        if ($cached instanceof Build) {
            /*
             * 🛑 §8.5.19: "A cache hit skips the environment and build
             * stages entirely — this is what makes a shared API
             * repository feeding 40 projects affordable." Those two and
             * no others: `collect`, `store` and `publish` still run,
             * because this version needs its own artifacts and §8.19.6
             * allows exactly one way to produce them.
             */
            $recorder->skip($steps[Stage::Environment->value], 'skipped.fragment_cache_hit');
            $recorder->skip($steps[Stage::Build->value], 'skipped.fragment_cache_hit');

            $this->narrate('fragment cache hit: reusing build '.bin2hex($cached->id).' (§8.5.19)');
            $this->fragments->recordHit($build, $repository->id, $fragment->bytes());

            $archive = $this->rehydrate($cached, $buildHex);
        } else {
            $this->runEnvironmentStage($recorder, $steps, $build, $toolchain, $variables, $waitSeconds);

            $this->stage($recorder, $steps, Stage::Build, fn (): RunOutcome => $this->build(
                $build,
                $component,
                $repository,
                $plan,
                $toolchain,
                $variables,
                $waitSeconds,
            ));

            /*
             * 🛑 The HEX form, which is what the run specification
             * carried. `getRawOriginal('id')` is the raw 16 bytes
             * (§9.1.1), and using it here built a filename that could
             * never match the one the runner wrote — so a build that had
             * succeeded and produced a 2 MB tar was reported as
             * `contract.no_output_directory`, which is the one failure
             * identifier guaranteed to send an author looking at their
             * own `mkdocs.yml`.
             */
            $archive = $this->spool->output($buildHex.'-build');

            $this->fragments->remember(
                $build,
                $repository->id,
                $fragment->bytes(),

                /*
                 * 🛑 A composed build is remembered but never
                 * `cacheable`. §8.7.13 says `single_pass` output is
                 * "not cacheable per source", and the direction that
                 * matters is this one: a composed artifact offered to
                 * a later `mount`-mode build of one contributing
                 * repository would serve three repositories' pages
                 * under one component's prefix.
                 *
                 * Recorded rather than skipped so `build_fragments`
                 * still answers "what did this build key on", which is
                 * what makes a cache miss explicable.
                 */
                cacheable: ! $composed && ! $variables->makesFragmentUncacheable(),
            );

            $this->fragments->link($build, $repository->id, $fragment->bytes(), wasHit: false);
        }

        return $archive;
    }

    /**
     * Record the log's shape on the build row and archive it (§10.3).
     *
     * 🛑 The metadata is written BEFORE the archive, because the archive
     * can fail — an S3 outage, a write-once refusal on a re-run — and a
     * build whose log exists but whose row says it has none is unreadable
     * through the API. The row describing a log that could not be stored
     * is merely wrong about where it is, which `BuildLogArchive` reports.
     */
    private function sealLog(Build $build): void
    {
        $log = $this->log;
        $this->log = null;
        $this->running = null;

        if (! $log instanceof BuildLog) {
            return;
        }

        $build->forceFill([
            'log_lines' => $log->lineCount(),
            'log_bytes' => $log->byteCount(),
            'log_capped' => $log->wasCapped(),
        ])->save();

        /*
         * The last event a listener receives, and the one that tells it to
         * stop. Sent before the archive, because archiving can fail and a
         * client left polling a finished build for ever is a worse outcome
         * than a log that is briefly only in its live file.
         */
        BuildLogAppended::dispatch(bin2hex($build->id), $log->lineCount() + 1, true);

        $this->archive->archive($build, $log);
    }

    /**
     * §8.5.1: pin every ref, before anything runs.
     *
     * @throws BuildFailure
     */
    private function resolvePlan(ProjectVersion $version, Component $component, ComponentSource $source, Repository $repository, BuildRequest $request): BuildPlan
    {
        $this->plannedFrom = [];
        $login = $this->planningLogin($repository, $request);
        ['ref' => $ref, 'sha' => $sha] = $this->pin($version, $component, true, $repository, $login);

        return new BuildPlan(
            versionId: $version->id,
            sources: [[
                'source_id' => $source->id,
                'repository_id' => $repository->id,
                'ref' => $ref,
                'commit_sha' => $sha,
                'source_path' => $source->source_path,
            ]],

            /*
             * 🛑 Empty before `fetch`, and that is correct rather than a gap.
             * The configuration file lives in the repository at the commit
             * just pinned, so its digest is a *function* of that commit — two
             * plans with identical SHAs necessarily have identical config
             * digests. {@see isUnchanged()} therefore borrows the published
             * build's recorded digest when every SHA matches, which is the
             * only case in which the comparison could succeed anyway. Fetching
             * the file first to learn its digest would start a container,
             * which is precisely what §8.5.2 forbids.
             */
            configDigest: '',
            envDigest: $this->envDigest(),
        );
    }

    /**
     * §8.5.2's comparison.
     *
     * @see resolvePlan() for why the config digest is borrowed rather than computed
     */
    private function isUnchanged(ProjectVersion $version, Component $component, BuildPlan $plan, BuildIdentity $identity): bool
    {
        /*
         * The build the served manifest names for this component (RM-545),
         * never the newest `published` row: rows of shared builds are no
         * longer re-dated by a rollback, so the newest can be the one rolled
         * back from. Each component of a mounted site has builds of its own
         * (RM-455).
         */
        $served = $version->published_manifest_id === null ? null : ManifestBuild::query()
            ->where('manifest_id', $version->published_manifest_id)
            ->where('component_id', $component->id)
            ->value('build_id');
        $published = is_string($served) ? Build::query()->whereKey($served)->first() : null;

        // A wiped version publishes nothing, whatever its last build's row
        // says (§8.6.7), and building it again is how it comes back: with no
        // served manifest there is no served build.
        if (! $published instanceof Build || $published->plan_digest === null) {
            return false;
        }

        $candidate = new BuildPlan(
            versionId: $plan->versionId,
            sources: $plan->sources,
            configDigest: (string) $published->config_digest,
            envDigest: $plan->envDigest,
            pipelineVersion: $plan->pipelineVersion,
        );

        if (! $candidate->matches((string) $published->plan_digest)) {
            return false;
        }

        /*
         * 🛑 §8.7.11: and it is still served where it was built for (RM-388).
         *
         * A renamed version, or a project moved to another prefix, has the
         * same sources at a new address. The plan digest says nothing changed,
         * so without this the one thing that would put the styles back,
         * building again, would answer `unchanged` for ever.
         */
        return $published->base_path === $identity->servedPath(writesItsAddress: $published->base_path !== null);
    }

    /**
     * §8.5.2's `env_digest`, which §8.5.14 requires to include the image
     * digest.
     *
     * Without the image in it, a security fix to the toolchain would never
     * reach a project whose inputs had not changed — the short-circuit would
     * refuse every rebuild, for ever, and the fix would sit in a registry.
     */
    private function envDigest(): string
    {
        /** @var array<string, array<string, string|null>> $images */
        $images = (array) config('builds.images');

        return hash('sha256', json_encode([
            'images' => $images,
            'limits' => config('builds.limits'),
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * Publish a reused build onto this version and settle the request.
     *
     * 🛑 The request settles `completed`, not `unchanged`. Something did
     * happen: this version was not published and now is. `unchanged` is
     * §8.5.2's "the inputs match what is ALREADY published here", and
     * reporting a first publish as `unchanged` would tell an operator
     * watching a new project that nothing had happened when their
     * documentation had just gone live.
     */
    private function publishReused(BuildRequest $request, ProjectVersion $version, Build $reused): Build
    {
        /*
         * 🛑 On the authority of whoever asked, exactly as a build that runs
         * is published (§8.7.9). Without it, a Build now on a pinned version
         * was refused by the pin when an identical build existed and
         * published when one did not, and the audit named the system
         * (RM-791, B13-22).
         */
        $outcome = $this->publisher->publishExistingBuild($version, $reused, $request->requester(), $request->isDeliberate());
        $refusal = $outcome->refusal();

        /*
         * RM-228: the identifier says whether the reuse was published, and
         * if not, why. It used to say `reused_existing_build` whether or not
         * the pin or the approval gate had refused it, so a pinned version
         * looked as if it had just started serving a new build.
         */
        $request->forceFill([
            'state' => 'completed',
            'outcome_identifier' => 'completed.reused_existing_build'.($refusal === null ? '' : '.'.$refusal),
            'build_id' => $reused->id,
        ])->save();

        $this->narrate('reused build '.Uuid::toText($reused->id).': '.$outcome->narration());

        Audit::record(
            action: 'build.reused',
            actorType: $request->requester() === null ? ActorType::System : ActorType::User,
            organisationId: $version->organisation_id,
            actorId: $request->requester(),
            subjectType: 'build',
            subjectId: $reused->id,
            payload: [
                'project_version' => Uuid::toText($version->id),
                'content_key' => $reused->content_key,
                'published' => $outcome->published,
                'refusal' => $refusal,
            ],
        );

        return $reused;
    }

    /**
     * §8.23.2: each API reference the build carries, and the advisory
     * check's findings, which "go to the ingest report and the build log and
     * never block publishing".
     */
    private function narrateApiReferences(Build $build): void
    {
        $references = ApiReference::query()->where('build_id', $build->id)->orderBy('name')->get();

        foreach ($references as $reference) {
            $this->narrate(sprintf(
                'openapi: %s — %s %s, %d operation(s) (§8.23)',
                $reference->name,
                str_starts_with($reference->openapi_version, '2.') ? 'Swagger' : 'OpenAPI',
                $reference->openapi_version,
                $reference->operation_count,
            ));

            foreach ($reference->advisory_findings ?? [] as $finding) {
                $this->narrate('openapi: '.$reference->name.': advisory — '.$finding);
            }
        }
    }

    /** Create the build row, or null when §10.3's `inflight` index refuses. */
    private function openBuild(
        BuildRequest $request,
        ProjectVersion $version,
        Component $component,
        ComponentSource $source,
        BuildPlan $plan,
        BuildIdentity $identity,
    ): ?Build {
        $buildId = Uuid::v7();

        try {
            $build = new Build;
            $build->forceFill([
                'id' => $buildId,
                'organisation_id' => $version->organisation_id,
                'project_version_id' => $version->id,
                'component_id' => $component->id,
                'component_source_id' => $source->id,
                'build_request_id' => $request->id,
                ...$identity->opening($buildId),
                'plan_digest' => $plan->digestBytes(),
                'env_digest' => $plan->envDigest,
                'pipeline_version' => $plan->pipelineVersion,
                // 🛑 What keeps it out of every version but a preview (§8.20.1).
                'kind' => $request->untrustedSource() ? 'preview' : 'full',
                /*
                 * 🛑 Queued, and running only once admitted (RM-565, §8.5.5).
                 * Created running, the dispatcher (which orders `queued`)
                 * found nothing to order, so the slot limits and the fair
                 * profile changed nothing. `queued` is in-flight to §10.3's
                 * index as `running` is.
                 */
                'state' => 'queued',
                'queued_at' => now(),
            ])->save();

            return $build;
        } catch (QueryException $collision) {
            // 1062 is the unique-constraint violation. Any other query error
            // is not ours to interpret as "already in flight".
            if (! str_contains($collision->getMessage(), '1062')) {
                throw $collision;
            }

            return null;
        }
    }

    /**
     * Tell the build where it will be served, now that its generator is known
     * ({@see BuildIdentity::settle()}), and say so in its log.
     */
    private function settleAddress(Build $build, BuildIdentity $identity, ToolchainPlan $toolchain): void
    {
        $identity->settle($build, $toolchain->preset);
        $this->baseEnvironment = $this->baseEnvironment?->servedFrom($build->base_path);

        if ($build->base_path !== null) {
            $this->narrate('served from: '.$build->base_path.($toolchain->preset->writesItsAddress
                ? ' ('.$toolchain->preset->name.' writes this into every page, so this build is for this address only)'
                : ' (base_url_mode: injected)'));
        }
    }

    private function recordPlan(Build $build, BuildPlan $plan, ComponentSource $source, Repository $repository): void
    {
        foreach ($plan->sources as $pinned) {
            $row = new BuildSource;
            $row->forceFill([
                'organisation_id' => $build->organisation_id,
                'build_id' => $build->id,

                /*
                 * 🛑 Each entry's OWN source and repository, not the
                 * caller's. A `mount`-mode plan has one entry and the two
                 * agree; a §8.7.12 `single_pass` plan has one per
                 * contributing repository, and writing the primary's ids
                 * against all of them would make `build_sources` — which
                 * §8.5.24's provenance reads — say that one repository
                 * produced the whole composed site.
                 */
                'component_source_id' => $pinned['source_id'],
                'repository_id' => $pinned['repository_id'],
                'ref' => $pinned['ref'],
                'commit_sha' => $pinned['commit_sha'],
                'source_path' => $pinned['source_path'],
            ])->save();
        }

        unset($source, $repository);

        $build->forceFill(['commit_sha' => $plan->sources[0]['commit_sha']])->save();
    }

    /**
     * §8.5.7's credential-free fetch, as one or two runner jobs.
     *
     * 🛑 **Two passes, and §8.4.11 is the reason.** The `sparse` key decides
     * what to check out and lives inside the file being checked out, so the
     * only ordering in which a declarative sparse key can affect the build
     * that declares it is: clone without a working tree, read the four §8.4.1
     * candidates out of the object store, parse them **in this process**
     * (§8.4.9's "outside any sandbox"), then check out. The clone happens
     * once; the second pass is a container start against the workspace the
     * first left behind.
     *
     * 🛑 **The pre-parse here cannot fail the build.** A configuration that
     * does not parse is a `validate_config` failure with its own identifier
     * and its own step row; swallowing it here and letting that stage say so
     * is what keeps `fetch` a statement about the source and nothing else.
     */
    private function fetch(
        Build $build,
        Repository $repository,
        ComponentSource $source,
        string $commitSha,
        string $ref,
        ?int $waitSeconds,
        string $target = BuildEnvironment::REPOSITORY_PATH,
        string $slot = '',
    ): RunOutcome {
        $probe = $this->fetchPass($build, $repository, $source, $ref, 'probe', [], $waitSeconds, $target, $slot);

        $sparse = ConfigParser::sparseOf($probe->configBytes());

        // §8.3.5's submodules, from the same file (RM-583).
        $outcome = $this->fetchPass($build, $repository, $source, $ref, 'checkout', $sparse, $waitSeconds, $target, $slot, Submodules::environment($repository, $probe->configBytes()));

        if ($sparse !== []) {
            $this->narrate('sparse checkout: '.implode(' ', $sparse).' (§8.4.11)');
        }

        $this->recordFetchFacts($build, $outcome, $commitSha);

        return $outcome;
    }

    /**
     * 🛑 §8.7.12's generated playbook, attached to the resolved toolchain.
     *
     * The refusal is translated into a `config` failure because that is
     * what it is from the author's side: a project set to `single_pass`
     * whose toolchain DocUp cannot write a source list for, or a primary
     * component that has not said what the site root is. Both are fixed in
     * configuration and neither is a defect in the build.
     *
     * @param  list<SourceSlot>  $slots
     * @param  array<string, string>  $refs  {@see BuildPlan::refsBySource()}: each source's edit
     *                                       links name the ref it was built at (§8.4.7)
     *
     * @throws BuildFailure
     */
    private function composeSinglePass(ToolchainPlan $toolchain, array $slots, array $refs): ToolchainPlan
    {
        try {
            $composition = $this->composer->compose(
                $toolchain->preset,
                $slots,
                $toolchain->config,
                $this->antoraUiBundle(),
                $refs,
            );
        } catch (CompositionRefused $refused) {
            $this->narrate($refused->getMessage());

            throw BuildFailure::of(FailureClass::Config, $refused->identifier(), Stage::ValidateConfig);
        }

        $this->narrate(
            'composition: '.count($slots).' sources into one pass, playbook at '
                .$composition->path().' (§8.7.12)',
        );

        return $toolchain->composedWith($composition);
    }

    /**
     * Antora's default UI bundle, from configuration rather than a literal.
     *
     * 🛑 A remote URL, fetched during the build stage through §8.5.9's
     * CONNECT proxy — which is what the Antora fixture does, and why
     * gitlab.com is on the allowlist. It is configuration
     * because an operator running an air-gapped installation has to be
     * able to point it at their own mirror, and a literal in a generated
     * playbook would make that a code change.
     */
    private function antoraUiBundle(): string
    {
        $configured = config('builds.antora.ui_bundle');

        return is_string($configured) && $configured !== '' ? $configured : '';
    }

    /**
     * 🛑 §8.7.12's "all sources checked out side by side in one sandbox".
     *
     * One {@see self::fetch()} per contributing source, each into its own
     * slot under `/workspace/source`, in the plan's order — so the primary
     * is first and its probe is the one returned. §8.4.9 parses one
     * configuration file, and §8.7.3 makes the primary mount the owner of
     * the root, so the primary's is the project's.
     *
     * 🛑 **Sequential, not concurrent.** Each fetch is a container start
     * against the same workspace volume, and §8.5.13's fixed argv template
     * gives the runner one job at a time. Concurrency here would also make
     * the §8.5.9 egress budget a function of how many repositories a
     * project composes, which is the kind of load nobody plans for.
     *
     * @param  list<SourceSlot>  $slots
     *
     * @throws BuildFailure
     */
    private function fetchComposed(Build $build, BuildPlan $plan, array $slots, ?int $waitSeconds): RunOutcome
    {
        $primary = null;

        foreach ($slots as $index => $slot) {
            $entry = $plan->sources[$index] ?? null;

            if ($entry === null) {
                continue;
            }

            $this->narrate('fetch: '.$slot->component->key.' into '.$slot->path().' (§8.7.12)');

            $outcome = $this->fetch(
                $build,
                $slot->repository,
                $slot->source,
                $entry['commit_sha'],
                $entry['ref'],
                $waitSeconds,
                $slot->path(),
                '_'.$index,
            );

            $primary ??= $outcome;
        }

        if (! $primary instanceof RunOutcome) {
            throw BuildFailure::of(FailureClass::Source, 'composition_fetched_nothing', Stage::Fetch);
        }

        return $primary;
    }

    /**
     * One pass of the fetcher.
     *
     * @param  list<string>  $sparse
     * @param  array<string, string>  $environment  the fetcher's, as Submodules gives it (§8.3.5)
     */
    private function fetchPass(
        Build $build,
        Repository $repository,
        ComponentSource $source,
        string $ref,
        string $mode,
        array $sparse,
        ?int $waitSeconds,
        string $target = BuildEnvironment::REPOSITORY_PATH,
        string $slot = '',
        array $environment = [],
    ): RunOutcome {
        $buildId = bin2hex($build->id);

        /*
         * 🛑 §8.5.10's egress downgrade, read per stage from the one
         * predicate rather than from `from_fork` here and something else
         * elsewhere. {@see BuildRequest::untrustedSource()}
         */
        $untrusted = $build->buildRequest?->untrustedSource() === true;

        $spec = new RunSpecification(
            buildId: $buildId,
            stage: Stage::Fetch,
            imageKey: 'fetch',
            /*
             * 🛑 `.` rather than `''` for a component at the repository root.
             * `RunSpecification` refuses an empty argv element — rightly, an
             * empty argument is almost always a bug and occasionally an
             * injection — so the empty source path is spelled as the
             * directory it means. Found by the credential-isolation test,
             * which uses a root-level component where the end-to-end test
             * uses a sub-path; the pipeline would have thrown on the first
             * repository whose documentation lives at the top level.
             */
            command: [
                $repository->clone_url,
                $ref,

                /*
                 * 🛑 The checkout directory, which §8.7.12's
                 * `single_pass` makes a per-source decision: every
                 * contributing repository gets its own slot under
                 * `/workspace/source`, "side by side in one sandbox".
                 * `mount` mode passes the default and is unchanged.
                 */
                $target,
                $source->source_path === '' ? '.' : $source->source_path,
                $mode,
                ...$sparse,
            ],
            environment: $environment,
            volume: BuildConfig::string('volume_prefix', 'docup-build-').$buildId,
            workdir: '/workspace',
            timeoutSeconds: Stage::Fetch->timeoutSeconds(),

            /*
             * 🛑 `fetch` is the one stage that cannot work without egress,
             * so it takes the §8.5.9 allowlist even where the installation
             * has narrowed the build stage to `none`. The git hosts are on
             * the same allowlist as the package indexes and the clone goes
             * through the same CONNECT tunnel — verified on all five
             * providers in ADR 0011, with the filter honoured.
             */
            egress: $this->policy->egressFor(Stage::Fetch, $untrusted),
            acceptsStdin: true,

            /*
             * 🛑 The two §8.4.11 passes get two job identifiers. Sharing one
             * meant the second pass read the first's leftover result the
             * moment it was submitted and returned it as its own — so the
             * checkout never ran, the worktree stayed empty, and the
             * generator failed on a missing configuration file that looked
             * exactly like the author's mistake. See
             * {@see RunSpecification::$pass}.
             */
            // 🛑 One name for each source too (RM-454): under one name the second
            // repository read the first one's answer as its own.
            pass: $mode.$slot,
        );

        $outcome = $this->dispatch($spec, $this->credentialFor($repository, $build), $waitSeconds);

        if (! $outcome->succeeded()) {
            /*
             * 🛑 §8.4.11: exit 64 is the fetcher saying sparse checkout was
             * requested and narrowed nothing — "MUST fail loudly rather than
             * silently falling back to a full clone". Classed `config`
             * rather than `source`, because the patterns came from the
             * author's file and the author is who can fix it.
             */
            if ($outcome->exitCode === 64) {
                throw BuildFailure::of(
                    FailureClass::Config,
                    ConfigRejection::SparseCheckoutFailed->value,
                    Stage::Fetch,
                    $outcome->exitCode,
                );
            }

            throw BuildFailure::of(
                FailureClass::tryFrom((string) $outcome->failureClass) ?? FailureClass::Source,
                $outcome->failureReason ?? 'clone_failed',
                Stage::Fetch,
                $outcome->exitCode,
            );
        }

        /*
         * 🛑 RM-97 (S2-07): a fetch that succeeded but left no readable record
         * of what it checked out stops the build here. The runner reads that
         * record as "no facts" when it is missing, too large or not JSON, and
         * every later check treats a missing fact as an absent one. So
         * §8.5.1's pin check below would pass, and §8.4.1's configuration
         * file would read as "none", for a build whose fetch said neither.
         * The commit is the one fact every pass writes, so its absence is
         * the test.
         */
        if (! is_string($outcome->facts['commit_sha'] ?? null)) {
            throw BuildFailure::of(FailureClass::Infra, 'fetch_result_unreadable', Stage::Fetch);
        }

        return $outcome;
    }

    /**
     * ADR 0010 / §18.14's "filter honoured" flag, and §8.5.1's pin check.
     *
     * 🛑 The SHA the fetcher actually checked out is compared against the one
     * `plan` pinned. They can differ — the branch moved between the
     * advertisement and the clone, which is an ordinary race on an active
     * repository — and a build that silently used a different commit from the
     * one its plan digest describes would make the digest a lie.
     */
    private function recordFetchFacts(Build $build, RunOutcome $outcome, string $plannedSha): void
    {
        /*
         * 🛑 Matched on the commit, not "the first row". A `mount`-mode
         * build has one `build_sources` row and the two are the same; a
         * §8.7.12 composed build has one per contributing repository, and
         * writing every fetch's facts onto the first would make §18.14's
         * `filter_honoured` — the flag that catches a provider silently
         * ignoring a partial clone — a statement about whichever source
         * happened to be fetched last.
         */
        $source = BuildSource::query()
            ->where('build_id', $build->id)
            ->where('commit_sha', $plannedSha)
            ->first() ?? BuildSource::query()->where('build_id', $build->id)->first();

        if (! $source instanceof BuildSource) {
            return;
        }

        $facts = $outcome->facts;

        $source->forceFill([
            'filter_honoured' => isset($facts['filter_honoured']) ? (bool) $facts['filter_honoured'] : null,
            'partial_clone_filter' => is_string($facts['partial_clone_filter'] ?? null) ? $facts['partial_clone_filter'] : null,
            'shallow' => isset($facts['shallow']) ? (bool) $facts['shallow'] : null,
            'worktree_files' => is_int($facts['worktree_files'] ?? null) ? $facts['worktree_files'] : null,
            'fetched_bytes' => is_int($facts['fetched_bytes'] ?? null) ? $facts['fetched_bytes'] : null,
        ])->save();

        $actual = is_string($facts['commit_sha'] ?? null) ? $facts['commit_sha'] : null;

        if ($actual !== null && $actual !== $plannedSha) {
            throw BuildFailure::of(FailureClass::Source, 'ref_moved_during_fetch', Stage::Fetch);
        }
    }

    /**
     * §8.4.9's configuration read, outside any sandbox and under hard caps.
     *
     * > "The system MUST parse configuration **outside any sandbox** under
     * > hard caps: ≤256 KiB, nesting depth ≤32, YAML aliases disabled, single
     * > document, validated against a published JSON Schema."
     *
     * 🛑 **This method runs in the worker, which holds the database
     * credentials and the `APP_KEY`, and that is the specified place.**
     * {@see Stage::executesRepositoryCode()} answers false for this stage:
     * a YAML parser is not an execution engine, and the caps are what make
     * the statement true rather than hopeful — {@see YamlGate}
     * refuses the bytes before {@see ConfigParser} builds anything from them.
     *
     * Returns the resolved §11.4 toolchain, because every stage after this
     * one is a function of it.
     *
     * @throws BuildFailure
     */
    private function validateConfig(
        Build $build,
        RunOutcome $fetch,
        BuildPlan $plan,
        Repository $repository,
    ): ToolchainPlan {
        $digest = is_string($fetch->facts['config_digest'] ?? null)
            ? $fetch->facts['config_digest']
            : hash('sha256', '');

        /*
         * 🛑 The plan digest is **re-stored** here, now that the config
         * digest exists. §8.5.2's formula includes `config_digest`, and the
         * digest written at `plan` could not have — the configuration file
         * lives in the repository at a commit that had not been fetched yet.
         *
         * Without this the stored digest is a different number from the one
         * {@see isUnchanged()} computes for an identical later trigger, so
         * the short-circuit never fires and every rebuild of unchanged
         * inputs runs a container. Found by the test that asserts a second
         * trigger is `unchanged`, which is the only way this was ever going
         * to show up: the first build looks perfect either way.
         */
        $complete = new BuildPlan(
            versionId: $plan->versionId,
            sources: $plan->sources,
            configDigest: $digest,
            envDigest: $plan->envDigest,
            pipelineVersion: $plan->pipelineVersion,
        );

        $build->forceFill([
            'config_digest' => $digest,
            'plan_digest' => $complete->digestBytes(),
        ])->save();

        try {
            return $this->resolveToolchain($build, $fetch, $plan, $repository);
        } catch (ConfigRefused $refused) {
            /*
             * 🛑 The author reads the sentence, the operator's alert reads
             * the identifier, and neither reads the other's. `userMessage()`
             * appends the offending key — a key, never a value, because the
             * message goes into a log whose redaction has not yet seen this
             * file (see {@see ConfigRefused}).
             */
            $this->narrate($refused->userMessage());

            throw BuildFailure::of(
                FailureClass::Config,
                $refused->rejection->value,
                Stage::ValidateConfig,
            );
        }
    }

    /**
     * The §8.4 file, the §11.4 preset and the two scripts.
     *
     * @throws ConfigRefused
     */
    private function resolveToolchain(
        Build $build,
        RunOutcome $fetch,
        BuildPlan $plan,
        Repository $repository,
    ): ToolchainPlan {
        if (($fetch->facts['config_oversize'] ?? null) === true) {
            // The fetcher refused to read it, so there are no bytes to
            // refuse here; the cap is §8.4.9's and the identifier is the
            // same one `YamlGate` would have produced.
            throw ConfigRefused::of(ConfigRejection::TooLarge, 'over '.ConfigRejection::MAX_BYTES.' bytes');
        }

        $bytes = $fetch->configBytes();
        $filename = is_string($fetch->facts['config_file'] ?? null) ? $fetch->facts['config_file'] : '';

        $config = $bytes === null || $filename === ''
            ? DocupConfig::absent()
            : ConfigParser::parse($bytes, $filename);

        if ($config->isPresent()) {
            $this->narrate('configuration: '.$filename
                .(ConfigDiscovery::isCompatibilityName($filename) ? ' (Read the Docs compatibility name, §20.5)' : ''));
        }

        /*
         * 🛑 §8.5.14: images are pre-baked and a build container has no
         * capabilities and a read-only root, so `build.apt_packages` cannot
         * be installed by anybody. Said at the TOP of the log rather than
         * left for the generator to fail over a missing binary thirty
         * seconds later — §8.4.2 preserves the key for compatibility, and
         * refusing the build outright would reject a great many repositories
         * that list packages they do not actually need.
         */
        $this->uninstalledPackages = $config->aptPackages();

        if ($this->uninstalledPackages !== []) {
            $this->narrate(
                'build.apt_packages is accepted but NOT installed: build images are pre-baked (§8.5.14) '
                .'and run with no capabilities, so no package manager can run inside one. Listed: '
                .implode(', ', $this->uninstalledPackages),
            );
        }

        $component = $build->component;

        $toolchain = ToolchainPlan::resolve(
            config: $config,
            sourcePath: $plan->sources[0]['source_path'],
            presentFiles: $this->filesFrom($fetch),
            // §8.4.7: placed in the configuration's directory by the plan,
            // which is the only side that knows where the configuration is.
            htmlContext: HtmlContext::fromCloneUrl($repository->clone_url, $plan->sources[0]['ref'], $repository->provider),
            semantics: ShellSemantics::fromStored($component?->shell_semantics),
        );

        /*
         * RM-369: `build.os` and `build.tools` are §8.4.2's Read the Docs
         * keys, accepted so a repository that carries them still builds, and
         * they choose nothing: the toolchain's pre-baked image does (§8.5.14).
         * Said in the log, so an author who pinned `python: "3.12"` is not
         * left to discover that it was not what ran.
         */
        $tools = $config->tools();

        if ($config->os() !== null || $tools !== []) {
            $listed = array_filter([
                $config->os() !== null ? 'os '.$config->os() : null,
                ...array_map(static fn (string $tool, string $version): string => $tool.' '.$version, array_keys($tools), $tools),
            ]);

            $this->narrate(
                'build.os and build.tools are accepted for Read the Docs compatibility and do NOT choose what '
                .'this build runs on: the '.$toolchain->preset->name.' toolchain\'s own image does (§8.5.14). Listed: '
                .implode(', ', $listed),
            );
        }

        $this->narrate('toolchain: '.$toolchain->preset->name
            .($config->declaredToolchain() === null && ! $config->hasCommands()
                ? ' (inferred from the checkout; name it with `toolchain: '.$toolchain->preset->key.'` to be explicit)'
                : '')
            .($toolchain->semantics === ShellSemantics::Legacy
                ? ' — 🛑 legacy shell semantics: a failing command will NOT fail the build (§8.4.10)'
                : ''));

        $this->recordDeclaredNavigation($build, $config);
        $this->recordSearchConfiguration($build, $config);
        app(MountSuggestions::class)->record($build, $config);

        return $toolchain;
    }

    /**
     * §8.7.6's first nav source: the repository's own `nav:` declaration.
     *
     * > "lifted from `.docup.yaml` `nav:` or the generator's own output"
     *
     * Stored on the build row because this is the only place in the system
     * that holds the parsed configuration — §8.4.9 puts the parse in the
     * worker, outside any sandbox, and the generator never sees the result.
     * The alternative sources land in the artifact at `nav/nav.json`,
     * written by the preset inside the sandbox; the composition planner
     * prefers this one, which is what makes §8.7.6's "or" an ordering.
     *
     * 🛑 Stored **raw**, exactly as the author wrote it. Normalising here
     * would put the trust boundary in two places, and
     * {@see NavFragment} is the one that reads
     * both sources.
     */
    private function recordDeclaredNavigation(Build $build, DocupConfig $config): void
    {
        $nav = $config->nav();

        if ($nav === []) {
            return;
        }

        $build->forceFill(['nav_json' => $nav])->save();

        $this->narrate('navigation: '.count($nav).' top-level entries declared in `nav:` (§8.7.6)');
    }

    /**
     * 🛑 §8.16.3's `search.ranking` and `search.ignore`, recorded for the
     * indexer.
     *
     * §8.4.2 lists `search.{ranking,ignore}` among the keys a
     * `.readthedocs.yaml` carries verbatim, and §8.16.3 makes them the source
     * of the "−10…+10 per-page rank" and the exclusion list. The indexer
     * runs long after this build — on a schedule, or when another project
     * mounts the same component — so it cannot ask the repository: §8.19.6's
     * direct uploads have none, and a branch that has moved on would silently
     * change a published build's ranking without a rebuild.
     *
     * So it is recorded here, beside the navigation, for the same reason and in
     * the same shape.
     *
     * 🛑 Stored **raw**. {@see SearchRanking} is the one place
     * that interprets it and it treats the value as hostile — the patterns came
     * out of a repository. Normalising half of it here would put the trust
     * boundary in two places, which is exactly what
     * {@see self::recordDeclaredNavigation()} refuses to do with `nav:`.
     */
    private function recordSearchConfiguration(Build $build, DocupConfig $config): void
    {
        $search = $config->search();

        if ($search === []) {
            return;
        }

        $build->forceFill(['search_config' => $search])->save();

        $this->narrate('search: `search:` configuration recorded for the index (§8.16.3)');
    }

    /**
     * The shallow file list the fetcher reported, for preset detection.
     *
     * @return list<string>
     */
    private function filesFrom(RunOutcome $fetch): array
    {
        $files = [];

        foreach (is_array($fetch->facts['files'] ?? null) ? $fetch->facts['files'] : [] as $file) {
            if (is_string($file)) {
                $files[] = $file;
            }
        }

        return $files;
    }

    /**
     * §8.5.19's digest for this build.
     *
     * 🛑 The repository is not an input — it is the lookup scope, and
     * {@see FragmentDigest} explains why that
     * distinction is kept visible rather than folded into a hash.
     */
    private function fragmentFor(
        BuildPlan $plan,
        ToolchainPlan $toolchain,
        ComponentEnvironment $variables,
    ): FragmentDigest {
        $image = BuildConfig::map('images')[$toolchain->preset->image] ?? [];
        $imageDigest = is_array($image) && is_string($image['digest'] ?? null) ? $image['digest'] : null;

        return new FragmentDigest(
            sourceDigest: FragmentDigest::sourceDigestFor(
                $plan->sources[0]['commit_sha'],
                $plan->sources[0]['source_path'],
                $plan->sources[0]['ref'],
            ),
            envDigest: FragmentDigest::envDigestFor(
                $toolchain->preset->image,
                $imageDigest,
                $toolchain->preset->key,
            ),
            configDigest: FragmentDigest::configDigestFor(
                $toolchain->config->digest,
                $toolchain->semantics->value,
                'agnostic',
                $toolchain->configuration,
            ),
            publicEnv: $variables->public,

            /*
             * 🛑 §8.7.11's prefix, taken from the environment that was
             * actually resolved for this build — the same value the
             * container sees and the same one §8.7.9's content key uses.
             *
             * Reading it from `$this->baseEnvironment` rather than
             * recomputing it is the point: three places deciding whether
             * a prefix applies is two chances for the digest to describe a
             * build that did not happen.
             */
            basePath: $this->baseEnvironment?->basePath,
        );
    }

    /**
     * §8.5.6's `environment` stage: install what the build needs.
     *
     * 🛑 Skipped rather than run empty when there is nothing to install.
     * `skipped.toolchain_prebaked` is the honest record: a preset with no
     * install step and a repository with no `python.install` and no hooks
     * has nothing to install, and a container
     * started to run `true` is a second of every build spent proving it.
     *
     * @param  array<string, BuildStep>  $steps
     */
    private function runEnvironmentStage(
        StepRecorder $recorder,
        array $steps,
        Build $build,
        ToolchainPlan $toolchain,
        ComponentEnvironment $variables,
        ?int $waitSeconds,
    ): void {
        $script = $toolchain->environmentScript();

        if ($script === null) {
            $recorder->skip($steps[Stage::Environment->value], 'skipped.nothing_to_install');

            return;
        }

        $this->stage($recorder, $steps, Stage::Environment, fn (): RunOutcome => $this->environment(
            $build,
            $toolchain,
            $variables,
            $script,
            $waitSeconds,
        ));
    }

    /** The install, with the §8.5.9 allowlist and no credentials. */
    private function environment(
        Build $build,
        ToolchainPlan $toolchain,
        ComponentEnvironment $variables,
        string $script,
        ?int $waitSeconds,
    ): RunOutcome {
        $buildId = bin2hex($build->id);

        /*
         * 🛑 §8.5.10's egress downgrade, read per stage from the one
         * predicate rather than from `from_fork` here and something else
         * elsewhere. {@see BuildRequest::untrustedSource()}
         */
        $untrusted = $build->buildRequest?->untrustedSource() === true;

        $spec = new RunSpecification(
            buildId: $buildId,
            stage: Stage::Environment,
            imageKey: $toolchain->preset->image,
            command: [],
            environment: array_merge(
                $this->containerEnvironment($toolchain),
                $variables->forStage(Stage::Environment),
            ),
            volume: BuildConfig::string('volume_prefix', 'docup-build-').$buildId,
            workdir: $toolchain->sourceDir,
            timeoutSeconds: Stage::Environment->timeoutSeconds(),
            egress: $this->policy->egressFor(Stage::Environment, $untrusted),
            script: $script,
            shell: $toolchain->semantics->shell(),
        );

        $outcome = $this->dispatch($spec, null, $waitSeconds);

        if (! $outcome->succeeded()) {
            throw BuildFailure::of(
                FailureClass::tryFrom((string) $outcome->failureClass) ?? FailureClass::User,
                $outcome->failureReason ?? 'dependency_install_failed',
                Stage::Environment,
                $outcome->exitCode,
            );
        }

        return $outcome;
    }

    /**
     * §8.4.6's scoped variables plus §8.4.7's `html_context`, for a container.
     *
     * @return array<string, string>
     */
    private function containerEnvironment(ToolchainPlan $toolchain): array
    {
        $base = $this->baseEnvironment ?? throw new \LogicException(
            'the build environment is resolved in run(), before any container stage',
        );

        return array_merge($base->forContainer(), $toolchain->environment());
    }

    /**
     * §8.4.6's scoped variables for this build, resolved once.
     *
     * 🛑 The clone URL is stripped of userinfo before it goes anywhere near
     * a container. `READTHEDOCS_GIT_CLONE_URL` is read by `conf.py` files
     * and printed into build logs, and an operator's `https://x:TOKEN@host/…`
     * remote would be in both.
     *
     * @throws BuildFailure when the component asks for `project_bound` (§8.4.12)
     */
    private function resolveBaseEnvironment(
        Component $component,
        Repository $repository,
        BuildPlan $plan,
        ?string $basePath = null,
    ): void {
        $this->baseEnvironment = new BuildEnvironment(
            productionDomain: is_string(config('docup.origins.docs')) ? config('docup.origins.docs') : '',
            componentKey: $component->key,
            cloneUrl: self::withoutUserinfo($repository->clone_url),
            refIdentifier: $plan->sources[0]['ref'],
            commitSha: $plan->sources[0]['commit_sha'],
            versionLabel: $plan->sources[0]['ref'],

            /*
             * 🛑 §8.7.11's `$DOCUP_BASE_PATH`, from the build's own row,
             * which was written beside the content key from one function.
             *
             * One function for both, because the two must agree exactly: a
             * build that saw the address and did not put it in the key would
             * be shared across mounts it cannot serve, and a build that put
             * it in the key and did not export it would be unshared for no
             * benefit. {@see BuildIdentity::settle()} corrects both together
             * once the generator is known.
             */
            basePath: $basePath,
        );

        /*
         * 🛑 §8.4.12's `project_bound` is not implemented, so a component
         * that asks for it is refused here, at Plan, before anything runs
         * (RM-270). The digest above is computed as `agnostic` and the
         * container gets only the agnostic variables, so building it anyway
         * would hand the author a site built without the four project
         * variables they asked for, and say nothing (§4.3/1). No write path
         * sets the column today; this is the guard for the day one does.
         */
        if ($component->build_context_mode === 'project_bound') {
            $this->narrate(
                'This component asks for build_context_mode: project_bound, which this '
                .'installation does not support (§8.4.12). Set it back to agnostic: '
                .'the canonical URL that mode exists for is sent when each page is served.',
            );

            throw BuildFailure::of(FailureClass::Config, 'project_bound_unavailable', Stage::Plan);
        }
    }

    /** `https://user:pass@host/x` becomes `https://host/x`. */
    private static function withoutUserinfo(string $url): string
    {
        return (string) preg_replace('#^([a-z][a-z0-9+.-]*://)[^/@]*@#i', '$1', $url);
    }

    /**
     * Rebuild a cached fragment's tree into an archive the §8.19.6 path can
     * ingest.
     *
     * 🛑 Through `PublishSource`, not around it. §8.19.6: "The built-in
     * runner MUST be implemented as the **first consumer** of this path, not
     * a privileged special case." A cache hit that wrote into the store
     * directly would be exactly the second, privileged route that
     * requirement exists to forbid — and it would skip the §8.8.2
     * validations and the §8.4.5 contract check with it.
     */
    private function rehydrate(Build $cached, string $buildHex): string
    {
        $store = app(ArtifactStore::class);

        // The RAW 16 bytes, not the hex. `prefixFor()` renders canonical
        // UUID text and is ADR 0006's presentation boundary; handing it hex
        // throws rather than producing a wrong key, which is the right way
        // round but still a thing to get right at the call site.
        $prefix = $store->prefixFor($cached->id);

        /*
         * 🛑 Every format, by {@see StoredTree}'s rule (RM-552): `html/` alone
         * published the site without its downloads, navigation and API
         * references, and failed outright on the API reference pages DocUp
         * had written. One file at a time (RM-551).
         */
        $copied = StoredTree::keys($store, $prefix, $cached->openapi_index_generated === true);

        if ($copied === []) {
            throw BuildFailure::of(FailureClass::Infra, 'fragment_artifacts_missing', Stage::Collect);
        }

        $path = $this->spool->output($buildHex.'-build');

        /*
         * 🛑 A failure here ends the build like any other (RM-550). This runs
         * outside a stage, and run() catches only BuildFailure, so anything
         * else left the build `running` and every later build of the version
         * refused by the in-flight index.
         */
        try {
            TarArchiveWriter::write($path, StoredTree::contents($store, $copied));
        } catch (BuildFailure $failure) {
            throw $failure;
        } catch (\Throwable $failure) {
            throw BuildFailure::of(FailureClass::Infra, 'fragment_rehydrate_failed', Stage::Collect);
        }

        $this->narrate('reused '.count($copied).' files from the cached fragment');

        return $path;
    }

    /** The generator, with no network and no credentials. */
    private function build(
        Build $build,
        Component $component,
        Repository $repository,
        BuildPlan $plan,
        ToolchainPlan $toolchain,
        ComponentEnvironment $variables,
        ?int $waitSeconds,
    ): RunOutcome {
        $buildId = bin2hex($build->id);

        /*
         * 🛑 §8.5.10's egress downgrade, read per stage from the one
         * predicate rather than from `from_fork` here and something else
         * elsewhere. {@see BuildRequest::untrustedSource()}
         */
        $untrusted = $build->buildRequest?->untrustedSource() === true;

        $spec = new RunSpecification(
            buildId: $buildId,
            stage: Stage::Build,

            /*
             * 🛑 Still a KEY into §8.5.14's allowlist, and still never a
             * reference. The preset chooses, and `ToolchainPresets` only loads
             * from the shipped directory — so "a new generator is a data file" (§11.4) has
             * not become "a new image is a YAML value".
             */
            imageKey: $toolchain->preset->image,

            // Empty: the commands are in the script file the runner writes.
            command: [],

            // 🛑 §8.7.10: the project scope is absent, not empty.
            environment: array_merge(
                $this->containerEnvironment($toolchain),
                $variables->forStage(Stage::Build),
            ),
            volume: BuildConfig::string('volume_prefix', 'docup-build-').$buildId,
            workdir: $toolchain->sourceDir,
            timeoutSeconds: Stage::Build->timeoutSeconds(),

            /*
             * §8.5.9's allowlist: the generator gets the egress mode the
             * operator declared, and `none` remains a supported — stricter —
             * choice.
             */
            egress: $this->policy->egressFor(Stage::Build, $untrusted),
            exportPath: BuildEnvironment::OUTPUT_PATH,
            releaseWorkspace: true,
            script: $toolchain->buildScript(),
            shell: $toolchain->semantics->shell(),
        );

        $outcome = $this->dispatch($spec, null, $waitSeconds);

        if (! $outcome->succeeded()) {
            throw BuildFailure::of(
                FailureClass::tryFrom((string) $outcome->failureClass) ?? FailureClass::User,
                $outcome->failureReason ?? 'build_command_failed',
                Stage::Build,
                $outcome->exitCode,
            );
        }

        return $outcome;
    }

    /** §8.19.6: the runner publishes through the upload path, not beside it. */
    private function publish(
        Build $build,
        ProjectVersion $version,
        string $archive,
        BuildRequest $request,
        BuildPlan $plan,
        string $imageKey,
    ): PublishOutcome {
        /*
         * 🛑 The image that ran (RM-548, §8.5.24): every build's provenance
         * named the MkDocs image, so an auditor searching for a compromised
         * image's digest missed every build it made and found the wrong ones.
         */
        $image = BuildConfig::map('images')[$imageKey] ?? [];

        $source = new RunnerArtifact(
            archivePath: $archive,
            version: $version,
            actorId: $request->requester(),
            provenance: [
                ...$plan->toArray(),
                'image' => [
                    'key' => $imageKey,
                    'reference' => is_array($image) && is_string($image['reference'] ?? null) ? $image['reference'] : '',
                    'digest' => is_array($image) && is_string($image['digest'] ?? null) && $image['digest'] !== '' ? $image['digest'] : null,
                ],
            ],
            // `api` is a token, which a pipeline holds; only the dashboard is a person.
            deliberate: $request->isDeliberate(),
        );

        try {
            return $this->publisher->publishFrom($source, $build);
        } catch (IngestRejected $rejected) {
            /*
             * 🛑 The ingest's own code, not `infra.unexpected_error` (RM-570,
             * §8.5.15). No index.html, two PDF files or a full quota is the
             * author's to fix, and the code and its sentence are what tell
             * them how; reported as DocUp's own fault, the log said nothing
             * and no mail was sent.
             */
            $this->narrate('store: '.$rejected->getMessage());
            [$class, $reason] = explode('.', $rejected->rejection->value, 2) + [1 => 'refused'];

            throw BuildFailure::of(FailureClass::tryFrom($class) ?? FailureClass::Contract, $reason, Stage::Store);
        } catch (CompositionRefused $refused) {
            // In the log because it names the components and the path, which no identifier can.
            $this->narrate('publish: '.$refused->getMessage());

            if ($refused->rejection === CompositionRejection::RequiredMountUnresolved) {
                /*
                 * 🛑 Kept, not failed (RM-455). A site of two components is two
                 * builds, and whichever ends first finds the other missing.
                 * Failing it threw its files away, so the second then found the
                 * first one missing, and the site was never published at all.
                 */
                return new PublishOutcome(
                    published: false,
                    build: $build,
                    manifest: null,
                    previousManifestId: $version->published_manifest_id,
                    awaitingComponent: true,
                );
            }

            throw BuildFailure::of(FailureClass::Conflict, 'composition_refused', Stage::Store);
        }
    }

    /**
     * Submit to the runner and wait.
     *
     * 🛑 The runner is a separate process with no database, so "wait" is a
     * poll of the spool rather than anything cleverer. The lease on the step
     * row is what makes the wait safe: if this worker dies while waiting, the
     * step is reclaimed rather than left running for ever.
     */
    private function dispatch(RunSpecification $spec, ?string $credential, ?int $waitSeconds): RunOutcome
    {
        /*
         * 🛑 The channel is opened before the job is published, and closed
         * however this method leaves. A runner that claimed the job first
         * would find no socket and fetch anonymously — for a private
         * repository that is an authentication failure reported as a
         * missing ref, which is the least useful true thing we could say.
         */
        // A retry's job starts clean: the last attempt's answer is still there (RM-571).
        if ($this->attempt > 1) {
            $this->spool->discard($this->spool->jobId($spec));
        }

        $channel = $credential === null
            ? null
            : $this->spool->openCredentialChannel($this->spool->jobId($spec), $credential);

        try {
            $jobId = $this->spool->submit($spec);
            $deadline = microtime(true) + ($waitSeconds ?? ($spec->timeoutSeconds + Stage::ANSWER_GRACE_SECONDS));
            $ingested = 0;

            while (microtime(true) < $deadline) {
                /*
                 * The credential hand-over rides in the loop that was
                 * already here. `serveOnce()` is a non-blocking accept, so
                 * this costs one syscall per tick and cannot stall the
                 * wait — which is the whole reason a unix socket works
                 * where §8.5.7's FIFO deadlocked (see `CredentialChannel`).
                 */
                $channel?->serveOnce();

                /*
                 * 🛑 §8.5.21's "stream build logs line by line", from this
                 * side. The runner appends to a file in the spool as it
                 * reads the container; this pulls whatever is new, redacts
                 * it against the FULL secret list — which only this side
                 * has — and appends it to the log an API will serve. Five
                 * times a second, in the loop that was already waiting.
                 */
                $ingested = $this->ingestLiveLog($jobId, $ingested);

                $this->relayCancellation($jobId);

                if ($this->lease?->keep() === false) {
                    // Given up for lost, and perhaps being built again. Two of us must not go on (§10.3).
                    $this->spool->requestCancel($jobId);

                    throw BuildFailure::of(FailureClass::Infra, 'runner_lost', $spec->stage);
                }

                $result = $this->spool->readResult($jobId);

                if ($result !== null) {
                    $this->ingestLiveLog($jobId, $ingested);

                    return $result;
                }

                usleep(200_000);
            }
        } finally {
            $channel?->close();
        }

        throw BuildFailure::of(FailureClass::Infra, 'runner_did_not_answer', $spec->stage);
    }

    /**
     * Pull new lines out of the runner's live file into the build log.
     *
     * 🛑 **Redaction happens on this side of the spool**, because this is
     * the side that knows every secret (§8.5.21: "before persistence or
     * broadcast"). The runner scrubs the one credential it was handed;
     * everything else — a component's environment secret, a token the
     * vault opened for another stage — is known only here.
     *
     * Returns how many of the runner's lines have been consumed, so the
     * next pass starts where this one stopped. Counting the runner's own
     * sequence rather than a byte offset means a partially written final
     * line is simply skipped and picked up whole next time.
     */
    private function ingestLiveLog(string $jobId, int $consumed): int
    {
        if (! $this->log instanceof BuildLog) {
            return $consumed;
        }

        $handle = @fopen($this->spool->liveLog($jobId), 'rb');

        if ($handle === false) {
            return $consumed;
        }

        $appended = false;

        try {
            while (($raw = fgets($handle)) !== false) {
                $line = LogLine::decode($raw);

                if ($line === null || $line->seq <= $consumed) {
                    continue;
                }

                $this->log->append($line->text, $line->stream);
                $consumed = $line->seq;
                $appended = true;
            }
        } finally {
            fclose($handle);
        }

        /*
         * 🛑 §8.5.22's optional WebSocket profile, broadcast ONCE PER
         * TICK rather than once per line. A chatty build produces tens of
         * thousands of lines and a listener needs to know that there is
         * more, not how much — and an event per line would make the
         * optional profile the most expensive thing in the pipeline.
         *
         * Under the default `null` connection the event says it has
         * nowhere to go and nothing is queued or sent, which is what keeps
         * the profile optional (§19/22, RM-791 B13-19).
         */
        if ($appended && $this->running instanceof Build) {
            BuildLogAppended::dispatch(
                bin2hex($this->running->id),
                $this->log->lineCount() + 1,
                false,
            );
        }

        return $consumed;
    }

    /**
     * §8.5.23: carry a cancellation request across to the runner.
     *
     * 🛑 The worker is the only process that can see both halves — the
     * `builds` row a dashboard wrote to and the spool the runner reads —
     * so the relay belongs here. It is one indexed read per 200 ms tick
     * against a row already in memory's reach, which is the price of
     * "within 5 seconds" without giving the runner a database.
     */
    private function relayCancellation(string $jobId): void
    {
        if (! $this->running instanceof Build || $this->spool->cancelRequested($jobId)) {
            return;
        }

        $requested = DB::table('builds')->where('id', $this->running->id)->value('cancel_requested_at');

        if ($requested !== null) {
            $this->spool->requestCancel($jobId);
            $this->narrate('cancellation requested — stopping the container');
        }
    }

    /**
     * §8.5.5's admission, and §8.22.11's audit of an unsandboxed run.
     *
     * 🛑 The build arrives `queued` (RM-565) and waits here until the
     * dispatcher has room for it at the installation and organisation
     * ceilings and it is next in the profile's order; then, and only then, it
     * is `running`. While it waits it keeps its step's lease and listens for a
     * cancel. A slot frees at least once in the longest build, so a build that
     * waits longer than that is told so rather than waiting for ever.
     *
     * @throws BuildFailure when it waited longer than any build runs, or was cancelled while it waited
     */
    private function admit(Build $build): void
    {
        // The pause is here, where the strict preset allows a wait (tests/Arch/PresetsTest.php).
        $this->dispatcher->await($build, function (): void {
            $this->lease?->keep();
            usleep(1_000_000);
        }, $this->narrate(...));

        /*
         * 🛑 §8.5.11's "writes an audit event", recorded per BUILD rather
         * than per boot. A boot event would be written once by whoever
         * restarted the service and never again; what an auditor actually
         * needs to answer later is "which builds ran with the kernel shared
         * and the network open", and that is one row per build.
         */
        if ($this->policy->requiresUnsandboxedAudit()) {
            Audit::record(
                action: 'build.admitted_unsandboxed',
                actorType: ActorType::System,
                organisationId: $build->organisation_id,
                subjectType: 'build',
                subjectId: $build->id,
                payload: [
                    'isolation' => $this->policy->isolation,
                    'egress' => $this->policy->egress->value,
                    'flag' => 'DOCUP_ACKNOWLEDGE_UNSANDBOXED',
                ],
            );
        }
    }

    /**
     * The credential-helper body for a private repository, or null.
     *
     * 🛑 Opened here and handed straight to the spool's FIFO. It is never
     * assigned to a property, never logged, and never written to a file by
     * this process — §8.5.7's "never argv, never the remote URL, never the
     * environment" plus the obvious fourth, never at rest.
     */
    private function credentialFor(Repository $repository, Build $build): ?string
    {
        /*
         * 🛑 §8.5.10, as the second of two independent controls: "Fork and
         * pull-request builds MUST receive **no secrets at all**."
         *
         * `run()` already refuses a fork build the project has not opted
         * in to. This one applies to the builds that WERE opted in to —
         * a project may accept fork builds and still never hand a fork's
         * code the organisation's git credential, which is the whole point
         * of the opt-in being survivable. Two controls rather than one,
         * because the refusal and the withholding fail differently and
         * neither should be the only thing standing there.
         *
         * 🛑 **And pull-request builds, which this missed.** The test was
         * `from_fork`, so a pull request opened from a branch of the
         * repository itself passed it and was handed the credential — the
         * majority of pull requests, in a check whose own comment quoted
         * the requirement that covers them. {@see BuildRequest::untrustedSource()}
         * is now the one definition of what §8.5.10 means by "fork and
         * pull-request".
         */
        if ($build->buildRequest?->untrustedSource() === true) {
            return null;
        }

        return $this->logins->for($repository)?->helperAnswer();
    }

    /**
     * The login the plan reads a repository's refs with, or null.
     *
     * 🛑 §8.5.10 again, and one rule for the whole build: what
     * {@see credentialFor()} withholds from the fetch is not used here either.
     */
    private function planningLogin(Repository $repository, BuildRequest $request): ?GitLogin
    {
        return $request->untrustedSource() ? null : $this->logins->for($repository);
    }

    /**
     * 🛑 §8.5.1, §8.6: the ref a source is built from, pinned to its commit.
     *
     * RM-406: this used to answer the repository's default branch for every
     * version, so a version made from the tag `v1.0`, a `2.x` maintenance
     * branch and the preview of a pull request all served `main`. The order
     * below is the fix, and each step says in the build log why it won:
     *
     *  1. The mount's own selector, where it names something to build:
     *     `pinned_commit` (§8.20.1's preview head), `pinned_ref` or
     *     `track_branch` (§8.7.5). The other selectors choose among builds
     *     that already exist, and say nothing about what to fetch.
     *  2. The version's own ref, for its primary source: the branch or tag
     *     {@see RefSync} made the version from.
     *  3. For another repository's component, the same name when that
     *     repository has it (a release tagged across repositories), and
     *     otherwise
     *  4. the repository's default branch, which is also what a version with
     *     no ref of its own (`latest`) has always been built from.
     *
     * @return array{ref: string, sha: string}
     *
     * @throws BuildFailure when the ref cannot be resolved, or a pinned
     *                      commit is not the one its ref now names
     */
    private function pin(ProjectVersion $version, Component $component, bool $primary, Repository $repository, ?GitLogin $login): array
    {
        $mount = ComponentMount::query()
            ->where('project_version_id', $version->id)
            ->where('component_id', $component->id)
            ->first();

        // A mount-mode build of one component of several is that mount's, primary or not.
        $primary = $mount instanceof ComponentMount ? $mount->is_primary === true : $primary;
        $selector = $mount instanceof ComponentMount ? SelectorKind::tryFrom($mount->selector_kind) : null;
        $value = $mount instanceof ComponentMount && is_string($mount->selector_value) && $mount->selector_value !== ''
            ? $mount->selector_value
            : null;
        $own = is_string($version->ref_name) && $version->ref_name !== '' ? $version->ref_name : null;

        if ($selector === SelectorKind::PinnedCommit && $value !== null) {
            return $this->pinCommit($component, $repository, VersionPreview::pullRequestRefOf($version) ?? $own, strtolower($value), $login);
        }

        if (($selector === SelectorKind::PinnedRef || $selector === SelectorKind::TrackBranch) && $value !== null) {
            return $this->pinned($component, $repository, $value, 'the mount\'s '.$selector->value, $login);
        }

        // 🛑 A preview's other mounts follow its base, not the pull request's branch (RM-604).
        $own = $version->kind === 'preview' ? VersionPreview::baseRefOf($version) ?? $own : $own;

        if ($own !== null && $primary) {
            return $this->pinned($component, $repository, $own, 'the version\'s own '.($version->ref_kind ?? 'ref'), $login);
        }

        if ($own !== null && $this->refs->has($repository->clone_url, $own, $login)) {
            return $this->pinned($component, $repository, $own, 'the version\'s ref, which this repository also has', $login);
        }

        $default = is_string($repository->default_branch) && $repository->default_branch !== ''
            ? $repository->default_branch
            : $this->refs->defaultBranch($repository->clone_url, $login)
                ?? throw BuildFailure::of(FailureClass::Source, 'no_default_branch', Stage::Plan);

        return $this->pinned(
            $component,
            $repository,
            $default,
            $own === null ? 'the repository\'s default branch' : 'the repository\'s default branch, as it has no '.$own,
            $login,
        );
    }

    /**
     * A ref, resolved, with the line that says why it was chosen.
     *
     * @return array{ref: string, sha: string}
     *
     * @throws BuildFailure
     */
    private function pinned(Component $component, Repository $repository, string $ref, string $why, ?GitLogin $login): array
    {
        $sha = $this->refs->resolve($repository->clone_url, $ref, $login);
        $this->plannedFrom[] = sprintf('source: %s at %s (%s), commit %s', $component->key, $ref, $why, $sha);

        return ['ref' => $ref, 'sha' => $sha];
    }

    /**
     * 🛑 §8.20.1's preview: the pull request's head commit, and only that.
     *
     * The fetch clones by ref, so the commit is reached through one: the
     * provider's pull request ref where it keeps one, which holds a fork's
     * head too ({@see VersionPreview::pullRequestRefOf()}, RM-409), or else
     * the head branch. The commit that ref names now must be the one the
     * preview was pinned to. When it is not, the build
     * stops rather than building whatever the name means here, for the
     * reason {@see SelectorKind::PinnedCommit} gives: a fork's branch
     * called `develop` resolved in the base repository is the base's own
     * `develop`, which the contributor never wrote. A head that has simply
     * moved on is followed by the next push's own build.
     *
     * @return array{ref: string, sha: string}
     *
     * @throws BuildFailure
     */
    private function pinCommit(Component $component, Repository $repository, ?string $ref, string $commit, ?GitLogin $login): array
    {
        if ($ref === null) {
            throw BuildFailure::of(FailureClass::Source, 'pinned_commit_without_ref', Stage::Plan);
        }

        $pinned = $this->pinned($component, $repository, $ref, 'the pull request\'s head, pinned at '.$commit, $login);

        if (! str_starts_with($pinned['sha'], $commit)) {
            throw BuildFailure::of(FailureClass::Source, 'pinned_commit_not_at_ref', Stage::Plan);
        }

        return $pinned;
    }

    /**
     * 🛑 §8.7.12's `single_pass`: is this project composed at build time?
     *
     * Read from the project, which is where §10.4 puts it and is the harder
     * of the two to change later — a version-level policy would let `v1`
     * serve a composed site and `v2` a mounted one, which is two 404
     * chains, two cross-reference mechanisms and two provenance shapes in
     * one project.
     */
    private function isSinglePass(ProjectVersion $version): bool
    {
        return $version->project?->merge_policy === 'single_pass';
    }

    /**
     * §8.5.1's pin, for every contributing source at once.
     *
     * 🛑 **Every ref is pinned before any repository code executes**, which
     * is §8.5.1's whole sentence and is not weakened by there being several
     * of them. {@see BuildPlan} already sorts the pairs when it digests, so
     * two triggers that resolved the same sources in a different order
     * produce the same `plan_digest` and §8.5.2's short-circuit still
     * fires for a composed project.
     *
     * @param  list<SourceSlot>  $slots
     *
     * @throws BuildFailure
     */
    private function resolveComposedPlan(ProjectVersion $version, array $slots, BuildRequest $request): BuildPlan
    {
        $sources = [];
        $this->plannedFrom = [];

        foreach ($slots as $slot) {
            $login = $this->planningLogin($slot->repository, $request);
            ['ref' => $ref, 'sha' => $sha] = $this->pin($version, $slot->component, $slot->isPrimary, $slot->repository, $login);

            $sources[] = [
                'source_id' => $slot->source->id,
                'repository_id' => $slot->repository->id,
                'ref' => $ref,
                'commit_sha' => $sha,
                'source_path' => $slot->source->source_path,
            ];
        }

        return new BuildPlan(
            versionId: $version->id,
            sources: $sources,
            configDigest: '',
            envDigest: $this->envDigest(),
        );
    }

    private function componentFor(BuildRequest $request, ProjectVersion $version): ?Component
    {
        if (is_string($request->component_id)) {
            return Component::query()->find($request->component_id);
        }

        $mount = $version->mounts()->where('is_primary', true)->first();

        return $mount?->component;
    }

    /**
     * Run one stage under its step row.
     *
     * @template T
     *
     * @param  array<string, BuildStep>  $steps
     * @param  \Closure(): T  $work
     * @return T
     *
     * @throws BuildFailure
     */
    private function stage(StepRecorder $recorder, array $steps, Stage $stage, \Closure $work): mixed
    {
        $step = $steps[$stage->value];

        if ($recorder->claim($step) === null) {
            throw BuildFailure::of(FailureClass::Conflict, 'step_claimed_elsewhere', $stage);
        }

        $this->lease = new StepLease($recorder, $step);
        $this->narrate($stage->value.': started');

        try {
            $result = $this->attempts($stage, $work);
        } catch (BuildFailure $failure) {
            $recorder->fail($step, $failure);
            $this->narrate($stage->value.': '.$failure->identifier().' — '.$failure->userMessage());

            // RM-369: the failure an uninstalled system package causes is
            // the generator's, minutes after the line that said so.
            if ($stage === Stage::Build && $this->uninstalledPackages !== []) {
                $this->narrate(
                    'build: this build listed build.apt_packages ('.implode(', ', $this->uninstalledPackages)
                    .'), which DocUp does not install. If the build needs one of them, that may be why it failed.',
                );
            }

            throw $failure;
        } catch (\Throwable $unexpected) {
            $failure = BuildFailure::of(FailureClass::Infra, 'unexpected_error', $stage);
            $recorder->fail($step, $failure);

            logger()->error('build stage failed unexpectedly', [
                'stage' => $stage->value,
                // §8.5.21: the scrubber runs before anything is persisted.
                'error' => $this->redactor->scrub($unexpected->getMessage()),
            ]);

            throw $failure;
        }

        $recorder->succeed($step);
        $this->narrate($stage->value.': ok');

        return $result;
    }

    /**
     * §8.5.16: a stage's work, again where its failure was ours (RM-571).
     *
     * 🛑 Only an infrastructure failure, in a stage that may retry
     * ({@see BuildFailure::isRetryable()}), and only one whose job came back:
     * a runner that never answered may still be running it, and a second
     * attempt under it would be two of us at once. Each attempt starts from
     * fresh job files, because the last attempt's answer is still in the spool.
     *
     * @throws BuildFailure the last attempt's failure
     */
    private function attempts(Stage $stage, \Closure $work): mixed
    {
        for ($this->attempt = 1; ; $this->attempt++) {
            try {
                return $work();
            } catch (BuildFailure $failure) {
                if (! $failure->isRetryable() || $this->attempt >= $stage->maxAttempts()
                    || in_array($failure->identifier(), ['infra.runner_lost', 'infra.runner_did_not_answer'], true)) {
                    throw $failure;
                }

                $this->narrate(sprintf('%s: %s — trying again in %d s (attempt %d of %d)', $stage->value, $failure->identifier(), 2 ** $this->attempt, $this->attempt + 1, $stage->maxAttempts()));
                $this->lease?->keep();
                usleep(2 ** $this->attempt * 1_000_000);
            }
        }
    }

    /**
     * The pipeline speaking for itself, on the `docup` stream.
     *
     * 🛑 Stage boundaries belong in the log an author reads, not only in
     * the step rows. A build that failed at `collect` reads very
     * differently from one that failed at `build`, and a reader scrolling
     * ten thousand lines of generator output has no other way to tell
     * where one ended and the next began.
     */
    private function narrate(string $text): void
    {
        $this->log?->append($text, 'docup');
    }

    /**
     * Take on the identifier the triggering request minted (§15.1).
     *
     * 🛑 Deliberately tolerant of a null column. Every row written since the
     * migration has one, but a queue that was already full when the upgrade ran
     * holds rows that predate it, and a build is not worth failing over a
     * missing log field. In that case the worker keeps the identifier it minted
     * for itself: the build log still carries one, it just joins to nothing
     * upstream, which is the truth.
     */
    private function correlate(BuildRequest $request): void
    {
        $id = $request->request_id;

        if (is_string($id) && $id !== '') {
            $this->correlation->adopt($id);
        }
    }

    /** @param  array<string, BuildStep>  $steps */
    private function failBuild(
        Build $build,
        BuildRequest $request,
        BuildFailure $failure,
        StepRecorder $recorder,
        array $steps,
    ): void {
        if (LateFailure::leavesStanding($build, $request, $failure)) {
            $this->narrate('the build is stored and stands; a step after it failed: '.$failure->identifier());

            return;
        }

        foreach ($steps as $step) {
            if ($step->fresh()?->state === 'pending') {
                $recorder->skip($step, 'skipped.earlier_stage_failed');
            }
        }

        $build->forceFill(array_merge($failure->columns(), [
            'state' => 'failed',
            'finished_at' => now(),
        ]))->save();

        $request->forceFill([
            'state' => 'failed',
            'outcome_identifier' => $failure->identifier(),
            'build_id' => $build->id,
        ])->save();

        Audit::record(
            action: 'build.failed',
            actorType: ActorType::System,
            organisationId: $build->organisation_id,
            subjectType: 'build',
            subjectId: $build->id,
            payload: ['failure' => $failure->identifier()],
        );

        $this->discardFailedArtifacts($build);
    }

    /**
     * §8.8.9's exemption, applied where §20.3 says it applies: at the
     * terminal state.
     *
     * > "The objects of a build in a **failed** terminal state are exempt from
     * > both the age floor and quarantine — they can never have been
     * > published, so neither buys anything — and are deleted at terminal
     * > state."
     *
     * 🛑 The exemption looks like a shortcut and is not. A failed build never
     * reached §8.8.4's compare-and-swap, so no manifest can name it and no
     * pointer can move onto it. The two things the general collection path buys
     * — a second look at a pointer that might change, and a window in which to
     * undo a mistake — have nothing here to protect.
     *
     * 🛑 Failure here is swallowed, deliberately and narrowly. This runs on
     * the path that is already reporting a failure to an author: an object
     * store that is unreachable must not turn `source.clone_failed` into an
     * unhandled exception, which would lose the diagnosis the author actually
     * needs. §8.8.9's collector in `docup:purge` is the belt and will find the
     * objects on its next run, so the cost of swallowing is bounded at one
     * night rather than for ever.
     */
    private function discardFailedArtifacts(Build $build): void
    {
        try {
            $discarded = (new ArtifactReaper(app(ArtifactStore::class)))->discardIfFailed($build);

            if ($discarded === 0) {
                return;
            }

            // Narrated into the BUILD log, which is the stream the author
            // reads (§8.5.22). An author whose build failed at `store` and
            // whose partial tree then vanished should be told so here rather
            // than finding a half-written tree in the operator's metrics.
            $this->narrate($discarded.' artifact object(s) discarded: a failed build is never published (§20.3)');
        } catch (\Throwable $caught) {
            Log::warning('could not discard the artifacts of a failed build', [
                'build' => bin2hex($build->id),
                'exception' => $caught,
            ]);
        }
    }
}
