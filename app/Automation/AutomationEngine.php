<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Automation;

use App\Audit\ActorType;
use App\Audit\Audit;
use App\Auth\AccessLevel;
use App\Builds\PathGlob;
use App\Builds\SafePattern;
use App\Models\AutomationRule;
use App\Models\Project;
use App\Models\ProjectVersion;
use App\Support\Refusal;
use App\Versions\DefaultVersionPointer;
use App\Versions\SyncOutcome;
use App\Versions\VersionOperations;
use App\Webhooks\PushEvent;

/**
 * §8.6.8's automation rules.
 *
 * > "The system MUST support automation rules triggered by version
 * > **creation or disappearance**: activate, hide, make public or private,
 * > set as default, or trigger a build — filtered by branch/tag regex,
 * > changed-path globs, commit message or PR label. 🛑 These rules are the
 * > mechanism that makes a monorepo feeding N projects tractable; without
 * > them every push rebuilds everything."
 *
 * 🛑 **Nothing here calls {@see VersionOperations::delete()} except through
 * a `delete_version` rule on `version_disappeared`.** §8.6.15 is categorical:
 * "Nothing may delete reader-visible URLs without either an explicit rule or
 * an explicit action." The pairing is enforced on write
 * ({@see AutomationAction::isValidFor()}) and again here, because a row
 * written before that validation existed — by a migration, by a restore, by
 * a hand-edited database — must not be able to delete a reader's URLs
 * either.
 */
