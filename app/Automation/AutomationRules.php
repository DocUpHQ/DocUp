<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Automation;

use App\Audit\ActorType;
use App\Audit\Audit;
use App\Builds\SafePattern;
use App\Models\AutomationRule;
use App\Models\Project;
use App\Support\Changes;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * §8.6.8's automation rules, as a write path (§8.19.1).
 *
 * > "The system MUST support automation rules triggered by version
 * > **creation or disappearance**: activate, hide, make public or private, set
 * > as default, or trigger a build — filtered by branch/tag regex,
 * > changed-path globs, commit message or PR label."
 *
 * 🛑 **Every filter is validated here and nowhere else on the write side**,
 * because the reader is {@see AutomationEngine} running inside version sync.
 * A pattern that does not compile there is not a rule that fails to match — it
 * is an exception inside the mechanism that keeps versions in step with the
 * provider, on a code path with no operator present. §8.6.8's whole value is
 * that a monorepo feeding N projects is tractable, and a sync that throws is
 * the opposite.
 *
 * 🛑 **The action/trigger matrix is asked of the enum**
 * ({@see AutomationAction::isValidFor()}), not checked against a list here.
 * The enum's own docblock gives the reason — a rule that silently never ran is
 * worse than one refused at creation — and asking it means an action added in
 * a later phase is covered the moment it exists.
 */
final class AutomationRules
{
    /** What `automation_rules.ref_kind` can hold. @var list<string> */
    public const REF_KINDS = ['branch', 'tag', 'any'];

    /**
     * Create a rule.
     *
     * @param  list<string>|null  $pathGlobs
     * @param  int|null  $position  null puts it after the project's last rule
     * @param  string|null  $actorId  raw 16 bytes, or null for the system
     *
     * @throws AutomationRefused when the rule is unusable, or its position is taken
     */
    public function create(
        Project $project,
        string $label,
        string $trigger,
        string $action,
        string $refKind = 'any',
        ?string $refPattern = null,
        ?array $pathGlobs = null,
        ?string $commitMessagePattern = null,
        ?string $prLabel = null,
        ?int $position = null,
        bool $enabled = true,
        bool $continueMatching = false,
        ?string $actorId = null,
    ): AutomationRule {
        [$resolvedTrigger, $resolvedAction] = $this->assertTriggerAndAction($trigger, $action);

        $this->assertFiltersUsable($refKind, $refPattern, $pathGlobs, $commitMessagePattern);
        self::assertFiltersCanMatch($resolvedTrigger, $pathGlobs, $prLabel);

        return DB::transaction(function () use (
            $project, $label, $resolvedTrigger, $resolvedAction, $refKind, $refPattern,
            $pathGlobs, $commitMessagePattern, $prLabel, $position, $enabled, $continueMatching, $actorId
        ): AutomationRule {
            /*
             * 🛑 No position given is "after the last rule" (RM-616, §8.6.8).
             * It was 0, which the first rule already held, so the second rule
             * a script added without one failed with a 500 and no reason.
             */
            $last = AutomationRule::query()->where('project_id', $project->id)->lockForUpdate()->max('position');
            $position ??= (is_numeric($last) ? (int) $last : -1) + 1;

            $rule = new AutomationRule;

            $rule->forceFill([
                'organisation_id' => $project->organisation_id,
                'project_id' => $project->id,
                'position' => $position,
                'label' => $label,
                'trigger' => $resolvedTrigger->value,
                'ref_kind' => $refKind,
                'ref_pattern' => $refPattern,
                'path_globs' => $pathGlobs,
                'commit_message_pattern' => $commitMessagePattern,
                'pr_label' => $prLabel,
                'action' => $resolvedAction->value,
                'enabled' => $enabled,
                'continue_matching' => $continueMatching,
            ]);
            self::saveAt($rule, $position);

            Audit::record(
                action: 'automation.rule_created',
                actorType: $actorId === null ? ActorType::System : ActorType::User,
                organisationId: $project->organisation_id,
                actorId: $actorId,
                subjectType: 'automation_rule',
                subjectId: $rule->id,
                payload: [
                    'label' => $label,
                    'trigger' => $resolvedTrigger->value,
                    'automation_action' => $resolvedAction->value,
                    'enabled' => $enabled,
                ],
            );

            return $rule;
        });
    }

