<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Builds;

use App\Audit\ActorType;
use App\Audit\Audit;
use App\Models\Build;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Notifications\BuildFailed;
use App\Notifications\NotificationEvent;
use App\Notifications\Notifications;
use App\Notifications\WebhookTriggeringDisabled;
use Illuminate\Support\Facades\DB;

/**
 * §8.5.17's consecutive-failure governor.
 *
 * > "🛑 Only user-caused classes (`user`, `config`, `contract`,
 * > `conflict`, `resource`) MUST count toward the consecutive-failure
 * > governor that disables **webhook** triggering (never manual) after 25
 * > consecutive default-version failures. Infrastructure failures MUST
 * > NEVER disable a tenant."
 *
 * 🛑 **Three separate rules, and each is easy to get wrong in a way that
 * is invisible until it bites somebody:**
 *
 * 1. **Only user-caused classes count.** The set is quoted, not inferred —
 *    `resource` counts (a build asking for more memory than it may have is
 *    the tenant's doing) and `source` does not (a repository that vanished
 *    is usually a permissions change at the provider).
 * 2. **Only the default version.** A project with forty feature branches
 *    failing is not a project to disable; the version its readers see is.
 * 3. **Webhooks only, never manual.** The point of the governor is to stop
 *    an automated loop, not to lock an author out of fixing it. A tenant
 *    who cannot press Build cannot clear the condition that disabled them.
 *
 * 🛑 And infrastructure failures neither increment nor **reset**. Resetting
 * would be the intuitive thing and it is wrong: our own outage would
 * launder somebody's twenty-four consecutive broken configurations back to
 * zero.
 */
final class BuildGovernor
{
    /**
     * The terminal states that mean the build worked.
     *
     * 🛑 One declaration read by both {@see self::failureClassOf()} and
     * {@see self::isFirstSuccessOf()}. Two lists would be two readings of
     * "succeeded", and the one that drifted would make a first-success email
     * fire on the second success — or never.
     *
     * @var list<string>
     */
    private const array SUCCEEDED = ['published', 'success_unpublished'];

    /**
     * §8.18's dispatcher, resolved on first use rather than injected.
     *
     * 🛑 Not a constructor argument, and the reason is §17.4's interface
     * freeze rather than taste: this class is constructed as a **default
     * parameter value** in `BuildPipeline` and `BuildTrigger` (`new
     * BuildGovernor`), so a required argument would break both signatures —
     * two frozen interfaces that a notification channel has no business reshaping.
     * `app()` here is the same idiom
     * `BelongsToOrganisation` uses for the tenancy context, for the same
     * reason: the dependency is real, the construction site is not reachable.
     */
    private ?Notifications $notifications = null;

    private function notifications(): Notifications
    {
        return $this->notifications ??= app(Notifications::class);
    }

    /**
     * Record a terminal build and apply §8.5.17.
     *
     * Called once per build, from the pipeline, after the state is final.
     */
    public function record(Build $build): void
    {
        $version = $build->projectVersion;

        // One that has not ended has no failure class, which would read as a success (RM-453).
        if (! $version instanceof ProjectVersion || in_array($build->state, ['queued', 'running'], true)) {
            return;
        }

        $project = $version->project;

        if (! $project instanceof Project) {
            return;
        }

        $failure = $this->failureClassOf($build);

        /*
         * 🛑 §8.18.2: "Build-failure email MUST exist. Read the Docs mails
         * on every failed build of a tracked version, and a migrating team
         * notices its absence within a day."
         *
         * Every failed build, not only the one that trips the governor,
         * and before the default-version filter below — a failing feature
         * branch is still something its author asked to be told about.
         */
        if ($failure !== null && $failure->isAuthorActionable()) {
            /*
             * One call for every §8.18.3 channel, which is the point of
             * {@see Notifications}. This used to be two — a loop over
             * project owners calling `notify()` and a webhook queue beside it
             * — and the pair could not consult a subscription, respect an
             * unsubscribe or hold anything for a digest, because neither half
             * knew those existed.
             *
             * `message:` keeps §8.18.2's prose: {@see BuildFailed} quotes
             * {@see FailureCatalogue} so the email and the dashboard say the
             * same sentence (§8.5.15).
             */
            $this->notifications()->dispatch(
                event: NotificationEvent::BuildFailed,
                organisationId: $project->organisation_id,
                projectId: $project->id,
                data: [
                    'project' => $project->slug,
                    'version' => $version->slug,
                    'build' => bin2hex($build->id),
                    'failure_identifier' => $build->failure_identifier,
                    'failure_class' => $failure->value,
                ],
                message: new BuildFailed($build, $project, $version),
            );
        }

        // 🛑 Rule 2: the governor counts the DEFAULT version and nothing else.
        if (! $this->isDefaultVersion($project, $version)) {
            return;
        }

        if ($failure === null) {
            $this->announceSuccess($build, $project, $version);
            $this->reset($project);

            return;
        }

        // 🛑 Rules 1 and the no-reset half: an infrastructure failure
        // changes nothing at all.
        if (! $failure->countsTowardGovernor()) {
            return;
        }

        $count = $project->consecutive_build_failures + 1;
        $threshold = BuildConfig::positiveInt('governor_threshold', 25);

        $project->forceFill(['consecutive_build_failures' => $count])->save();

        if ($count <= $threshold || $project->webhook_triggering_disabled_at !== null) {
            return;
        }

        $this->disableWebhookTriggering($project, $build, $count);
    }

