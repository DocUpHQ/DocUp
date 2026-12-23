<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Http\Controllers\Dashboard;

use App\Auth\Capability;
use App\Mcp\AgentAccess;
use App\Mcp\AgentAccessView;
use App\Models\Organisation;
use App\Models\User;
use App\OAuth\AuthorizationRequests;
use App\OAuth\ClientApprovals;
use App\OAuth\ConnectedAgents;
use App\OAuth\EnterpriseAuthorization;
use App\OAuth\Grants;
use App\OAuth\OAuthIssuer;
use App\OAuth\RegisteredClients;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * An organisation's "AI agents" page (§8.24.1, §8.24.13): whether AI agents
 * may read the organisation's documentation through its MCP endpoint, and
 * which projects that means.
 *
 * `organisation.update`, because turning agent access on is deciding where
 * the organisation's documentation may be sent (§19/63). The page says what
 * the installation allows too, so an administrator who turns access on while
 * the operator has MCP off is told why nothing happens.
 */
final class OrganisationAgentsController
{
    /**
     * @param  AgentAccess  $access  the one writer of the setting
     * @param  AgentAccessView  $view  the shape the API answers with too
     */
    public function __construct(
        private readonly AgentAccess $access,
        private readonly AgentAccessView $view,
        private readonly ClientApprovals $approvals,
        private readonly RegisteredClients $clients,
        private readonly ConnectedAgents $agents,
        private readonly EnterpriseAuthorization $enterprise,
        private readonly OAuthIssuer $issuer,
    ) {}

    /** The organisation's agent access, the installation's switches and the endpoint's address. */
    public function show(Request $request): Response
    {
        $organisation = $this->authorised($request);

        return Inertia::render('Organisations/Agents', [
            'organisation' => ['slug' => $organisation->slug, 'name' => $organisation->name],
            'access' => $this->view->organisation($organisation, $request->getSchemeAndHttpHost()),
            // §8.24.11 and §8.24.13: which applications, who decided, and what is connected now.
            'policy' => ['client_policy' => ClientApprovals::policy($organisation), 'grant_days' => Grants::days($organisation), 'grant_days_max' => Grants::GRANT_DAYS_MAX],
            // §8.24.12, with what the provider's administrator needs to be told.
            'identity_provider' => $this->enterprise->view($organisation) + [
                'audience' => $this->issuer->issuer($request),
                'resource' => $this->issuer->resourceFor($request, $organisation),
                'scope' => AuthorizationRequests::SCOPE,
            ],
            'approvals' => $this->approvals->all($organisation),
            'clients' => $this->clients->all($organisation),
            'connections' => $this->agents->ofOrganisation($organisation),
            // 🛑 A new client's secret, on this response and no later one.
            'registered' => $request->session()->get('agents_client'),
            'status' => $request->session()->get('agents_status'),
            'saved' => $request->session()->get('agents_saved') === true,
            // §9.5.2: every string on the page, from the message file (RM-71).
            't' => __('dashboard.organisation_agents'),
        ]);
    }

    /** Set the organisation's agent access, audited. */
    public function update(Request $request): RedirectResponse
    {
        $organisation = $this->authorised($request);

        $validated = $request->validate([
            'agent_access' => ['required', 'string', Rule::in(AgentAccess::ORGANISATION)],
        ]);

        $this->access->setOrganisation($organisation, (string) $validated['agent_access'], $request->user()?->id);

        return back()->with('agents_saved', true);
    }

    private function authorised(Request $request): Organisation
    {
        $organisation = $request->attributes->get('organisation');
        $user = $request->user();

        abort_unless(
            $organisation instanceof Organisation && $user instanceof User
                && $user->can(Capability::OrganisationUpdate->value, $organisation->id) === true,
            404,
        );

        return $organisation;
    }
}
