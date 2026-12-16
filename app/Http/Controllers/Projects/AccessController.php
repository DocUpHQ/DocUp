<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Projects;

use App\Access\AccessLeaf;
use App\Access\ReaderPolicies;
use App\Api\Presenter;
use App\Auth\Providers\Bindings;
use App\Auth\Providers\ReaderCredentials;
use App\Http\Controllers\Projects\Concerns\AuthorisesAccessConfiguration;
use App\Models\Project;
use App\Projects\ProjectNavigation;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The project's Access screen: bindings, reader policy and share links on one
 * page (§8.12; RM-2 C-01, RM-22 O-01).
 *
 * Every write it offers goes to a small controller beside this one, and each
 * of those calls the same service the API and the CLI call — so the three
 * ways in refuse the same things with the same reason codes.
 *
 * 🛑 **The red banner** (§8.12.19): "A zero-rule policy MUST deny with a red
 * banner." The page is given `policy.rules === []` as a fact and paints the
 * banner from it; nothing here decides access, it only tells the operator
 * that the policy they wrote refuses everyone.
 *
 * 🛑 **No "make public" beside a degraded binding** (§8.12.19). The page
 * offers a degraded binding a probe and a state change, never a visibility
 * change — the way out of a broken provider is to fix it, not to open the
 * project.
 */
final class AccessController
{
    use AuthorisesAccessConfiguration;

    /**
     * The project's Access screen: its bindings, reader policy and share links on one page (§8.12).
     */
    public function show(
        Request $request,
        string $organisationSlug,
        Project $project,
        Bindings $bindings,
        ReaderPolicies $policies,
        ReaderCredentials $credentials,
    ): Response {
        $this->authoriseAccess($request, $project);

        $bindingRows = array_map(
            static fn (\stdClass $row): array => Presenter::binding($row),
            $bindings->rowsForProject($project),
        );

        $policy = $policies->policyRow($project);

        return Inertia::render('Projects/Access', [
            'nav' => ProjectNavigation::for($request->user(), $organisationSlug, $project, 'access'),
            'organisation' => ['slug' => $organisationSlug],
            'project' => [
                'uuid' => $project->uuid,
                'slug' => $project->slug,
                'name' => $project->name,
                'visibility' => $project->visibility,
            ],
            'bindings' => $bindingRows,
            'policy' => $policy === null ? null : [
                ...Presenter::readerPolicy($policy, $policies->generationOf($project)),
                'rules' => array_map(
                    static fn (\stdClass $rule): array => Presenter::readerPolicyRule($rule),
                    $policies->ruleRows($project),
                ),
            ],
            'requirementChoices' => self::requirementChoices($bindingRows),
            'shareLinks' => array_map(
                static fn (\stdClass $row): array => Presenter::shareCredential($row),
                $credentials->rowsForProject($project),
            ),
            // Shown once, straight after issue, then gone from the session.
            'issuedSecret' => $request->session()->get('access.issued_secret'),
            'status' => $request->session()->get('status'),
            // §9.5.2: the page's copy comes from the message file (RM-71).
            't' => __('dashboard.access'),
        ]);
    }

    /**
     * The requirements an operator can pick for a rule without writing JSON:
     * everyone, or one leaf per binding, each classified by §8.12.17's driver
     * table exactly as {@see ReaderPolicies::addRule()} will check it.
     *
     * @param  list<array<string, mixed>>  $bindings
     * @return list<array{label: string, requirement: array<string, string>}>
     */
    private static function requirementChoices(array $bindings): array
    {
        $choices = [['label' => 'Everyone (public)', 'requirement' => ['leaf' => AccessLeaf::Public->value]]];

        foreach ($bindings as $binding) {
            $type = is_string($binding['type'] ?? null) ? $binding['type'] : '';
            $leaf = AccessLeaf::forDriver($type);

            if ($leaf === null || ! is_string($binding['id'] ?? null) || ! is_string($binding['name'] ?? null)) {
                continue;
            }

            $choices[] = [
                'label' => $binding['name'].' ('.$type.')',
                'requirement' => ['leaf' => $leaf->value, 'driver' => $type, 'binding_id' => $binding['id']],
            ];
        }

        return $choices;
    }
}
