<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Api\Presenter;
use App\Http\Controllers\Api\Concerns\ResolvesApiSubjects;
use App\Http\Controllers\Api\Concerns\ResolvesTokenActor;
use App\Models\Project;
use App\Models\RedirectRule;
use App\Redirects\RedirectKind;
use App\Redirects\RedirectRefused;
use App\Redirects\RedirectRejection;
use App\Redirects\Redirects;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * §8.11.2's redirect rules (§8.19.1).
 *
 * 🛑 **There is no PATCH that edits a pattern, and that is the service's
 * design rather than a gap here.** §8.11.3's cycle detection runs over a
 * project's whole rule set at creation, and §8.11.4's regex containment over
 * the pattern being added; an in-place edit would have to re-run both against
 * a set that includes the row being changed, which is a different computation
 * wearing the same name. {@see Redirects} therefore offers create, enable,
 * disable and delete, and so does this endpoint. Changing where a rule points
 * is a delete and a create, which is also what the dashboard does, because it
 * calls the same service.
 *
 * 🛑 The permitted kinds and the per-project cap are **published**, for
 * {@see HeaderPolicyController}'s reason: §8.11.2 has six rule types and
 * §8.11.4 disables `regex` by configuration, so a client that could not ask
 * would offer a form field whose only feedback is a 422.
 */
final class RedirectRuleController
{
    use ResolvesApiSubjects;
    use ResolvesTokenActor;

    /** @param  Redirects  $redirects  the one write path for redirect rules */
    public function __construct(private readonly Redirects $redirects) {}

    /** A project's redirect rules (§8.11.2). */
    public function index(Request $request, string $project): JsonResponse
    {
        $resolved = $this->locate(Project::class, $project);

        /** @var list<RedirectRule> $rules */
        $rules = array_values(
            RedirectRule::query()
                ->where('project_id', $resolved->id)
                ->orderBy('position')
                ->get()
                ->all(),
        );

        return new JsonResponse([
            'data' => array_map(static fn (RedirectRule $r): array => Presenter::redirectRule($r), $rules),
            /*
             * Asked of the enum rather than written out, so a seventh kind is
             * published the day it exists. `regex` appears here even when
             * §8.11.4 has it disabled, because the refusal names that reason
             * (`redirect.regex_disabled`) and a client told the kind does not
             * exist would report the wrong thing to an operator who can turn
             * it on.
             */
            'kinds' => array_map(
                static fn (RedirectKind $k): string => $k->value,
                RedirectKind::cases(),
            ),
            'statuses' => Redirects::PERMITTED_STATUSES,
            // The quota this installation enforces, not the ceiling (RM-45).
            'limits' => ['max_rules_per_project' => Redirects::ruleLimit()],
        ]);
    }

    /** Add a redirect rule to a project (§8.11.2). */
    public function store(Request $request, string $project): JsonResponse
    {
        $validated = $request->validate([
            'kind' => ['required', 'string'],
            'from' => ['required', 'string', 'max:512'],
            // Optional for `clean_url` and `html_extension`, whose scope is their pattern (RM-797, B08-8).
            'to' => ['sometimes', 'string', 'max:1024'],
            'status' => ['sometimes', 'integer'],
            'forced' => ['sometimes', 'boolean'],
            'position' => ['sometimes', 'integer', 'min:0'],
            'description' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);

        /*
         * 🛑 The kind is resolved through the enum rather than cast, so an
         * unknown value is a 422 naming the resource rather than a 500 from
         * `RedirectKind::from()`. §8.11.2's six types are a closed set and
         * this is where a client learns that.
         */
        $kind = RedirectKind::tryFrom((string) $validated['kind']);

        if ($kind === null) {
            throw RedirectRefused::of(
                RedirectRejection::PatternMalformed,
                'kind must be one of: '.implode(', ', array_map(
                    static fn (RedirectKind $k): string => $k->value,
                    RedirectKind::cases(),
                )),
            );
        }

        $rule = $this->redirects->create(
            project: $this->locate(Project::class, $project),
            kind: $kind,
            from: (string) $validated['from'],
            to: (string) ($validated['to'] ?? ''),
            status: isset($validated['status']) ? (int) $validated['status'] : 301,
            forced: isset($validated['forced']) && (bool) $validated['forced'],
            position: isset($validated['position']) ? (int) $validated['position'] : null,
            description: isset($validated['description']) ? (string) $validated['description'] : null,
            actorId: $this->actor($request),
        );

        return new JsonResponse(['data' => Presenter::redirectRule($rule)], 201);
    }

    /** One of a project's redirect rules (§8.11.2). */
    public function show(Request $request, string $project, string $rule): JsonResponse
    {
        $resolved = $this->locate(Project::class, $project);

        /** @var RedirectRule $found */
        $found = $this->locateWithin(RedirectRule::class, $rule, 'project_id', $resolved->id);

        return new JsonResponse(['data' => Presenter::redirectRule($found)]);
    }

    /**
     * Enable or disable a rule.
     *
     * The one in-place change {@see Redirects} offers, and the one §8.11.2's
     * `enabled` column exists for: "turn this off and see whether anything
     * breaks" is the common operation, and a deleted rule takes its position
     * with it.
     */
    public function update(Request $request, string $project, string $rule): JsonResponse
    {
        $validated = $request->validate([
            'enabled' => ['required', 'boolean'],
        ]);

        $resolved = $this->locate(Project::class, $project);

        /** @var RedirectRule $found */
        $found = $this->locateWithin(RedirectRule::class, $rule, 'project_id', $resolved->id);

        $updated = $this->redirects->setEnabled($found, (bool) $validated['enabled'], $this->actor($request));

        return new JsonResponse(['data' => Presenter::redirectRule($updated)]);
    }

    /** Delete one of a project's redirect rules (§8.11.2). */
    public function destroy(Request $request, string $project, string $rule): JsonResponse
    {
        $resolved = $this->locate(Project::class, $project);

        /** @var RedirectRule $found */
        $found = $this->locateWithin(RedirectRule::class, $rule, 'project_id', $resolved->id);

        $this->redirects->delete($found, $this->actor($request));

        return new JsonResponse(null, 204);
    }
}
