<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Automation;

use App\Builds\SafePattern;

/**
 * Why an automation-rule or schedule write was declined (§8.6.8, §8.5.4).
 *
 * The identifiers are part of the public contract once shipped (§8.1.11):
 * §8.19.1's OpenAPI document names them.
 */
enum AutomationRejection: string
{
    /** Not a value `automation_rules.trigger` can hold. */
    case TriggerUnknown = 'automation.trigger_unknown';

    /** Not a value `automation_rules.action` can hold. */
    case ActionUnknown = 'automation.action_unknown';

    /**
     * 🛑 The action cannot be attached to that trigger.
     *
     * {@see AutomationAction::isValidFor()} owns the matrix and says why it is
     * enforced on write: a rule that silently never fires is worse than one
     * refused at creation, because the operator believes their tidy-up is
     * configured.
     */
    case ActionNotValidForTrigger = 'automation.action_not_valid_for_trigger';

    /** Not `branch`, `tag` or `any`. */
    case RefKindUnknown = 'automation.ref_kind_unknown';

    /**
     * 🛑 The pattern is not one {@see SafePattern} will run.
     *
     * §8.6.8's filters are operator-supplied regular expressions evaluated on
     * every version creation, so a pattern that does not compile is a rule
     * that throws inside the sync rather than one that does not match — and
     * the sync is the thing that keeps versions in step with the provider.
     * Refused at the write, where there is somebody to tell.
     */
    case PatternUnsafe = 'automation.pattern_unsafe';

    /** A path glob that is empty, absolute or escapes the repository root. */
    case PathGlobUnusable = 'automation.path_glob_unusable';

    /**
     * A filter no event this trigger sees can satisfy (RM-792, B23-7).
     *
     * `pr_label` is matched against labels that no delivery carries: a push
     * has none, and a pull request makes a preview without asking the rules.
     * `path_globs` on `version_disappeared` is matched against a deletion
     * push's changed paths, of which there are none. Either rule was
     * accepted and never fired, which is worse than refusing it here.
     */
    case FilterNeverMatches = 'automation.filter_never_matches';

    /** §8.6.8: another rule of the project holds this position (RM-616). */
    case PositionTaken = 'automation.position_taken';

    /** Not a cron expression `CronSchedule` can read. */
    case CronExpressionUnusable = 'schedule.cron_expression_unusable';

    /**
     * Not an IANA timezone.
     *
     * §8.5.4's schedules are per-version with stated DST semantics, which only
     * means anything if the zone is a real one — `BST` and `+01:00` both parse
     * in some libraries and neither has a DST rule.
     */
    case TimezoneUnknown = 'schedule.timezone_unknown';

    /**
     * The version named is not part of the project the schedule is on.
     *
     * Reported rather than resolved, because the alternative is a schedule
     * that builds another project's version on this project's quota.
     */
    case VersionNotInProject = 'schedule.version_not_in_project';
}
