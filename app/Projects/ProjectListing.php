<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Projects;

use App\Auth\Capability;
use App\Models\Organisation;
use App\Models\Project;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;

/**
 * 🛑 The projects a person may see listed in an organisation (§8.2.9, RM-615).
 *
 * Somebody who holds `organisation.view` ("View an organisation and its
 * projects") sees every project, as the organisation's members always have,
 * except one that opted out of organisation roles and that they cannot open:
 * §8.2.9's opt-out is about exactly them.
 * Anybody else is in the organisation only through a role on some project,
 * and sees the projects they may open and no other. An outside contractor
 * given one project saw every project's name, identifier and visibility, and
 * the JSON list returned each one's full representation, for projects whose
 * own page answered them 404.
 *
 * One rule for the dashboard's list, its JSON twin and the overview's counts,
 * so the three cannot disagree.
 */
final class ProjectListing
{
    /**
     * The organisation's projects this person may see listed, by slug.
     *
     * Scoped to the current organisation by §8.2.1's global scope.
     *
     * @return Collection<int, Project>
     */
    public static function for(?User $user, Organisation $organisation): Collection
    {
        $projects = Project::query()->orderBy('slug')->get();
        $member = self::seesEveryProject($user, $organisation);

        return $projects
            ->filter(static fn (Project $project): bool => ($member && $project->getAttribute('inherit_organisation_roles') !== false)
                || $user?->can(Capability::ProjectView->value, $project) === true)
            ->values();
    }

    /** Whether this person holds `organisation.view` here. */
    public static function seesEveryProject(?User $user, Organisation $organisation): bool
    {
        return $user?->can(Capability::OrganisationView->value, $organisation->id) === true;
    }
}
