<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Projects\Concerns;

use App\Auth\Capability;
use App\Models\Domain;
use App\Models\DomainMount;
use App\Models\Project;
use App\Models\User;
use App\Support\Uuid;
use Illuminate\Http\Request;

/**
 * Who may change a project's addresses, and which of its domains was named
 * (§8.10, §17 P48 D2; RM-319).
 *
 * Shared by the domains page and the DNS check, so both answer the same way
 * to the same wrong reference.
 */
trait ManagesProjectDomains
{
    /**
     * 🛑 §8.2.2: 404, not 403. The subject is the organisation, because the
     * hostname is the organisation's.
     */
    private function managing(Request $request, Project $project): User
    {
        $actor = $request->user();

        abort_unless(
            $actor instanceof User
                && $actor->can(Capability::OrganisationDomainManage->value, $project->organisation_id) === true,
            404,
        );

        return $actor;
    }

    /**
     * A domain this project is mounted on, by its identifier. One the project
     * is not on is a 404 here, whoever holds it.
     */
    private function mountedDomain(Project $project, string $reference): Domain
    {
        $id = Uuid::tryToBytes($reference);

        $domain = $id === null ? null : Domain::query()
            ->whereKey($id)
            ->whereIn('id', DomainMount::query()->where('project_id', $project->id)->select('domain_id'))
            ->first();

        abort_unless($domain instanceof Domain, 404);

        return $domain;
    }
}
