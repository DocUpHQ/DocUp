<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Organisations;

use App\Auth\Capability;
use App\Domains\DomainRefused;
use App\Domains\Domains;
use App\Domains\DomainVerifier;
use App\Http\Controllers\Organisations\Concerns\ManagesOrganisationDomains;
use App\Projects\RefusalWording;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * "Check DNS now" on the organisation's domains page (§8.10.4, §17 P48 D3;
 * RM-320): the same proof `POST /api/v3/domains/{id}/verify` runs.
 */
final class OrganisationDomainVerificationController
{
    use ManagesOrganisationDomains;

    /** @param  Domains  $domains  proves domains (§8.10.4) */
    public function __construct(private readonly Domains $domains) {}

    /**
     * Look for the domain's DNS record now, and say what was found.
     *
     * @throws NotFoundHttpException when the person may not manage the organisation's domains, or there is no such domain
     * @throws ValidationException when the proof was not found, in words
     */
    public function __invoke(Request $request, string $organisationSlug, string $domain, DomainVerifier $verifier): RedirectResponse
    {
        [$actor] = $this->domainsHolder($request, Capability::OrganisationDomainManage);
        $resolved = $this->ownDomain($domain);

        try {
            $this->domains->prove($resolved, $verifier, $actor->id);
        } catch (DomainRefused $refused) {
            throw ValidationException::withMessages(['verify' => RefusalWording::domain($refused->identifier())]);
        }

        return back()->with('status', (string) __('dashboard.org_domains.verified', ['host' => $resolved->host]));
    }
}