final readonly class AutomationEngine
{
    /**
     * @param  VersionOperations  $versions  renames and bulk changes to versions (§8.6.6, §8.6.7)
     * @param  BuildRequestSink  $builds  where a `build` action's request goes. Required: an
     *                                    engine without one recorded the rule as fired and
     *                                    built nothing (RM-466)
     * @param  DefaultVersionPointer  $pointer  the project's default version pointer (§8.6.14)
     */
    public function __construct(
        private VersionOperations $versions,
        private BuildRequestSink $builds,

        /*
         * 🛑 §8.6.14's "settable by an automation rule" half, routed through
         * the class that owns the column rather than written here: a direct write of
         * `default_version_id` skips the `routing_epoch` bump, the defect the comment
         * above `MakePublic` records for `visibility`.
         *
         * Defaulted because {@see VersionOperations} defaults the same class.
         */
        private DefaultVersionPointer $pointer = new DefaultVersionPointer,
    ) {}

    /**
     * Fire every matching rule for one sync's outcome.
     *
     * @param  PushEvent|null  $event  the push that caused the sync, where there was one
     * @param  string|null  $actorId  raw 16 bytes
     * @return list<FiredRule> what fired, in order, for the audit trail and the tests
     */
    public function apply(
        Project $project,
        SyncOutcome $outcome,
        ?PushEvent $event = null,
        ?string $actorId = null,
    ): array {
        $fired = [];

        foreach ($outcome->created as $version) {
            foreach ($this->run($project, $version, AutomationTrigger::VersionCreated, $event, $actorId) as $entry) {
                $fired[] = $entry;
            }
        }

        foreach ($outcome->disappeared as $version) {
            foreach ($this->run($project, $version, AutomationTrigger::VersionDisappeared, $event, $actorId) as $entry) {
                $fired[] = $entry;
            }
        }

        return $fired;
    }

    /**
     * @return list<FiredRule>
     */
    private function run(
        Project $project,
        ProjectVersion $version,
        AutomationTrigger $trigger,
        ?PushEvent $event,
        ?string $actorId,
    ): array {
        $rules = AutomationRule::query()
            ->where('project_id', $project->id)
            ->where('trigger', $trigger->value)
            ->where('enabled', true)
            ->orderBy('position')
            ->get();

        $fired = [];

        foreach ($rules as $rule) {
            if (! $rule->actionSuitsTrigger()) {
                // A row that predates the validation, or one a restore
                // brought back. Passed over rather than run: see the class
                // note for why this matters for `delete_version`.
                continue;
            }

            if (! $this->matches($rule, $version, $event)) {
                continue;
            }

            /*
             * 🛑 A refused action stops this version's chain and nothing else
             * (RM-627, §8.6.8). It escaped, so one project's rule answered the
             * whole webhook 500: every later project on the repository got no
             * build, and the provider's redelivery was refused as a replay.
             */
            try {
                $this->fire($rule, $project, $version, $actorId);
            } catch (Refusal $refused) {
                $this->refused($rule, $project, $version, $refused, $actorId);

                break;
            }

            $fired[] = new FiredRule($rule, $version);

            /*
             * 🛑 First match wins unless the operator opted in, because
             * §8.6.8's actions are not all commutative: `set_default`
             * followed by `delete_version` leaves a project pointing at
             * nothing, and `make_private` followed by `build` builds a
             * version whose visibility just changed under it.
             */
            if (! $rule->continue_matching) {
                break;
            }

            /*
             * A rule that deleted the version ends the chain whatever the
             * flag says: everything after it would operate on a row that no
             * longer exists.
             */
            if ($rule->action === AutomationAction::DeleteVersion) {
                break;
            }
        }

        return $fired;
    }

    private function matches(AutomationRule $rule, ProjectVersion $version, ?PushEvent $event): bool
    {
        if ($rule->ref_kind !== 'any' && $version->ref_kind !== $rule->ref_kind) {
            return false;
        }

        if ($rule->ref_pattern !== null) {
            $name = $version->ref_name ?? $version->slug;

            if (! SafePattern::matches($rule->ref_pattern, $name)) {
                return false;
            }
        }

        /*
         * 🛑 The path and message filters need a push to read, and a sync
         * from an `ls-remote` poll or a manual re-scan has none. A rule
         * carrying one of them does NOT match in that case — it is not
         * "no filter", it is "the filter cannot be evaluated", and
         * treating an unevaluable filter as satisfied would make a
         * `make_public` rule fire on a poll that was never meant to trigger
         * it.
         */
        if ($rule->path_globs !== null && $rule->path_globs !== []) {
            if (! $event instanceof PushEvent || ! $event->changedPathsAreTrustworthy()) {
                return false;
            }

            if (! PathGlob::anyMatches($rule->path_globs, $event->changedPaths)) {
                return false;
            }
        }

        if ($rule->commit_message_pattern !== null) {
            if (! $event instanceof PushEvent) {
                return false;
            }

            if (! SafePattern::matches($rule->commit_message_pattern, $event->commitMessageBlob())) {
                return false;
            }
        }

        if ($rule->pr_label !== null) {
            if (! $event instanceof PushEvent || ! in_array($rule->pr_label, $event->labels, true)) {
                return false;
            }
        }

        return true;
    }

    private function fire(AutomationRule $rule, Project $project, ProjectVersion $version, ?string $actorId): void
    {
        match ($rule->action) {
            AutomationAction::Activate => $this->versions->setActive([$version], true, $actorId),
            AutomationAction::Deactivate => $this->versions->setActive([$version], false, $actorId),

            /*
             * §8.6.2's `listed`. 🛑 Hidden is not private: the version still
             * serves by direct URL, and only the flyout, sitemap, llms.txt
             * and search lose it.
             *
             * 🛑 Through {@see VersionOperations::setListed()}, for the same
             * reason as `MakePublic` below. This method held the only copy and
             * it had no `routing_epoch` bump — and `listed` is carried in the
             * routing snapshot, so a version unhidden by a rule stayed absent
             * from the flyout, the sitemap and `llms.txt` for the snapshot's
             * whole TTL, with the `automation.rule.fired` event recorded and
             * nothing to say why the reader could not see it.
             */
            AutomationAction::Hide => $this->versions->setListed($version, false, $actorId),
            AutomationAction::Show => $this->versions->setListed($version, true, $actorId),

            /*
             * 🛑 Through {@see VersionOperations::setVisibility()}, which this
             * method used to be. It had no `authz_epoch` bump, so §10.8's
             * "visibility change" cause went unobserved and a version made
             * private here stayed readable from the decision caches. The latch
             * below moved with it.
             */
            AutomationAction::MakePublic => $this->versions->setVisibility($version, AccessLevel::Public, $actorId),
            AutomationAction::MakePrivate => $this->versions->setVisibility($version, AccessLevel::Restricted, $actorId),

            /*
             * 🛑 Through {@see DefaultVersionPointer::set()}, which is
             * §8.6.14's own wording: the pointer is "settable by an operator
             * **and** by an automation rule". Written here, the column would get no audit
             * row and no `routing_epoch` bump, and `/` would go on redirecting to the
             * previous default until the snapshot expired.
             */
            AutomationAction::SetDefault => $this->pointer->set($project, $version, $actorId),
            AutomationAction::Build => $this->builds->requestBuild($version, 'repository_fanout'),
            AutomationAction::DeleteVersion => $this->versions->delete($version, $actorId),
        };

        $rule->forceFill(['last_fired_at' => now()])->save();

        Audit::record(
            action: 'automation.rule.fired',
            actorType: $actorId === null ? ActorType::System : ActorType::User,
            organisationId: $project->organisation_id,
            actorId: $actorId,
            subjectType: 'project_version',
            subjectId: $version->id,
            ruleId: $rule->id,
            payload: [
                'rule' => $rule->label,
                'position' => $rule->position,
                'action' => $rule->action->value,
                'trigger' => $rule->trigger->value,
            ],
        );
    }

    /**
     * Record a refused action, and fail closed where the refused action was
     * to take access away (RM-627).
     *
     * A version a `make_private` rule could not make private is deactivated:
     * it was meant to be guarded, and serving it as it stands is the one
     * outcome the rule was written to prevent.
     */
    private function refused(AutomationRule $rule, Project $project, ProjectVersion $version, Refusal $refused, ?string $actorId): void
    {
        if ($rule->action === AutomationAction::MakePrivate) {
            $this->versions->setActive([$version], false, $actorId);
        }

        Audit::record(
            action: 'automation.rule.refused',
            actorType: $actorId === null ? ActorType::System : ActorType::User,
            organisationId: $project->organisation_id,
            actorId: $actorId,
            subjectType: 'project_version',
            subjectId: $version->id,
            ruleId: $rule->id,
            payload: [
                'rule' => $rule->label,
                'action' => $rule->action->value,
                'refusal' => $refused->identifier(),
                'deactivated' => $rule->action === AutomationAction::MakePrivate,
            ],
        );
    }
}
