<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Access\PolicyRefused;
use App\Access\ReaderPolicies;
use App\Api\Presenter;
use App\Http\Controllers\Api\Concerns\ResolvesApiSubjects;
use App\Http\Controllers\Api\Concerns\ResolvesTokenActor;
use App\Models\Project;
use App\Support\Uuid;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The rules of a project's reader policy, first match wins (§8.12.9; Phase
 * 42, RM-2, RM-26).
 *
 * 🛑 A rule is parsed and checked when it is written ({@see ReaderPolicies}):
 * an unsatisfiable requirement, a public cache directive on an identity rule
 * or a rule beyond the cap is refused with §8.12.7's reason code, 422, and
 * nothing is stored. Adding or removing a rule moves the project's policy
 * generation and authorisation epoch, so no cached reader decision outlives
 * it.
 */
final class ReaderPolicyRuleController
{
    use ResolvesApiSubjects;
    use ResolvesTokenActor;

    /** @param  ReaderPolicies  $policies  each project's reader policy */
    public function __construct(private readonly ReaderPolicies $policies) {}

    /** The rules of a project's reader policy, in the order they match (§8.12.9). */
    public function index(Request $request, string $project): JsonResponse
    {
        $resolved = $this->locate(Project::class, $project);

        if ($this->policies->policyRow($resolved) === null) {
            throw $this->notFound();
        }

        return new JsonResponse([
            'data' => array_map(
                static fn (\stdClass $rule): array => Presenter::readerPolicyRule($rule),
                $this->policies->ruleRows($resolved),
            ),
        ]);
    }

    /**
     * Append (or place) one rule.
     *
     * @throws PolicyRefused 422 with §8.12.7's reason code
     */
    public function store(Request $request, string $project): JsonResponse
    {
        $resolved = $this->locate(Project::class, $project);

        $validated = $request->validate([
            'label' => ['required', 'string', 'max:120'],
            'effect' => ['required', 'string', 'in:allow,deny'],
            'requirement' => ['present', 'array'],
            'versions' => ['sometimes', 'array'],
            'versions.*' => ['string', 'max:190'],
            'languages' => ['sometimes', 'array'],
            'languages.*' => ['string', 'max:32'],
            'paths' => ['sometimes', 'array'],
            'paths.*' => ['string', 'max:512'],
            'public_cache' => ['sometimes', 'boolean'],
            'listed' => ['sometimes', 'nullable', 'boolean'],
            'shadow' => ['sometimes', 'boolean'],
            'position' => ['sometimes', 'integer', 'min:1', 'max:65535'],
            'grant_ttl_seconds' => ['sometimes', 'integer', 'min:1', 'max:65535'],
        ]);

        /** @var array<string, mixed> $requirement */
        $requirement = $validated['requirement'];
        /** @var list<string> $versions */
        $versions = array_values($validated['versions'] ?? []);
        /** @var list<string> $languages */
        $languages = array_values($validated['languages'] ?? []);
        /** @var list<string> $paths */
        $paths = array_values($validated['paths'] ?? []);

        $id = $this->policies->addRule(
            project: $resolved,
            label: (string) $validated['label'],
            allow: $validated['effect'] === 'allow',
            requirement: $requirement,
            versionSlugs: $versions,
            languages: $languages,
            pathPatterns: $paths,
            publicCacheMode: (bool) ($validated['public_cache'] ?? false),
            listedOverride: array_key_exists('listed', $validated) && $validated['listed'] !== null ? (bool) $validated['listed'] : null,
            shadow: (bool) ($validated['shadow'] ?? false),
            position: isset($validated['position']) ? (int) $validated['position'] : null,
            grantTtlSeconds: isset($validated['grant_ttl_seconds']) ? (int) $validated['grant_ttl_seconds'] : null,
            actorId: $this->actor($request),
        );

        $rule = $this->policies->ruleRow($id) ?? throw $this->notFound();

        return new JsonResponse(['data' => Presenter::readerPolicyRule($rule)], 201);
    }

    /** Delete one rule from a project's reader policy (§8.12.9). */
    public function destroy(Request $request, string $project, string $readerRule): JsonResponse
    {
        $resolved = $this->locate(Project::class, $project);
        $id = Uuid::tryToBytes($readerRule);

        if ($id === null || ! $this->policies->removeRule($resolved, $id, $this->actor($request))) {
            throw $this->notFound();
        }

        return new JsonResponse(null, 204);
    }
}