    /**
     * 🛑 Whether a webhook may trigger a build for this project.
     *
     * The one question the rest of the system asks the governor. Manual
     * and API triggers never consult it, which is §8.5.17's "never
     * manual" expressed as the absence of a call rather than as a comment.
     */
    public function permitsWebhookTrigger(Project $project): bool
    {
        return $project->webhook_triggering_disabled_at === null;
    }

    /**
     * Re-enable after a human has looked at it.
     *
     * Resets the counter too: leaving it at 26 would mean the next single
     * failure disabled the project again, which turns a governor into a
     * trap.
     */
    public function reenableWebhookTriggering(Project $project, ?string $actorId = null): void
    {
        if ($project->webhook_triggering_disabled_at === null) {
            return;
        }

        DB::transaction(function () use ($project, $actorId): void {
            $project->forceFill([
                'webhook_triggering_disabled_at' => null,
                'consecutive_build_failures' => 0,
            ])->save();

            Audit::record(
                action: 'project.webhook_triggering.reenabled',
                actorType: $actorId === null ? ActorType::System : ActorType::User,
                organisationId: $project->organisation_id,
                actorId: $actorId,
                subjectType: 'project',
                subjectId: $project->id,
            );
        });
    }

    /**
     * §8.18.1's two success events, which had no producer until now.
     *
     * 🛑 **Asked before {@see self::reset()}, because the counter is the
     * evidence.** "Recovered" means a success that follows a failure, and the
     * only record of the failure at this point is
     * `consecutive_build_failures` — reset first and the recovery becomes
     * indistinguishable from an ordinary green build.
     *
     * 🛑 **Neither is a "build succeeded" email.** §8.18.1 names "build
     * recovered" and "first successful build" and not "build succeeded", and
     * the difference is the whole design: a notification on every green build
     * is a notification people filter, and a filtered channel no longer
     * carries the one that mattered.
     */
    private function announceSuccess(Build $build, Project $project, ProjectVersion $version): void
    {
        $data = [
            'project' => $project->slug,
            'version' => $version->slug,
            'build' => bin2hex($build->id),
        ];

        if ($project->consecutive_build_failures > 0) {
            $this->notifications()->dispatch(
                event: NotificationEvent::BuildRecovered,
                organisationId: $project->organisation_id,
                projectId: $project->id,
                data: $data + ['count' => $project->consecutive_build_failures],
            );
        }

        if ($this->isFirstSuccessOf($version, $build)) {
            $this->notifications()->dispatch(
                event: NotificationEvent::BuildFirstSuccess,
                organisationId: $project->organisation_id,
                projectId: $project->id,
                data: $data,
            );
        }
    }

    /**
     * Whether this is the first build of this version ever to succeed.
     *
     * 🛑 Counted over the version's own builds and excluding this one, rather
     * than held as a flag on the version row. A flag would have to be set by
     * whichever code path happened to publish first, and §8.19.6's direct
     * upload is a second such path — so the count is derived from the thing
     * that is true rather than from something somebody remembered to write.
     */
    private function isFirstSuccessOf(ProjectVersion $version, Build $build): bool
    {
        return Build::query()
            ->where('project_version_id', $version->id)
            ->whereKeyNot($build->id)
            ->whereIn('state', self::SUCCEEDED)
            ->doesntExist();
    }

    private function reset(Project $project): void
    {
        if ($project->consecutive_build_failures === 0) {
            return;
        }

        $project->forceFill(['consecutive_build_failures' => 0])->save();
    }

    private function disableWebhookTriggering(Project $project, Build $build, int $count): void
    {
        DB::transaction(function () use ($project, $build, $count): void {
            $project->forceFill(['webhook_triggering_disabled_at' => now()])->save();

            Audit::record(
                action: 'project.webhook_triggering.disabled',
                actorType: ActorType::System,
                organisationId: $project->organisation_id,
                subjectType: 'project',
                subjectId: $project->id,
                payload: [
                    'consecutive_failures' => $count,
                    'threshold' => BuildConfig::positiveInt('governor_threshold', 25),
                    'last_build' => bin2hex($build->id),
                    'last_identifier' => $build->failure_identifier,
                ],
            );
        });

        /*
         * 🛑 `ProjectAutoDisabled` and nothing else, and the mail is its prose
         * rather than a second event. The two halves of this used to name
         * different things — the email was `WebhookTriggeringDisabled` and the
         * webhook was `project.auto_disabled` — which meant a subscriber to the
         * catalogue identifier and a reader of the mailbox were told about the
         * same governor action under two names, and neither name could be used
         * to find the other. §8.18.1's "project auto-disabled" is Read the Docs'
         * name for exactly this: §8.5.17 disables webhook triggering and
         * nothing else.
         */
        $this->notifications()->dispatch(
            event: NotificationEvent::ProjectAutoDisabled,
            organisationId: $project->organisation_id,
            projectId: $project->id,
            data: [
                'project' => $project->slug,
                'consecutive_failures' => $count,
                'last_build' => bin2hex($build->id),
                'last_identifier' => $build->failure_identifier,
            ],
            message: new WebhookTriggeringDisabled($project, $count, $build),
        );
    }

    private function isDefaultVersion(Project $project, ProjectVersion $version): bool
    {
        return is_string($project->default_version_id)
            && $project->default_version_id === $version->id;
    }

    private function failureClassOf(Build $build): ?FailureClass
    {
        if (in_array($build->state, self::SUCCEEDED, true)) {
            return null;
        }

        return is_string($build->failure_class) ? FailureClass::tryFrom($build->failure_class) : null;
    }
}