    /**
     * Change a rule.
     *
     * 🛑 The trigger and the action are re-validated **together** even when
     * only one of them is being changed, because the matrix is about the pair:
     * moving a `delete_version` rule's trigger to `version_created` is a valid
     * trigger and a valid action and an invalid rule.
     *
     * @param  array<string, mixed>  $changes
     * @param  string|null  $actorId  raw 16 bytes, or null for the system
     *
     * @throws AutomationRefused
     */
    public function update(AutomationRule $rule, array $changes, ?string $actorId = null): AutomationRule
    {
        $trigger = Changes::string($changes, 'trigger', $rule->trigger->value);
        $action = Changes::string($changes, 'action', $rule->action->value);

        [$resolvedTrigger, $resolvedAction] = $this->assertTriggerAndAction($trigger, $action);

        $refKind = Changes::string($changes, 'ref_kind', $rule->ref_kind);
        $pathGlobs = Changes::stringList($changes, 'path_globs', $rule->path_globs);
        $refPattern = Changes::nullableString($changes, 'ref_pattern', $rule->ref_pattern);
        $commitMessagePattern = Changes::nullableString(
            $changes,
            'commit_message_pattern',
            $rule->commit_message_pattern,
        );

        $this->assertFiltersUsable($refKind, $refPattern, $pathGlobs, $commitMessagePattern);
        self::assertFiltersCanMatch($resolvedTrigger, $pathGlobs, Changes::nullableString($changes, 'pr_label', $rule->pr_label));

        return DB::transaction(function () use (
            $rule, $changes, $resolvedTrigger, $resolvedAction, $refKind,
            $refPattern, $pathGlobs, $commitMessagePattern, $actorId
        ): AutomationRule {
            $rule->forceFill([
                'label' => Changes::string($changes, 'label', $rule->label),
                'position' => Changes::int($changes, 'position', $rule->position),
                'trigger' => $resolvedTrigger->value,
                'action' => $resolvedAction->value,
                'ref_kind' => $refKind,
                'ref_pattern' => $refPattern,
                'path_globs' => $pathGlobs,
                'commit_message_pattern' => $commitMessagePattern,
                'pr_label' => Changes::nullableString($changes, 'pr_label', $rule->pr_label),
                'enabled' => Changes::bool($changes, 'enabled', $rule->enabled),
                'continue_matching' => Changes::bool($changes, 'continue_matching', $rule->continue_matching),
            ]);
            self::saveAt($rule, $rule->position);

            Audit::record(
                action: 'automation.rule_updated',
                actorType: $actorId === null ? ActorType::System : ActorType::User,
                organisationId: $rule->organisation_id,
                actorId: $actorId,
                subjectType: 'automation_rule',
                subjectId: $rule->id,
                payload: [
                    'trigger' => $resolvedTrigger->value,
                    'automation_action' => $resolvedAction->value,
                    'enabled' => $rule->enabled,
                ],
            );

            return $rule;
        });
    }

    /**
     * Delete a rule.
     *
     * Never refused. A rule is configuration about what happens next, not a
     * record of what happened — the audit log holds that, and
     * {@see FiredRule} entries already name the rule by identifier, so
     * deleting it does not orphan the history.
     *
     * @param  string|null  $actorId  raw 16 bytes, or null for the system
     */
    public function delete(AutomationRule $rule, ?string $actorId = null): void
    {
        DB::transaction(function () use ($rule, $actorId): void {
            $rule->delete();

            Audit::record(
                action: 'automation.rule_deleted',
                actorType: $actorId === null ? ActorType::System : ActorType::User,
                organisationId: $rule->organisation_id,
                actorId: $actorId,
                subjectType: 'automation_rule',
                subjectId: $rule->id,
                payload: ['label' => $rule->label],
            );
        });
    }

    /**
     * @return array{0: AutomationTrigger, 1: AutomationAction}
     *
     * @throws AutomationRefused
     */
    private function assertTriggerAndAction(string $trigger, string $action): array
    {
        $resolvedTrigger = AutomationTrigger::tryFrom($trigger);

        if ($resolvedTrigger === null) {
            throw AutomationRefused::of(AutomationRejection::TriggerUnknown, $trigger);
        }

        $resolvedAction = AutomationAction::tryFrom($action);

        if ($resolvedAction === null) {
            throw AutomationRefused::of(AutomationRejection::ActionUnknown, $action);
        }

        if (! $resolvedAction->isValidFor($resolvedTrigger)) {
            throw AutomationRefused::of(
                AutomationRejection::ActionNotValidForTrigger,
                $action.' on '.$trigger,
            );
        }

        return [$resolvedTrigger, $resolvedAction];
    }

    /**
     * @param  list<string>|null  $pathGlobs
     *
     * @throws AutomationRefused
     */
    private function assertFiltersUsable(
        string $refKind,
        ?string $refPattern,
        ?array $pathGlobs,
        ?string $commitMessagePattern,
    ): void {
        if (! in_array($refKind, self::REF_KINDS, true)) {
            throw AutomationRefused::of(AutomationRejection::RefKindUnknown, $refKind);
        }

        foreach ([$refPattern, $commitMessagePattern] as $pattern) {
            if ($pattern !== null && ! SafePattern::isValid($pattern)) {
                throw AutomationRefused::of(AutomationRejection::PatternUnsafe, $pattern);
            }
        }

        foreach ($pathGlobs ?? [] as $glob) {
            /*
             * §8.6.8's globs are matched against a push's changed paths, which
             * are repository-relative. An absolute glob or one containing `..`
             * would never match anything, so the rule would be a filter that
             * silently excludes every push — the same silent-never-fires
             * failure the action/trigger matrix exists to prevent.
             */
            if ($glob === '' || str_starts_with($glob, '/') || str_contains($glob, '..')) {
                throw AutomationRefused::of(AutomationRejection::PathGlobUnusable, $glob);
            }
        }
    }

    /**
     * Refuse a filter that nothing this trigger sees could match (RM-792, B23-7).
     *
     * @param  list<string>|null  $pathGlobs
     *
     * @throws AutomationRefused
     */
    private static function assertFiltersCanMatch(AutomationTrigger $trigger, ?array $pathGlobs, ?string $prLabel): void
    {
        if ($prLabel !== null && $prLabel !== '') {
            throw AutomationRefused::of(
                AutomationRejection::FilterNeverMatches,
                'pr_label: no delivery carries pull-request labels to a rule; previews are made without the rules',
            );
        }

        if ($trigger === AutomationTrigger::VersionDisappeared && ($pathGlobs ?? []) !== []) {
            throw AutomationRefused::of(
                AutomationRejection::FilterNeverMatches,
                'path_globs on version_disappeared: a deleted branch or tag changes no paths',
            );
        }
    }

    /**
     * Save a rule, refusing a position another rule holds by name (RM-616).
     *
     * @throws AutomationRefused when the position is taken
     */
    private static function saveAt(AutomationRule $rule, int $position): void
    {
        try {
            $rule->save();
        } catch (UniqueConstraintViolationException) {
            throw AutomationRefused::of(AutomationRejection::PositionTaken, 'position '.$position);
        }
    }
}
