<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Projects;

use App\Domains\DomainRefused;
use App\Domains\Domains;
use App\Domains\DomainVerifier;
use App\Http\Controllers\Projects\Concerns\ManagesProjectDomains;
use App\Models\Project;
use App\Projects\RefusalWording;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * "Check DNS now" on a project's domains page (§8.10.4, §17 P48 D2; RM-319).
 *
 * The API's `POST …/domains/{domain}/verify`, through the same
 * {@see Domains::prove()} (§8.19.1). `organisation.domain.manage`, because a
 * hostname is the organisation's. Its own controller because a dashboard
 * controller holds only the resource verbs.
 */
final class DomainVerificationController
{
    use ManagesProjectDomains;

    /** @param  Domains  $domains  the one place a domain's proof is recorded */
    public function __construct(private readonly Domains $domains) {}

    /**
     * Look for the domain's DNS record now (§8.10.4).
     *
     * @throws ValidationException when the record is not found yet
     */
    public function __invoke(Request $request, string $organisationSlug, Project $project, string $domain, DomainVerifier $verifier): RedirectResponse
    {
        $actor = $this->managing($request, $project);
        $resolved = $this->mountedDomain($project, $domain);

        try {
            $this->domains->prove($resolved, $verifier, $actor->id);
        } catch (DomainRefused $refused) {
            throw ValidationException::withMessages(['verify' => RefusalWording::domain($refused->identifier())]);
        }

        return back()->with('status', (string) __('dashboard.domains.verified', ['host' => $resolved->host]));
    }
}
