<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Api\Presenter;
use App\Automation\AutomationAction;
use App\Automation\AutomationRules;
use App\Automation\AutomationTrigger;
use App\Http\Controllers\Api\Concerns\ResolvesApiSubjects;
use App\Http\Controllers\Api\Concerns\ResolvesTokenActor;
use App\Http\Middleware\RequireTokenCapability;
use App\Models\AutomationRule;
use App\Models\Project;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * §8.6.8's automation rules (§8.19.1).
 *
 * 🛑 The listing publishes the **permitted pairs**, not two independent lists
 * of triggers and actions. {@see AutomationAction::isValidFor()} is a matrix,
 * and a client offered both lists separately would build a form whose every
 * invalid combination is a 422 the user discovers by submitting.
 */
final class AutomationRuleController
{
    use ResolvesApiSubjects;
    use ResolvesTokenActor;

    /** @param  AutomationRules  $rules  the write path for automation rules (§8.6.8) */
    public function __construct(private readonly AutomationRules $rules) {}

    /** A project's automation rules, in the order they apply (§8.6.8). */
    public function index(Request $request, string $project): JsonResponse
    {
        $resolved = $this->locate(Project::class, $project);

        /** @var list<AutomationRule> $rules */
        $rules = array_values(
            AutomationRule::query()
                ->where('project_id', $resolved->id)
                ->orderBy('position')
                ->orderBy('created_at')
                ->get()
                ->all(),
        );

        $permitted = [];

        foreach (AutomationTrigger::cases() as $trigger) {
            $permitted[$trigger->value] = array_values(array_map(
                static fn (AutomationAction $a): string => $a->value,
                array_filter(
                    AutomationAction::cases(),
                    static fn (AutomationAction $a): bool => $a->isValidFor($trigger),
                ),
            ));
        }

        return new JsonResponse([
            'data' => array_map(static fn (AutomationRule $r): array => Presenter::automationRule($r), $rules),
            'actions_by_trigger' => $permitted,
            'ref_kinds' => AutomationRules::REF_KINDS,
        ]);
    }

    /** Add an automation rule to a project (§8.6.8). */
    public function store(Request $request, string $project): JsonResponse
    {
        $validated = $this->validated($request, creating: true);
        $resolved = $this->locate(Project::class, $project);

        if (($refusal = $this->refusalFor($request, $resolved, (string) $validated['action'])) !== null) {
            return $refusal;
        }

        /** @var list<string>|null $globs */
        $globs = $validated['path_globs'] ?? null;

        $rule = $this->rules->create(
            project: $resolved,
            label: (string) $validated['label'],
            trigger: (string) $validated['trigger'],
            action: (string) $validated['action'],
            refKind: (string) ($validated['ref_kind'] ?? 'any'),
            refPattern: isset($validated['ref_pattern']) ? (string) $validated['ref_pattern'] : null,
            pathGlobs: $globs,
            commitMessagePattern: isset($validated['commit_message_pattern'])
                ? (string) $validated['commit_message_pattern']
                : null,
            prLabel: isset($validated['pr_label']) ? (string) $validated['pr_label'] : null,
            position: isset($validated['position']) ? (int) $validated['position'] : null,
            enabled: (bool) ($validated['enabled'] ?? true),
            continueMatching: (bool) ($validated['continue_matching'] ?? false),
            actorId: $this->actor($request),
        );

        return new JsonResponse(['data' => Presenter::automationRule($rule)], 201);
    }

    /** One of a project's automation rules (§8.6.8). */
    public function show(Request $request, string $project, string $rule): JsonResponse
    {
        $resolved = $this->locate(Project::class, $project);

        return new JsonResponse([
            'data' => Presenter::automationRule(
                $this->locateWithin(AutomationRule::class, $rule, 'project_id', $resolved->id),
            ),
        ]);
    }

    /** Change one of a project's automation rules (§8.6.8). */
    public function update(Request $request, string $project, string $rule): JsonResponse
    {
        $resolved = $this->locate(Project::class, $project);
        $existing = $this->locateWithin(AutomationRule::class, $rule, 'project_id', $resolved->id);
        $changes = $this->validated($request, creating: false);

        /*
         * 🛑 The action the rule will have, not only one being changed. Widening
         * the pattern of a `make_public` rule, or switching it on, publishes
         * versions too.
         */
        $action = (string) ($changes['action'] ?? $existing->action->value);

        if (($refusal = $this->refusalFor($request, $resolved, $action)) !== null) {
            return $refusal;
        }

        $updated = $this->rules->update($existing, $changes, $this->actor($request));

        return new JsonResponse(['data' => Presenter::automationRule($updated)]);
    }

    /** Delete one of a project's automation rules (§8.6.8). */
    public function destroy(Request $request, string $project, string $rule): JsonResponse
    {
        $resolved = $this->locate(Project::class, $project);

        $this->rules->delete(
            $this->locateWithin(AutomationRule::class, $rule, 'project_id', $resolved->id),
            $this->actor($request),
        );

        return new JsonResponse(null, 204);
    }

    /**
     * The 403 for a rule whose action this token and its holder may not take.
     *
     * The body is the one {@see RequireTokenCapability} gives for a route.
     */
    private function refusalFor(Request $request, Project $project, string $action): ?JsonResponse
    {
        // An unknown action is the rule writer's 422 to give, not a refusal here.
        $needed = AutomationAction::tryFrom($action)?->alsoNeeds();

        if ($needed === null || $this->tokenMay($request, $needed, $project)) {
            return null;
        }

        return new JsonResponse([
            'error' => 'forbidden',
            'message' => 'This token does not carry the capability required for that action.',
        ], 403);
    }

    /**
     * 🛑 The trigger, the action, the ref kind and both patterns are accepted
     * as strings and refused by the service, not by an `in:` rule here. The
     * reason is the one {@see RepositoryController}
     * gives: a validation rule in a controller is an answer only the API can
     * see, and §8.19.7's CLI writes the same rows.
     *
     * @return array<string, mixed>
     */
    private function validated(Request $request, bool $creating): array
    {
        return $request->validate([
            'label' => [$creating ? 'required' : 'sometimes', 'string', 'max:160'],
            'trigger' => [$creating ? 'required' : 'sometimes', 'string', 'max:64'],
            'action' => [$creating ? 'required' : 'sometimes', 'string', 'max:64'],
            'ref_kind' => ['sometimes', 'string', 'max:16'],
            'ref_pattern' => ['sometimes', 'nullable', 'string', 'max:512'],
            'path_globs' => ['sometimes', 'nullable', 'array', 'max:64'],
            'path_globs.*' => ['string', 'max:512'],
            'commit_message_pattern' => ['sometimes', 'nullable', 'string', 'max:512'],
            'pr_label' => ['sometimes', 'nullable', 'string', 'max:160'],
            'position' => ['sometimes', 'integer', 'min:0', 'max:65535'],
            'enabled' => ['sometimes', 'boolean'],
            'continue_matching' => ['sometimes', 'boolean'],
        ]);
    }
}
