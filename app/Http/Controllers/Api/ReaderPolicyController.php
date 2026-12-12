<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Access\ReaderPolicies;
use App\Api\Presenter;
use App\Http\Controllers\Api\Concerns\ResolvesApiSubjects;
use App\Http\Controllers\Api\Concerns\ResolvesTokenActor;
use App\Models\Project;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * §8.19.1's "reader policies": a project's policy (§8.12.9; Phase 42, RM-2,
 * RM-26). Its rules are {@see ReaderPolicyRuleController}'s.
 *
 * Every write goes through {@see ReaderPolicies}, which refuses an
 * unsatisfiable or over-wide rule with §8.12.7's reason codes (422), moves the
 * authorisation epoch and audits, and which is the one reader of the policy
 * tables. Nothing here reads or writes a policy row itself.
 */
final class ReaderPolicyController
{
    use ResolvesApiSubjects;
    use ResolvesTokenActor;

    /** @param  ReaderPolicies  $policies  each project's reader policy */
    public function __construct(private readonly ReaderPolicies $policies) {}

    /** The project's policy, or 404 when it has none. */
    public function show(Request $request, string $project): JsonResponse
    {
        $resolved = $this->locate(Project::class, $project);
        $policy = $this->policies->policyRow($resolved) ?? throw $this->notFound();

        return new JsonResponse(['data' => Presenter::readerPolicy($policy, $this->policies->generationOf($resolved))]);
    }

    /**
     * Give the project a policy: fail closed and default deny, by
     * construction. 201 with the new policy; a project that has one keeps it
     * and answers 200, so re-applying a configuration is idempotent.
     */
    public function store(Request $request, string $project): JsonResponse
    {
        $resolved = $this->locate(Project::class, $project);

        $validated = $request->validate([
            'allow_network_only_access' => ['sometimes', 'boolean'],
        ]);

        $existing = $this->policies->policyRow($resolved);

        if ($existing !== null) {
            return new JsonResponse(['data' => Presenter::readerPolicy($existing, $this->policies->generationOf($resolved))]);
        }

        $this->policies->createFor(
            project: $resolved,
            allowNetworkOnlyAccess: (bool) ($validated['allow_network_only_access'] ?? false),
            actorId: $this->actor($request),
        );

        $created = $this->policies->policyRow($resolved) ?? throw $this->notFound();

        return new JsonResponse(['data' => Presenter::readerPolicy($created, $this->policies->generationOf($resolved))], 201);
    }
}
