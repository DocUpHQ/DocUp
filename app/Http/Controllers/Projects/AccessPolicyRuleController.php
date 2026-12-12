<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Projects;

use App\Access\PolicyRefused;
use App\Access\ReaderPolicies;
use App\Http\Controllers\Projects\Concerns\AuthorisesAccessConfiguration;
use App\Models\Project;
use App\Support\Uuid;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Add and remove reader-policy rules from the Access screen (§8.12.9; Phase
 * 42, O-01).
 *
 * 🛑 **Satisfiability errors are shown, not swallowed.** §8.12.7's check runs
 * in {@see ReaderPolicies::addRule()} when the rule is written, and its reason
 * code comes back as the form's error — `requirement.malformed`,
 * `requirement.unsatisfiable` — so the operator learns at the form why the
 * rule could never admit anyone, instead of learning it from readers.
 */
final class AccessPolicyRuleController
{
    use AuthorisesAccessConfiguration;

    /** @param  ReaderPolicies  $policies  each project's reader policy */
    public function __construct(private readonly ReaderPolicies $policies) {}

    /**
     * Add a rule to the project's reader policy, showing why one that could never match is refused
     * (§8.12.7).
     */
    public function store(Request $request, string $organisationSlug, Project $project): RedirectResponse
    {
        $actor = $this->authoriseAccess($request, $project);

        $validated = $request->validate([
            'label' => ['required', 'string', 'max:120'],
            'effect' => ['required', 'string', 'in:allow,deny'],
            'requirement' => ['required', 'json'],
            'versions' => ['nullable', 'string', 'max:1000'],
            'paths' => ['nullable', 'string', 'max:2000'],
        ]);

        $requirement = json_decode((string) $validated['requirement'], true);

        if (! is_array($requirement)) {
            return back()->withErrors(['rule' => 'requirement.malformed: the requirement must be a JSON object']);
        }

        try {
            /** @var array<string, mixed> $requirement */
            $this->policies->addRule(
                project: $project,
                label: (string) $validated['label'],
                allow: $validated['effect'] === 'allow',
                requirement: $requirement,
                versionSlugs: self::list($validated['versions'] ?? null),
                pathPatterns: self::list($validated['paths'] ?? null),
                actorId: $actor->id,
            );
        } catch (PolicyRefused $refused) {
            return back()->withErrors(['rule' => $refused->identifier().': '.$refused->getMessage()]);
        }

        return back()->with('status', 'rule-added');
    }

    /** Delete a rule from the project's reader policy (§8.12.9). */
    public function destroy(Request $request, string $organisationSlug, Project $project, string $rule): RedirectResponse
    {
        $actor = $this->authoriseAccess($request, $project);
        $id = Uuid::tryToBytes($rule);

        if ($id === null || ! $this->policies->removeRule($project, $id, $actor->id)) {
            abort(404);
        }

        return back()->with('status', 'rule-removed');
    }

    /**
     * A comma- or newline-separated field as a list, without empties.
     *
     * @return list<string>
     */
    private static function list(mixed $value): array
    {
        if (! is_string($value)) {
            return [];
        }

        return array_values(array_filter(array_map('trim', preg_split('/[\n,]+/', $value) ?: []), static fn (string $item): bool => $item !== ''));
    }
}
