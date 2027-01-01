<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

use App\Auth\Capability;
use App\Http\Controllers\Api\AgentAccessController;
use App\Http\Controllers\Api\AgentApprovalsController;
use App\Http\Controllers\Api\AgentClientPolicyController;
use App\Http\Controllers\Api\AgentClientsController;
use App\Http\Controllers\Api\AgentConnectionsController;
use App\Http\Controllers\Api\AgentExposureController;
use App\Http\Controllers\Api\AgentIdentityProviderController;
use App\Http\Controllers\Api\AgentUsageController;
use App\Http\Controllers\Api\AiCrawlerPolicyController;
use App\Http\Controllers\Api\ApiReferenceRendererController;
use App\Http\Controllers\Api\ApiReferenceSettingsController;
use App\Http\Controllers\Api\ApiReferenceTryItOutController;
use App\Http\Controllers\Api\ApiTokenController;
use App\Http\Controllers\Api\ApiTokenRotationController;
use App\Http\Controllers\Api\AuditEventController;
use App\Http\Controllers\Api\AutomationRuleController;
use App\Http\Controllers\Api\BindingProbeController;
use App\Http\Controllers\Api\BindingSecretsController;
use App\Http\Controllers\Api\BindingTestLoginController;
use App\Http\Controllers\Api\BindingTransitionController;
use App\Http\Controllers\Api\BrandingTokenController;
use App\Http\Controllers\Api\BuildCancelController;
use App\Http\Controllers\Api\BuildController;
use App\Http\Controllers\Api\BuildLogController;
use App\Http\Controllers\Api\BuildScheduleController;
use App\Http\Controllers\Api\CollectionController;
use App\Http\Controllers\Api\CollectionProjectController;
use App\Http\Controllers\Api\ComponentCeilingController;
use App\Http\Controllers\Api\ComponentController;
use App\Http\Controllers\Api\ComponentGrantController;
use App\Http\Controllers\Api\ComponentMountController;
use App\Http\Controllers\Api\ComponentSourceController;
use App\Http\Controllers\Api\ComponentVariableController;
use App\Http\Controllers\Api\DefaultVersionController;
use App\Http\Controllers\Api\DiscoveryController;
use App\Http\Controllers\Api\DomainClaimController;
use App\Http\Controllers\Api\DomainClaimProofController;
use App\Http\Controllers\Api\DomainController;
use App\Http\Controllers\Api\DomainMountController;
use App\Http\Controllers\Api\DomainProofController;
use App\Http\Controllers\Api\GroupMappingController;
use App\Http\Controllers\Api\HeaderPolicyController;
use App\Http\Controllers\Api\HeldChangeController;
use App\Http\Controllers\Api\HostedOwnerController;
use App\Http\Controllers\Api\HostedRepositoryController;
use App\Http\Controllers\Api\InvitationController;
use App\Http\Controllers\Api\NotificationSubscriptionController;
use App\Http\Controllers\Api\OpenApiController;
use App\Http\Controllers\Api\OrganisationBindingController;
use App\Http\Controllers\Api\OrganisationController;
use App\Http\Controllers\Api\OrganisationThemeAssetController;
use App\Http\Controllers\Api\OrganisationThemeRevisionController;
use App\Http\Controllers\Api\OrganisationThemeRevisionPreviewController;
use App\Http\Controllers\Api\OrganisationThemeRevisionPublicationController;
use App\Http\Controllers\Api\PolicySimulationController;
use App\Http\Controllers\Api\ProjectAnalyticsController;
use App\Http\Controllers\Api\ProjectBindingController;
use App\Http\Controllers\Api\ProjectController;
use App\Http\Controllers\Api\ProjectSearchController;
use App\Http\Controllers\Api\ProjectVisibilityController;
use App\Http\Controllers\Api\ReaderIdentitySessionsController;
use App\Http\Controllers\Api\ReaderPolicyController;
use App\Http\Controllers\Api\ReaderPolicyRuleController;
use App\Http\Controllers\Api\ReaderSessionsController;
use App\Http\Controllers\Api\RedirectRuleController;
use App\Http\Controllers\Api\RepositoryController;
use App\Http\Controllers\Api\RepositoryCredentialController;
use App\Http\Controllers\Api\RepositoryWebhookController;
use App\Http\Controllers\Api\RoleAssignmentController;
use App\Http\Controllers\Api\ShareCredentialController;
use App\Http\Controllers\Api\TeamController;
use App\Http\Controllers\Api\TeamMemberController;
use App\Http\Controllers\Api\ThemeAssetController;
use App\Http\Controllers\Api\ThemeRevisionController;
use App\Http\Controllers\Api\ThemeRevisionPreviewController;
use App\Http\Controllers\Api\ThemeRevisionPublicationController;
use App\Http\Controllers\Api\VersionBuildController;
use App\Http\Controllers\Api\VersionController;
use App\Http\Controllers\Api\VersionManifestController;
use App\Http\Controllers\Api\VersionPinController;
use App\Http\Controllers\Api\VersionRollbackController;
use App\Http\Controllers\Api\VersionUploadController;
use App\Http\Controllers\Api\VersionVisibilityController;
use App\Http\Controllers\Api\WebhookDeliveryController;
use App\Http\Controllers\Api\WebhookDeliveryReplayController;
use App\Http\Controllers\Api\WebhookEndpointController;
use App\Http\Controllers\Api\WebhookEndpointRotationController;
use App\Http\Controllers\WebhookController;
use App\Search\SearchContract;
use Illuminate\Support\Facades\Route;

/*
|------------------------------------------------------------------------------
| REST API v3 (SPEC 8.19)
|------------------------------------------------------------------------------
| 🛑 v3, not v1. SPEC 8.19.1 names "REST API v3" and the version number is part
| of the Read the Docs compatibility story (SPEC 3, SPEC 20.4): an importer and a
| CI script written against RTD's v3 should find the shape it expects at the
| path it expects. Starting at v1 would have been a tidier-looking decision that
| made every migrated pipeline rewrite its URLs.
|
| Each endpoint arrives with the feature it describes, because SPEC 4.3 forbids
| an endpoint for a thing that does not exist yet.
|
| 🛑 No tenant appears in these paths. The token carries the organisation (see
| AuthenticateApiToken), which is what SPEC 8.9.4 requires: no request header or
| path segment is ever trusted to resolve a tenant.
*/

/*
 * The four every `api/v3` group runs first, in this order, for the reasons
 * given on the first group below. One list, so the build routes further down
 * cannot drift from it again: they ran none but the first, so they answered
 * during maintenance mode, on any host and without §8.14.16's headers
 * (RM-808, B22-8).
 */
$apiFront = ['docup.trust_proxies', 'docup.security_headers', 'docup.dashboard_host', 'docup.maintenance'];

Route::prefix('api/v3')
    /*
     * 🛑 `docup.maintenance` FIRST. §15.3 takes the API down with the dashboard
     * because the API writes - it publishes versions and rolls back pointers -
     * and running either against a schema mid-migration is the thing
     * maintenance mode exists to prevent. Ahead of `api.token` so a refused
     * request costs no token lookup, and so a 503 does not depend on a
     * credential table that may itself be mid-migration.
     *
     * 🛑 `docup.dashboard_host` before it (S2-02): §8.9.5's literal
     * host check. The API answers on the dashboard origin only, and a request
     * on any other host is refused before maintenance mode or a token is
     * consulted.
     *
     * `docup.security_headers` outermost of all (D1-02 and S2-21),
     * so every refusal above carries §8.14.16's headers too.
     *
     * 🛑 `docup.trust_proxies` before everything that reads the client's
     * address (RM-69, S1-09): `api.token`'s §8.13.6 CIDR binding and
     * `throttle:api`'s per-IP limit. Without it, behind the edge, both read
     * the edge's own address on every request.
     */
    ->middleware([...$apiFront, 'api.token', 'throttle:api'])
    ->group(function (): void {
        /*
         * §8.19.2's documented rate limits, and the credential's own
         * description. No `token.can:` — see the controller: a token refused a
         * description of itself refuses the operator the answer to why it is
         * being refused.
         */
        Route::get('/', DiscoveryController::class)->name('api.v3.discovery');

        /*
         * §8.19.1's OpenAPI document, generated from this route table. No
         * `token.can:` for the discovery document's reason: a narrow
         * credential refused the description of the endpoints it may not use
         * is refused the answer to why it is being refused.
         */
        Route::get('openapi.json', OpenApiController::class)->name('api.v3.openapi');

        Route::prefix('projects/{project}/versions/{version}')->group(function (): void {
            /*
             * SPEC 8.19.6's direct artifact upload. POST rather than PUT: each
             * upload creates a new build, so the call is not idempotent and
             * must not advertise itself as such - a CI system retrying a PUT on
             * a timeout would silently produce two builds either way, but with
             * POST it knows that is what it did.
             */
            Route::post('uploads', [VersionUploadController::class, 'store'])
                ->middleware('token.can:project.version.publish')
                ->name('api.v3.versions.uploads.store');

            /*
             * §8.8.7's held change (RM-366): a `manual` version's change is
             * published only when somebody approves it. The capability that
             * uploaded it decides it.
             */
            Route::post('held-change/{decision}', HeldChangeController::class)
                ->whereIn('decision', ['approve', 'reject'])
                ->middleware('token.can:project.version.publish')
                ->name('api.v3.versions.held-change');

            /*
             * RM-408: "Build now", for whoever may publish the version. §8.5.3's
             * `api` trigger, which §8.5.17's governor never refuses.
             */
            Route::post('builds', VersionBuildController::class)
                ->middleware('token.can:project.version.publish')
                ->name('api.v3.versions.builds.store');

            Route::post('rollback', VersionRollbackController::class)
                ->middleware('token.can:project.version.rollback')
                ->name('api.v3.versions.rollback');

            /*
             * Clearing a pin is part of the rollback decision, so it takes the
             * same capability. SPEC 8.8.5 says the pin blocks automatic
             * republication "until a human unpins" - whoever may withdraw
             * content is who may decide it is safe to publish again.
             */
            Route::delete('pin', [VersionPinController::class, 'destroy'])
                ->middleware('token.can:project.version.rollback')
                ->name('api.v3.versions.unpin');
        });

        /*
         * §8.5.23's cancellation. Inside the credentialed group, because
         * stopping somebody's build is a mutation and the anonymous
         * reader of §8.5.22 has no business doing it — the controller
         * asserts the credential again rather than relying on this
         * grouping alone.
         */
        Route::post('builds/{build}/cancel', BuildCancelController::class)
            ->middleware('token.can:project.version.publish')
            ->name('api.v3.builds.cancel');

        /*
         * 🛑 §8.16.10's "public search API".
         *
         * Inside the **credentialed** group, unlike the build-log endpoint
         * below. A build id is globally unique, so an anonymous caller naming
         * one addresses exactly one thing and `BuildAccess` can apply that
         * project's own policy. A project **slug** is unique only within an
         * organisation, so an anonymous search would have to resolve a tenant
         * from the path — which §8.9.4 forbids outright. Requiring a token
         * means the tenant comes from the credential, as it does for every
         * other route in this group.
         *
         * `project.view` and not a search-specific capability: §8.16.6 makes
         * search a view of documents that already have access rules, so a
         * caller who may view the project may search it, and a new capability
         * would be a second thing an operator has to grant for one permission.
         *
         * The project is a route segment because that is what
         * `RequireTokenCapability` resolves — see the controller's note on why
         * a query parameter would make the middleware check nothing.
         */
        Route::get(SearchContract::API_ROUTE, ProjectSearchController::class)
            ->middleware('token.can:'.Capability::ProjectView->value)
            ->name('api.v3.search');
        /*
        |----------------------------------------------------------------------
        | §8.19.1's resource floor
        |----------------------------------------------------------------------
        | 🛑 Every route here names its capability, and the pairing is tested
        | rather than reviewed. `TokenScopeTest` walks this table and fails if a
        | **project**-scoped capability sits on a route naming none of
        | `RequireTokenCapability::PROJECT_BEARING_PARAMETERS` — because
        | `ApiToken::reaches()` can only confine a narrowed token to a project
        | the route actually names, and a mismatch would make the scope check
        | pass vacuously. That is the §8.13.6 defect this phase opened with, so
        | the pairing is machine-checked from here on.
        |
        | 🛑 A **listing** takes `organisation.view`, not `project.view`. The
        | index enumerates the token's whole organisation (§8.2.1), so a token
        | scoped to one project has no business reading it — and because
        | `organisation.view` is organisation-scoped, `reaches()` refuses such a
        | token here without the route needing to know what a narrowed token is.
        | `project.view` on an unparameterised listing would have been the
        | vacuous pairing above.
        */
        Route::get('organisation', [OrganisationController::class, 'show'])
            ->middleware('token.can:'.Capability::OrganisationView->value)
            ->name('api.v3.organisation.show');

        Route::patch('organisation', [OrganisationController::class, 'update'])
            ->middleware('token.can:'.Capability::OrganisationUpdate->value)
            ->name('api.v3.organisation.update');

        // §8.24.1: the organisation's agent access, as the dashboard sets it.
        Route::get('organisation/agent-access', [AgentAccessController::class, 'index'])
            ->middleware('token.can:'.Capability::OrganisationView->value)
            ->name('api.v3.organisation.agent-access');

        Route::put('organisation/agent-access', [AgentAccessController::class, 'update'])
            ->middleware('token.can:'.Capability::OrganisationUpdate->value)
            ->name('api.v3.organisation.agent-access.update');

        // §8.24.11 and §8.24.13: AI applications and what is connected, as the dashboard has them.
        // 🛑 Who has connected what is for whoever may change it, not for every member.
        Route::get('organisation/agent-client-policy', [AgentClientPolicyController::class, 'index'])
            ->middleware('token.can:'.Capability::OrganisationView->value)
            ->name('api.v3.organisation.agent-client-policy');

        Route::put('organisation/agent-client-policy', [AgentClientPolicyController::class, 'update'])
            ->middleware('token.can:'.Capability::OrganisationUpdate->value)
            ->name('api.v3.organisation.agent-client-policy.update');

        // §8.24.12: names the organisation's identity providers, so for the same administrators as the connections.
        Route::get('organisation/agent-identity-provider', [AgentIdentityProviderController::class, 'index'])
            ->middleware('token.can:'.Capability::OrganisationUpdate->value)
            ->name('api.v3.organisation.agent-identity-provider');

        Route::put('organisation/agent-identity-provider', [AgentIdentityProviderController::class, 'update'])
            ->middleware('token.can:'.Capability::OrganisationUpdate->value)
            ->name('api.v3.organisation.agent-identity-provider.update');

        Route::get('organisation/agent-clients', [AgentClientsController::class, 'index'])
            ->middleware('token.can:'.Capability::OrganisationView->value)
            ->name('api.v3.organisation.agent-clients.index');

        Route::post('organisation/agent-clients', [AgentClientsController::class, 'store'])
            ->middleware('token.can:'.Capability::OrganisationUpdate->value)
            ->name('api.v3.organisation.agent-clients.store');

        Route::delete('organisation/agent-clients/{client}', [AgentClientsController::class, 'destroy'])
            ->middleware('token.can:'.Capability::OrganisationUpdate->value)
            ->name('api.v3.organisation.agent-clients.destroy');

        Route::get('organisation/agent-approvals', [AgentApprovalsController::class, 'index'])
            ->middleware('token.can:'.Capability::OrganisationUpdate->value)
            ->name('api.v3.organisation.agent-approvals.index');

        Route::put('organisation/agent-approvals/{approval}', [AgentApprovalsController::class, 'update'])
            ->middleware('token.can:'.Capability::OrganisationUpdate->value)
            ->name('api.v3.organisation.agent-approvals.update');

        Route::get('organisation/agent-connections', [AgentConnectionsController::class, 'index'])
            ->middleware('token.can:'.Capability::OrganisationUpdate->value)
            ->name('api.v3.organisation.agent-connections.index');

        Route::delete('organisation/agent-connections/{connection}', [AgentConnectionsController::class, 'destroy'])
            ->middleware('token.can:'.Capability::OrganisationUpdate->value)
            ->name('api.v3.organisation.agent-connections.destroy');

        // §8.24.14: names people, so for the same administrators as the connections.
        Route::get('organisation/agent-usage', [AgentUsageController::class, 'show'])
            ->middleware('token.can:'.Capability::OrganisationUpdate->value)
            ->name('api.v3.organisation.agent-usage');

        Route::get('projects', [ProjectController::class, 'index'])
            ->middleware('token.can:'.Capability::OrganisationView->value)
            ->name('api.v3.projects.index');

        /*
         * 🛑 `project.create` is **organisation**-scoped despite its name, and
         * this route is why that is a `match` arm in `Capability` rather than a
         * prefix comparison: its subject is the organisation, because the
         * project does not exist yet. A derivation from the namespace would
         * classify it as project-scoped and then refuse every token on a route
         * that names no project — creation would be unreachable.
         */
        Route::post('projects', [ProjectController::class, 'store'])
            ->middleware('token.can:'.Capability::ProjectCreate->value)
            ->name('api.v3.projects.store');

        Route::get('projects/{project}', [ProjectController::class, 'show'])
            ->middleware('token.can:'.Capability::ProjectView->value)
            ->name('api.v3.projects.show');

        Route::patch('projects/{project}', [ProjectController::class, 'update'])
            ->middleware('token.can:'.Capability::ProjectUpdate->value)
            ->name('api.v3.projects.update');

        /*
         * Its own route and its own capability. §12.2 separates
         * `project.visibility.update` from `project.update` because changing
         * who may read documentation is not the same act as renaming it — and
         * folding it into the `PATCH` body would have granted the second to
         * everyone holding the first.
         */
        Route::put('projects/{project}/visibility', ProjectVisibilityController::class)
            ->middleware('token.can:'.Capability::ProjectVisibilityUpdate->value)
            ->name('api.v3.projects.visibility');

        /*
         * 🛑 §8.23.4's renderer, per project and per reference, through the
         * dashboard's service (§8.19.1's parity). Reads need `project.view`,
         * writes `project.update`, as the dashboard's page does.
         */
        Route::get('projects/{project}/api-references', [ApiReferenceSettingsController::class, 'index'])
            ->middleware('token.can:'.Capability::ProjectView->value)
            ->name('api.v3.projects.api-references');

        Route::put('projects/{project}/api-references/renderer', [ApiReferenceSettingsController::class, 'update'])
            ->middleware('token.can:'.Capability::ProjectUpdate->value)
            ->name('api.v3.projects.api-references.renderer');

        Route::put('projects/{project}/api-references/{component}/{reference}/renderer', ApiReferenceRendererController::class)
            ->middleware('token.can:'.Capability::ProjectUpdate->value)
            ->name('api.v3.projects.api-references.reference');

        // §8.23.7: "Try it out", per reference, refused for this installation's own origins.
        Route::put('projects/{project}/api-references/{component}/{reference}/try-it-out', ApiReferenceTryItOutController::class)
            ->middleware('token.can:'.Capability::ProjectUpdate->value)
            ->name('api.v3.projects.api-references.try-it-out');

        /*
         * §8.24.17's AI crawler policy, through the dashboard's service
         * (§8.19.1's parity). Reads need `project.view`, writes
         * `project.update`, as the dashboard's page does.
         */
        Route::get('projects/{project}/ai-crawlers', [AiCrawlerPolicyController::class, 'index'])
            ->middleware('token.can:'.Capability::ProjectView->value)
            ->name('api.v3.projects.ai-crawlers');

        Route::put('projects/{project}/ai-crawlers', [AiCrawlerPolicyController::class, 'update'])
            ->middleware('token.can:'.Capability::ProjectUpdate->value)
            ->name('api.v3.projects.ai-crawlers.update');

        // §8.24.1: the project's exposure to agents, as the dashboard sets it.
        Route::get('projects/{project}/agent-exposure', [AgentExposureController::class, 'index'])
            ->middleware('token.can:'.Capability::ProjectView->value)
            ->name('api.v3.projects.agent-exposure');

        Route::put('projects/{project}/agent-exposure', [AgentExposureController::class, 'update'])
            ->middleware('token.can:'.Capability::ProjectUpdate->value)
            ->name('api.v3.projects.agent-exposure.update');

        /*
         * §8.19.1's access families (RM-2, RM-26): a project's
         * authentication bindings, its reader policy and its share
         * credentials. 🛑 Every write needs `project.visibility.update`, the
         * capability that already decides who may change who can read the
         * project: a binding, a rule and a share link each do exactly that.
         * Reads need `project.view`; no read returns a secret.
         */
        Route::get('projects/{project}/bindings', [ProjectBindingController::class, 'index'])
            ->middleware('token.can:'.Capability::ProjectView->value)
            ->name('api.v3.projects.bindings.index');

        Route::post('projects/{project}/bindings', [ProjectBindingController::class, 'store'])
            ->middleware('token.can:'.Capability::ProjectVisibilityUpdate->value)
            ->name('api.v3.projects.bindings.store');

        Route::get('projects/{project}/bindings/{binding}', [ProjectBindingController::class, 'show'])
            ->middleware('token.can:'.Capability::ProjectView->value)
            ->name('api.v3.projects.bindings.show');

        Route::put('projects/{project}/bindings/{binding}/secrets', BindingSecretsController::class)
            ->middleware('token.can:'.Capability::ProjectVisibilityUpdate->value)
            ->name('api.v3.projects.bindings.secrets');

        Route::post('projects/{project}/bindings/{binding}/probe', BindingProbeController::class)
            ->middleware('token.can:'.Capability::ProjectVisibilityUpdate->value)
            ->name('api.v3.projects.bindings.probe');

        Route::post('projects/{project}/bindings/{binding}/transition', BindingTransitionController::class)
            ->middleware('token.can:'.Capability::ProjectVisibilityUpdate->value)
            ->name('api.v3.projects.bindings.transition');

        Route::post('projects/{project}/bindings/{binding}/test-login', BindingTestLoginController::class)
            ->middleware('token.can:'.Capability::ProjectVisibilityUpdate->value)
            ->name('api.v3.projects.bindings.test-login');

        // §8.13.7's group mappings, as `docup:auth:map-group` makes them (RM-817).
        Route::get('projects/{project}/bindings/{binding}/group-mappings', [GroupMappingController::class, 'index'])
            ->middleware('token.can:'.Capability::ProjectView->value)
            ->name('api.v3.projects.bindings.group-mappings.index');

        Route::post('projects/{project}/bindings/{binding}/group-mappings', [GroupMappingController::class, 'store'])
            ->middleware('token.can:'.Capability::ProjectVisibilityUpdate->value)
            ->name('api.v3.projects.bindings.group-mappings.store');

        Route::delete('projects/{project}/bindings/{binding}/group-mappings/{mapping}', [GroupMappingController::class, 'destroy'])
            ->middleware('token.can:'.Capability::ProjectVisibilityUpdate->value)
            ->name('api.v3.projects.bindings.group-mappings.destroy');

        Route::delete('projects/{project}/bindings/{binding}', [ProjectBindingController::class, 'destroy'])
            ->middleware('token.can:'.Capability::ProjectVisibilityUpdate->value)
            ->name('api.v3.projects.bindings.destroy');

        /*
         * §8.12.3's organisation-wide bindings (RM-372): the project family
         * above, at the token's organisation, sharing its lifecycle routes.
         * Reads need `organisation.view`; every write `organisation.update`,
         * because an organisation-wide binding decides who signs in to every
         * project it has.
         */
        Route::get('organisation/bindings', [OrganisationBindingController::class, 'index'])
            ->middleware('token.can:'.Capability::OrganisationView->value)
            ->name('api.v3.organisation.bindings.index');

        Route::post('organisation/bindings', [OrganisationBindingController::class, 'store'])
            ->middleware('token.can:'.Capability::OrganisationUpdate->value)
            ->name('api.v3.organisation.bindings.store');

        Route::get('organisation/bindings/{binding}', [OrganisationBindingController::class, 'show'])
            ->middleware('token.can:'.Capability::OrganisationView->value)
            ->name('api.v3.organisation.bindings.show');

        Route::put('organisation/bindings/{binding}/secrets', BindingSecretsController::class)
            ->middleware('token.can:'.Capability::OrganisationUpdate->value)
            ->name('api.v3.organisation.bindings.secrets');

        Route::post('organisation/bindings/{binding}/probe', BindingProbeController::class)
            ->middleware('token.can:'.Capability::OrganisationUpdate->value)
            ->name('api.v3.organisation.bindings.probe');

        Route::post('organisation/bindings/{binding}/transition', BindingTransitionController::class)
            ->middleware('token.can:'.Capability::OrganisationUpdate->value)
            ->name('api.v3.organisation.bindings.transition');

        Route::post('organisation/bindings/{binding}/test-login', BindingTestLoginController::class)
            ->middleware('token.can:'.Capability::OrganisationUpdate->value)
            ->name('api.v3.organisation.bindings.test-login');

        Route::get('organisation/bindings/{binding}/group-mappings', [GroupMappingController::class, 'index'])
            ->middleware('token.can:'.Capability::OrganisationView->value)
            ->name('api.v3.organisation.bindings.group-mappings.index');

        Route::post('organisation/bindings/{binding}/group-mappings', [GroupMappingController::class, 'store'])
            ->middleware('token.can:'.Capability::OrganisationUpdate->value)
            ->name('api.v3.organisation.bindings.group-mappings.store');

        Route::delete('organisation/bindings/{binding}/group-mappings/{mapping}', [GroupMappingController::class, 'destroy'])
            ->middleware('token.can:'.Capability::OrganisationUpdate->value)
            ->name('api.v3.organisation.bindings.group-mappings.destroy');

        Route::delete('organisation/bindings/{binding}', [OrganisationBindingController::class, 'destroy'])
            ->middleware('token.can:'.Capability::OrganisationUpdate->value)
            ->name('api.v3.organisation.bindings.destroy');

        /*
         * §8.12.15's revocation, now (RM-373): every reader session on a
         * project, under the capability that decides who reads it; every
         * session one reader holds, under the organisation's, because a
         * reader may read any of its projects.
         */
        Route::post('projects/{project}/reader-sessions/revoke', ReaderSessionsController::class)
            ->middleware('token.can:'.Capability::ProjectVisibilityUpdate->value)
            ->name('api.v3.projects.reader-sessions.revoke');

        Route::post('reader-identities/{identity}/sessions/revoke', ReaderIdentitySessionsController::class)
            ->middleware('token.can:'.Capability::OrganisationUpdate->value)
            ->name('api.v3.reader-identities.sessions.revoke');

        Route::get('projects/{project}/reader-policy', [ReaderPolicyController::class, 'show'])
            ->middleware('token.can:'.Capability::ProjectView->value)
            ->name('api.v3.projects.reader-policy.show');

        Route::post('projects/{project}/reader-policy', [ReaderPolicyController::class, 'store'])
            ->middleware('token.can:'.Capability::ProjectVisibilityUpdate->value)
            ->name('api.v3.projects.reader-policy.store');

        Route::get('projects/{project}/reader-policy/rules', [ReaderPolicyRuleController::class, 'index'])
            ->middleware('token.can:'.Capability::ProjectView->value)
            ->name('api.v3.projects.reader-policy.rules.index');

        Route::post('projects/{project}/reader-policy/rules', [ReaderPolicyRuleController::class, 'store'])
            ->middleware('token.can:'.Capability::ProjectVisibilityUpdate->value)
            ->name('api.v3.projects.reader-policy.rules.store');

        Route::delete('projects/{project}/reader-policy/rules/{readerRule}', [ReaderPolicyRuleController::class, 'destroy'])
            ->middleware('token.can:'.Capability::ProjectVisibilityUpdate->value)
            ->name('api.v3.projects.reader-policy.rules.destroy');

        Route::get('projects/{project}/share-credentials', [ShareCredentialController::class, 'index'])
            ->middleware('token.can:'.Capability::ProjectView->value)
            ->name('api.v3.projects.share-credentials.index');

        Route::post('projects/{project}/share-credentials', [ShareCredentialController::class, 'store'])
            ->middleware('token.can:'.Capability::ProjectVisibilityUpdate->value)
            ->name('api.v3.projects.share-credentials.store');

        Route::delete('projects/{project}/share-credentials/{credential}', [ShareCredentialController::class, 'destroy'])
            ->middleware('token.can:'.Capability::ProjectVisibilityUpdate->value)
            ->name('api.v3.projects.share-credentials.destroy');

        /*
         * §8.19.1's analytics, audit export and branding tokens
         * (RM-26). All three are reads. Analytics needs `project.update`, as
         * the dashboard's analytics page does (§6 gives analytics to the
         * project admin, not to an auditor); the audit chain needs
         * `audit.read` and is the token's own organisation's; the token
         * catalogue is code, not tenant data, and any member may read it.
         */
        Route::get('projects/{project}/analytics', [ProjectAnalyticsController::class, 'show'])
            ->middleware('token.can:'.Capability::ProjectUpdate->value)
            ->name('api.v3.projects.analytics.show');

        // RM-634: the dashboard's analytics switches, by script (§8.19.1).
        Route::patch('projects/{project}/analytics', [ProjectAnalyticsController::class, 'update'])
            ->middleware('token.can:'.Capability::ProjectUpdate->value)
            ->name('api.v3.projects.analytics.update');

        Route::get('audit-events', [AuditEventController::class, 'index'])
            ->middleware('token.can:'.Capability::AuditRead->value)
            ->name('api.v3.audit-events.index');

        Route::get('branding-tokens', [BrandingTokenController::class, 'index'])
            ->middleware('token.can:'.Capability::OrganisationView->value)
            ->name('api.v3.branding-tokens.index');

        /*
         * §8.19.1's theme revisions at organisation scope (RM-660): the theme
         * and locks every project in the token's organisation inherits. Writes
         * need `organisation.update`; reads `organisation.view`.
         */
        Route::get('organisation/theme-revisions', [OrganisationThemeRevisionController::class, 'index'])
            ->middleware('token.can:'.Capability::OrganisationView->value)
            ->name('api.v3.organisation.theme-revisions.index');

        Route::post('organisation/theme-revisions', [OrganisationThemeRevisionController::class, 'store'])
            ->middleware('token.can:'.Capability::OrganisationUpdate->value)
            ->name('api.v3.organisation.theme-revisions.store');

        Route::get('organisation/theme-revisions/{themeRevision}', [OrganisationThemeRevisionController::class, 'show'])
            ->middleware('token.can:'.Capability::OrganisationView->value)
            ->name('api.v3.organisation.theme-revisions.show');

        Route::post('organisation/theme-revisions/{themeRevision}/publish', OrganisationThemeRevisionPublicationController::class)
            ->middleware('token.can:'.Capability::OrganisationUpdate->value)
            ->name('api.v3.organisation.theme-revisions.publish');

        Route::get('organisation/theme-revisions/{themeRevision}/preview', OrganisationThemeRevisionPreviewController::class)
            ->middleware('token.can:'.Capability::OrganisationView->value)
            ->name('api.v3.organisation.theme-revisions.preview');

        Route::get('organisation/theme-assets', [OrganisationThemeAssetController::class, 'index'])
            ->middleware('token.can:'.Capability::OrganisationView->value)
            ->name('api.v3.organisation.theme-assets.index');

        Route::post('organisation/theme-assets', [OrganisationThemeAssetController::class, 'store'])
            ->middleware('token.can:'.Capability::OrganisationUpdate->value)
            ->name('api.v3.organisation.theme-assets.store');

        /*
         * §8.19.1's theme revisions, at project scope (RM-26).
         * Writes need `project.update`: a project's theme is its admin's.
         */
        Route::get('projects/{project}/theme-revisions', [ThemeRevisionController::class, 'index'])
            ->middleware('token.can:'.Capability::ProjectView->value)
            ->name('api.v3.projects.theme-revisions.index');

        Route::post('projects/{project}/theme-revisions', [ThemeRevisionController::class, 'store'])
            ->middleware('token.can:'.Capability::ProjectUpdate->value)
            ->name('api.v3.projects.theme-revisions.store');

        Route::get('projects/{project}/theme-revisions/{themeRevision}', [ThemeRevisionController::class, 'show'])
            ->middleware('token.can:'.Capability::ProjectView->value)
            ->name('api.v3.projects.theme-revisions.show');

        Route::post('projects/{project}/theme-revisions/{themeRevision}/publish', ThemeRevisionPublicationController::class)
            ->middleware('token.can:'.Capability::ProjectUpdate->value)
            ->name('api.v3.projects.theme-revisions.publish');

        /*
         * §8.14.6's preview on one version, and §8.14.11's upload (RM-19
         * D1-01). A preview needs only `project.view`: it reads a
         * revision somebody with `project.update` drafted and changes nothing
         * a reader receives. An upload needs `project.update`, as a draft does.
         */
        Route::get('projects/{project}/theme-revisions/{themeRevision}/preview', ThemeRevisionPreviewController::class)
            ->middleware('token.can:'.Capability::ProjectView->value)
            ->name('api.v3.projects.theme-revisions.preview');

        Route::get('projects/{project}/theme-assets', [ThemeAssetController::class, 'index'])
            ->middleware('token.can:'.Capability::ProjectView->value)
            ->name('api.v3.projects.theme-assets.index');

        Route::post('projects/{project}/theme-assets', [ThemeAssetController::class, 'store'])
            ->middleware('token.can:'.Capability::ProjectUpdate->value)
            ->name('api.v3.projects.theme-assets.store');

        Route::delete('projects/{project}', [ProjectController::class, 'destroy'])
            ->middleware('token.can:'.Capability::ProjectDelete->value)
            ->name('api.v3.projects.destroy');

        /*
         * §8.6's versions. Writes take `project.update` rather than a
         * version-specific capability: §12.2's matrix is a thing an operator
         * has to understand, and a capability per sub-resource would make it
         * unreadable. Publishing and rollback DO have their own, because those
         * two change what readers see.
         */
        Route::get('projects/{project}/versions', [VersionController::class, 'index'])
            ->middleware('token.can:'.Capability::ProjectView->value)
            ->name('api.v3.versions.index');

        Route::post('projects/{project}/versions', [VersionController::class, 'store'])
            ->middleware('token.can:'.Capability::ProjectUpdate->value)
            ->name('api.v3.versions.store');

        Route::get('projects/{project}/versions/{version}', [VersionController::class, 'show'])
            ->middleware('token.can:'.Capability::ProjectView->value)
            ->name('api.v3.versions.show');

        Route::patch('projects/{project}/versions/{version}', [VersionController::class, 'update'])
            ->middleware('token.can:'.Capability::ProjectUpdate->value)
            ->name('api.v3.versions.update');

        Route::delete('projects/{project}/versions/{version}', [VersionController::class, 'destroy'])
            ->middleware('token.can:'.Capability::ProjectUpdate->value)
            ->name('api.v3.versions.destroy');

        /*
         * 🛑 Its own route and §12.3's own capability, for the reason the
         * project's visibility has one: changing who may read documentation is
         * not editing it. Added because `project_versions.visibility` defaults
         * to `restricted` and nothing in §8.19.1's floor could change it — so a
         * version created and published through the API was a 404 for every
         * reader. See the controller.
         */
        Route::put('projects/{project}/versions/{version}/visibility', VersionVisibilityController::class)
            ->middleware('token.can:'.Capability::ProjectVisibilityUpdate->value)
            ->name('api.v3.versions.visibility');

        /*
         * 🛑 §8.6.14's operator half (RM-317). `project.update`, because which
         * version a reader lands on is editing the project, not changing who
         * may read it. See the controller.
         */
        Route::put('projects/{project}/versions/{version}/default', DefaultVersionController::class)
            ->middleware('token.can:'.Capability::ProjectUpdate->value)
            ->name('api.v3.versions.default');

        /* §8.7's composition, per version. */
        Route::get('projects/{project}/versions/{version}/mounts', [ComponentMountController::class, 'index'])
            ->middleware('token.can:'.Capability::ProjectView->value)
            ->name('api.v3.mounts.index');

        Route::post('projects/{project}/versions/{version}/mounts', [ComponentMountController::class, 'store'])
            ->middleware('token.can:'.Capability::ProjectUpdate->value)
            ->name('api.v3.mounts.store');

        Route::delete('projects/{project}/versions/{version}/mounts/{mount}', [ComponentMountController::class, 'destroy'])
            ->middleware('token.can:'.Capability::ProjectUpdate->value)
            ->name('api.v3.mounts.destroy');

        /*
         * §8.5.1's repositories and §8.7's components are **organisation**
         * resources, not project ones: a component is mounted by many projects
         * (§8.7.1) and a repository feeds many components (§8.7.2), so neither
         * has one project to be scoped to. That is also why they take the three
         * capabilities this phase added rather than `project.update` — a token
         * confined to one project must not be able to edit a component its
         * neighbours mount.
         */
        Route::get('repositories', [RepositoryController::class, 'index'])
            ->middleware('token.can:'.Capability::OrganisationView->value)
            ->name('api.v3.repositories.index');

        Route::post('repositories', [RepositoryController::class, 'store'])
            ->middleware('token.can:'.Capability::OrganisationRepositoryManage->value)
            ->name('api.v3.repositories.store');

        Route::get('repositories/{repository}', [RepositoryController::class, 'show'])
            ->middleware('token.can:'.Capability::OrganisationView->value)
            ->name('api.v3.repositories.show');

        Route::delete('repositories/{repository}', [RepositoryController::class, 'destroy'])
            ->middleware('token.can:'.Capability::OrganisationRepositoryManage->value)
            ->name('api.v3.repositories.destroy');

        Route::post('repositories/{repository}/webhook', [RepositoryWebhookController::class, 'store'])
            ->middleware('token.can:'.Capability::OrganisationRepositoryManage->value)
            ->name('api.v3.repositories.webhook.store');

        /*
         * §8.3.3's accounts and §8.3.7's listing. 🛑 The reads take the write
         * capability too: each listing sends the organisation's token to its
         * provider, and the answer names private repositories that nobody has
         * connected to DocUp.
         */
        Route::get('repository-credentials', [RepositoryCredentialController::class, 'index'])
            ->middleware('token.can:'.Capability::OrganisationRepositoryManage->value)
            ->name('api.v3.repository-credentials.index');

        Route::post('repository-credentials', [RepositoryCredentialController::class, 'store'])
            ->middleware('token.can:'.Capability::OrganisationRepositoryManage->value)
            ->name('api.v3.repository-credentials.store');

        Route::delete('repository-credentials/{credential}', [RepositoryCredentialController::class, 'destroy'])
            ->middleware('token.can:'.Capability::OrganisationRepositoryManage->value)
            ->name('api.v3.repository-credentials.destroy');

        Route::get('repository-credentials/{credential}/owners', [HostedOwnerController::class, 'index'])
            ->middleware('token.can:'.Capability::OrganisationRepositoryManage->value)
            ->name('api.v3.repository-credentials.owners.index');

        Route::get('repository-credentials/{credential}/repositories', [HostedRepositoryController::class, 'index'])
            ->middleware('token.can:'.Capability::OrganisationRepositoryManage->value)
            ->name('api.v3.repository-credentials.repositories.index');

        Route::get('components', [ComponentController::class, 'index'])
            ->middleware('token.can:'.Capability::OrganisationView->value)
            ->name('api.v3.components.index');

        Route::post('components', [ComponentController::class, 'store'])
            ->middleware('token.can:'.Capability::OrganisationComponentManage->value)
            ->name('api.v3.components.store');

        Route::get('components/{component}', [ComponentController::class, 'show'])
            ->middleware('token.can:'.Capability::OrganisationView->value)
            ->name('api.v3.components.show');

        Route::patch('components/{component}', [ComponentController::class, 'update'])
            ->middleware('token.can:'.Capability::OrganisationComponentManage->value)
            ->name('api.v3.components.update');

        /*
         * 🛑 §8.7.7's ceiling has its own route because loosening it "MUST be a
         * separate audited action that re-validates every existing mount". A
         * field in the `PATCH` body would have made that re-validation a side
         * effect of a rename.
         */
        Route::put('components/{component}/min-access', ComponentCeilingController::class)
            ->middleware('token.can:'.Capability::OrganisationComponentManage->value)
            ->name('api.v3.components.min-access');

        Route::delete('components/{component}', [ComponentController::class, 'destroy'])
            ->middleware('token.can:'.Capability::OrganisationComponentManage->value)
            ->name('api.v3.components.destroy');

        Route::get('components/{component}/sources', [ComponentSourceController::class, 'index'])
            ->middleware('token.can:'.Capability::OrganisationView->value)
            ->name('api.v3.components.sources.index');

        Route::post('components/{component}/sources', [ComponentSourceController::class, 'store'])
            ->middleware('token.can:'.Capability::OrganisationComponentManage->value)
            ->name('api.v3.components.sources.store');

        Route::delete('components/{component}/sources/{source}', [ComponentSourceController::class, 'destroy'])
            ->middleware('token.can:'.Capability::OrganisationComponentManage->value)
            ->name('api.v3.components.sources.destroy');

        /* §8.10's hostnames. */
        Route::get('domains', [DomainController::class, 'index'])
            ->middleware('token.can:'.Capability::OrganisationView->value)
            ->name('api.v3.domains.index');

        Route::post('domains', [DomainController::class, 'store'])
            ->middleware('token.can:'.Capability::OrganisationDomainManage->value)
            ->name('api.v3.domains.store');

        Route::get('domains/{domain}', [DomainController::class, 'show'])
            ->middleware('token.can:'.Capability::OrganisationView->value)
            ->name('api.v3.domains.show');

        /*
         * POST and not PUT: §8.10.4's proof talks to the network and records an
         * attempt whether it passes or not (§8.10.6 retains every check for 400
         * days), so the call is not idempotent and must not claim to be.
         */
        Route::post('domains/{domain}/verify', DomainProofController::class)
            ->middleware('token.can:'.Capability::OrganisationDomainManage->value)
            ->name('api.v3.domains.verify');

        /* 🛑 §8.10.9's release into a 90-day tombstone, not a delete. */
        Route::delete('domains/{domain}', [DomainController::class, 'destroy'])
            ->middleware('token.can:'.Capability::OrganisationDomainManage->value)
            ->name('api.v3.domains.destroy');

        Route::get('domains/{domain}/mounts', [DomainMountController::class, 'index'])
            ->middleware('token.can:'.Capability::OrganisationView->value)
            ->name('api.v3.domains.mounts.index');

        /* 🛑 §8.20.2's owed 422 is returned from here — see the controller. */
        Route::post('domains/{domain}/mounts', [DomainMountController::class, 'store'])
            ->middleware('token.can:'.Capability::OrganisationDomainManage->value)
            ->name('api.v3.domains.mounts.store');

        Route::delete('domains/{domain}/mounts/{mount}', [DomainMountController::class, 'destroy'])
            ->middleware('token.can:'.Capability::OrganisationDomainManage->value)
            ->name('api.v3.domains.mounts.destroy');

        /*
         * §8.10.22's per-domain response headers (§8.19.1). `PUT` on the
         * header name rather than `POST` to a collection: the table's unique
         * index is `(domain_id, name)`, so re-applying a domain's
         * configuration has to be idempotent.
         */
        Route::get('domains/{domain}/header-policies', [HeaderPolicyController::class, 'index'])
            ->middleware('token.can:'.Capability::OrganisationView->value)
            ->name('api.v3.domains.header-policies.index');

        Route::put('domains/{domain}/header-policies/{name}', [HeaderPolicyController::class, 'update'])
            ->middleware('token.can:'.Capability::OrganisationDomainManage->value)
            ->name('api.v3.domains.header-policies.update');

        Route::delete('domains/{domain}/header-policies/{name}', [HeaderPolicyController::class, 'destroy'])
            ->middleware('token.can:'.Capability::OrganisationDomainManage->value)
            ->name('api.v3.domains.header-policies.destroy');
        Route::get('domain-claims', [DomainClaimController::class, 'index'])
            ->middleware('token.can:'.Capability::OrganisationView->value)
            ->name('api.v3.domain-claims.index');

        Route::post('domain-claims', [DomainClaimController::class, 'store'])
            ->middleware('token.can:'.Capability::OrganisationDomainManage->value)
            ->name('api.v3.domain-claims.store');

        Route::post('domain-claims/{claim}/verify', DomainClaimProofController::class)
            ->middleware('token.can:'.Capability::OrganisationDomainManage->value)
            ->name('api.v3.domain-claims.verify');

        /*
         * §8.19.4's outgoing webhooks: the endpoints, their delivery log and
         * replay.
         *
         * 🛑 The reads take `organisation.view` and every write takes
         * `organisation.webhook.manage`, including the replay — because a
         * replay sends a body to a third party, which is the same act as
         * registering the destination and not the same as reading the log.
         */
        Route::get('webhook-endpoints', [WebhookEndpointController::class, 'index'])
            ->middleware('token.can:'.Capability::OrganisationView->value)
            ->name('api.v3.webhook-endpoints.index');

        Route::post('webhook-endpoints', [WebhookEndpointController::class, 'store'])
            ->middleware('token.can:'.Capability::OrganisationWebhookManage->value)
            ->name('api.v3.webhook-endpoints.store');

        Route::get('webhook-endpoints/{endpoint}', [WebhookEndpointController::class, 'show'])
            ->middleware('token.can:'.Capability::OrganisationView->value)
            ->name('api.v3.webhook-endpoints.show');

        Route::patch('webhook-endpoints/{endpoint}', [WebhookEndpointController::class, 'update'])
            ->middleware('token.can:'.Capability::OrganisationWebhookManage->value)
            ->name('api.v3.webhook-endpoints.update');

        Route::delete('webhook-endpoints/{endpoint}', [WebhookEndpointController::class, 'destroy'])
            ->middleware('token.can:'.Capability::OrganisationWebhookManage->value)
            ->name('api.v3.webhook-endpoints.destroy');

        Route::post('webhook-endpoints/{endpoint}/rotate', WebhookEndpointRotationController::class)
            ->middleware('token.can:'.Capability::OrganisationWebhookManage->value)
            ->name('api.v3.webhook-endpoints.rotate');

        Route::get('webhook-endpoints/{endpoint}/deliveries', [WebhookDeliveryController::class, 'index'])
            ->middleware('token.can:'.Capability::OrganisationView->value)
            ->name('api.v3.webhook-endpoints.deliveries.index');

        Route::get('webhook-endpoints/{endpoint}/deliveries/{delivery}', [WebhookDeliveryController::class, 'show'])
            ->middleware('token.can:'.Capability::OrganisationView->value)
            ->name('api.v3.webhook-endpoints.deliveries.show');

        Route::post('webhook-endpoints/{endpoint}/deliveries/{delivery}/replay', WebhookDeliveryReplayController::class)
            ->middleware('token.can:'.Capability::OrganisationWebhookManage->value)
            ->name('api.v3.webhook-endpoints.deliveries.replay');

        /*
         * §8.2.3's teams.
         *
         * 🛑 Writes take `organisation.team.manage` and reads take
         * `organisation.view`, with no project-scoped alternative — a team
         * spans projects, so a project-scoped capability reaching it would let
         * a maintainer add themselves to the team that owns somebody else's
         * component (§8.7.8, and {@see MountPolicy::permitsActor()} is the
         * reader that would then permit the mount).
         */
        Route::get('teams', [TeamController::class, 'index'])
            ->middleware('token.can:'.Capability::OrganisationView->value)
            ->name('api.v3.teams.index');

        Route::post('teams', [TeamController::class, 'store'])
            ->middleware('token.can:'.Capability::OrganisationTeamManage->value)
            ->name('api.v3.teams.store');

        Route::get('teams/{team}', [TeamController::class, 'show'])
            ->middleware('token.can:'.Capability::OrganisationView->value)
            ->name('api.v3.teams.show');

        Route::patch('teams/{team}', [TeamController::class, 'update'])
            ->middleware('token.can:'.Capability::OrganisationTeamManage->value)
            ->name('api.v3.teams.update');

        Route::delete('teams/{team}', [TeamController::class, 'destroy'])
            ->middleware('token.can:'.Capability::OrganisationTeamManage->value)
            ->name('api.v3.teams.destroy');

        /*
         * §8.2.3, §12.1: who holds which role here. 🛑 Only organisation and
         * project roles, and only for somebody already in the organisation;
         * the reasons are on RoleAssignmentController (RM-320).
         */
        Route::get('role-assignments', [RoleAssignmentController::class, 'index'])
            ->middleware('token.can:'.Capability::OrganisationView->value)
            ->name('api.v3.role-assignments.index');

        Route::post('role-assignments', [RoleAssignmentController::class, 'store'])
            ->middleware('token.can:'.Capability::OrganisationRoleAssign->value)
            ->name('api.v3.role-assignments.store');

        Route::delete('role-assignments/{assignment}', [RoleAssignmentController::class, 'destroy'])
            ->middleware('token.can:'.Capability::OrganisationRoleAssign->value)
            ->name('api.v3.role-assignments.destroy');

        // §8.2.4: invitations. The acceptance link is returned once, by the call that issues it.
        Route::get('invitations', [InvitationController::class, 'index'])
            ->middleware('token.can:'.Capability::OrganisationMemberInvite->value)
            ->name('api.v3.invitations.index');

        Route::post('invitations', [InvitationController::class, 'store'])
            ->middleware('token.can:'.Capability::OrganisationMemberInvite->value)
            ->name('api.v3.invitations.store');

        Route::delete('invitations/{invitation}', [InvitationController::class, 'destroy'])
            ->middleware('token.can:'.Capability::OrganisationMemberInvite->value)
            ->name('api.v3.invitations.destroy');

        Route::get('teams/{team}/members', [TeamMemberController::class, 'index'])
            ->middleware('token.can:'.Capability::OrganisationView->value)
            ->name('api.v3.teams.members.index');

        Route::post('teams/{team}/members', [TeamMemberController::class, 'store'])
            ->middleware('token.can:'.Capability::OrganisationTeamManage->value)
            ->name('api.v3.teams.members.store');

        Route::delete('teams/{team}/members/{member}', [TeamMemberController::class, 'destroy'])
            ->middleware('token.can:'.Capability::OrganisationTeamManage->value)
            ->name('api.v3.teams.members.destroy');

        /*
         * §8.7.8's component grants, nested under the component they protect.
         * The reason they are not nested under the team is on
         * {@see ComponentGrantController}.
         */
        Route::get('components/{component}/grants', [ComponentGrantController::class, 'index'])
            ->middleware('token.can:'.Capability::OrganisationView->value)
            ->name('api.v3.components.grants.index');

        Route::post('components/{component}/grants', [ComponentGrantController::class, 'store'])
            ->middleware('token.can:'.Capability::OrganisationComponentManage->value)
            ->name('api.v3.components.grants.store');

        Route::delete('components/{component}/grants/{grant}', [ComponentGrantController::class, 'destroy'])
            ->middleware('token.can:'.Capability::OrganisationComponentManage->value)
            ->name('api.v3.components.grants.destroy');

        /*
         * §8.2.5's collections and their membership.
         */
        Route::get('collections', [CollectionController::class, 'index'])
            ->middleware('token.can:'.Capability::OrganisationView->value)
            ->name('api.v3.collections.index');

        Route::post('collections', [CollectionController::class, 'store'])
            ->middleware('token.can:'.Capability::OrganisationCollectionManage->value)
            ->name('api.v3.collections.store');

        Route::get('collections/{collection}', [CollectionController::class, 'show'])
            ->middleware('token.can:'.Capability::OrganisationView->value)
            ->name('api.v3.collections.show');

        Route::patch('collections/{collection}', [CollectionController::class, 'update'])
            ->middleware('token.can:'.Capability::OrganisationCollectionManage->value)
            ->name('api.v3.collections.update');

        Route::delete('collections/{collection}', [CollectionController::class, 'destroy'])
            ->middleware('token.can:'.Capability::OrganisationCollectionManage->value)
            ->name('api.v3.collections.destroy');

        Route::get('collections/{collection}/projects', [CollectionProjectController::class, 'index'])
            ->middleware('token.can:'.Capability::OrganisationView->value)
            ->name('api.v3.collections.projects.index');

        Route::post('collections/{collection}/projects', [CollectionProjectController::class, 'store'])
            ->middleware('token.can:'.Capability::OrganisationCollectionManage->value)
            ->name('api.v3.collections.projects.store');

        Route::delete('collections/{collection}/projects/{member}', [CollectionProjectController::class, 'destroy'])
            ->middleware('token.can:'.Capability::OrganisationCollectionManage->value)
            ->name('api.v3.collections.projects.destroy');

        /*
         * §8.8's manifests, read-only. `project.view` rather than
         * `project.update`: a manifest is a record of a composition that has
         * already happened, and the controller explains why nothing may write
         * one through the API.
         */
        Route::get('projects/{project}/versions/{version}/manifests', [VersionManifestController::class, 'index'])
            ->middleware('token.can:'.Capability::ProjectView->value)
            ->name('api.v3.versions.manifests.index');

        Route::get('projects/{project}/versions/{version}/manifests/{manifest}', [VersionManifestController::class, 'show'])
            ->middleware('token.can:'.Capability::ProjectView->value)
            ->name('api.v3.versions.manifests.show');

        /*
         * §8.5.25's build environment variables, under the component they are
         * scoped to.
         *
         * 🛑 Writes take `organisation.component.manage` and reads take
         * `organisation.view`, and the read returns no secret value
         * ({@see Presenter::componentVariable()}) — so the pairing is honest:
         * `organisation.view` is a capability to see what is configured, not
         * what it is configured to.
         */
        Route::get('components/{component}/variables', [ComponentVariableController::class, 'index'])
            ->middleware('token.can:'.Capability::OrganisationView->value)
            ->name('api.v3.components.variables.index');

        /*
         * `PUT` on the name, because the resource is `(component, name)` and a
         * CI step re-applying a component's configuration has to be
         * idempotent. The reason is on the controller.
         */
        Route::put('components/{component}/variables/{name}', [ComponentVariableController::class, 'update'])
            ->middleware('token.can:'.Capability::OrganisationComponentManage->value)
            ->name('api.v3.components.variables.update');

        Route::delete('components/{component}/variables/{name}', [ComponentVariableController::class, 'destroy'])
            ->middleware('token.can:'.Capability::OrganisationComponentManage->value)
            ->name('api.v3.components.variables.destroy');

        /*
         * §8.6.8's automation rules.
         *
         * 🛑 `project.update` for the writes, not a capability of their own.
         * §12.2's matrix has to stay readable, and the actions these rules
         * take — activate, hide, set default — are each reachable through
         * `project.update` already. The three that are not (`make_public`,
         * `make_private` and `build`) also need the capability that action
         * needs by hand, of the token and of its holder. It depends on the body,
         * so {@see AutomationRuleController} asks it.
         */
        Route::get('projects/{project}/automation-rules', [AutomationRuleController::class, 'index'])
            ->middleware('token.can:'.Capability::ProjectView->value)
            ->name('api.v3.automation-rules.index');

        Route::post('projects/{project}/automation-rules', [AutomationRuleController::class, 'store'])
            ->middleware('token.can:'.Capability::ProjectUpdate->value)
            ->name('api.v3.automation-rules.store');

        Route::get('projects/{project}/automation-rules/{rule}', [AutomationRuleController::class, 'show'])
            ->middleware('token.can:'.Capability::ProjectView->value)
            ->name('api.v3.automation-rules.show');

        Route::patch('projects/{project}/automation-rules/{rule}', [AutomationRuleController::class, 'update'])
            ->middleware('token.can:'.Capability::ProjectUpdate->value)
            ->name('api.v3.automation-rules.update');

        Route::delete('projects/{project}/automation-rules/{rule}', [AutomationRuleController::class, 'destroy'])
            ->middleware('token.can:'.Capability::ProjectUpdate->value)
            ->name('api.v3.automation-rules.destroy');

        /* §8.5.4's native per-version cron. */
        /*
         * §8.12.25's policy simulator, which exists here because §8.19.1's
         * parity clause required it: `DashboardParityTest` named
         * `project.policy.simulate` as the one capability an operator could
         * reach by clicking and a script could not.
         *
         * A POST for a question that changes nothing — the simulated subject
         * is an identifier, and §9.3 keeps identifiers out of query strings
         * and therefore out of access logs. §8.22.5's audit row makes it
         * non-idempotent in the sense that matters anyway.
         */
        Route::post('projects/{project}/policy-simulations', PolicySimulationController::class)
            ->middleware('token.can:'.Capability::ProjectPolicySimulate->value)
            ->name('api.v3.projects.policy-simulations.store');

        /*
         * §8.11.2's redirect rules (§8.19.1). No PATCH of a pattern: §8.11.3's
         * cycle detection runs over the whole rule set at creation, so an edit
         * is a delete and a create — see the controller.
         */
        Route::get('projects/{project}/redirects', [RedirectRuleController::class, 'index'])
            ->middleware('token.can:'.Capability::ProjectView->value)
            ->name('api.v3.projects.redirects.index');

        Route::post('projects/{project}/redirects', [RedirectRuleController::class, 'store'])
            ->middleware('token.can:'.Capability::ProjectUpdate->value)
            ->name('api.v3.projects.redirects.store');

        Route::get('projects/{project}/redirects/{rule}', [RedirectRuleController::class, 'show'])
            ->middleware('token.can:'.Capability::ProjectView->value)
            ->name('api.v3.projects.redirects.show');

        Route::patch('projects/{project}/redirects/{rule}', [RedirectRuleController::class, 'update'])
            ->middleware('token.can:'.Capability::ProjectUpdate->value)
            ->name('api.v3.projects.redirects.update');

        Route::delete('projects/{project}/redirects/{rule}', [RedirectRuleController::class, 'destroy'])
            ->middleware('token.can:'.Capability::ProjectUpdate->value)
            ->name('api.v3.projects.redirects.destroy');

        /*
         * §8.19.2's bearer tokens (§8.19.1, §8.13.6).
         *
         * 🛑 `token.mint` and `token.revoke` are ORGANISATION-scoped
         * capabilities (`Capability::appliesAtScope()`), which is what makes a
         * project- or collection-scoped credential unable to reach this family
         * at all: `ApiToken::reaches()` refuses every action broader than a
         * narrowed token's scope, and its own comment names minting as the
         * example — "one mint call and the holder has the credential they were
         * not given". The clamp in `ApiTokens::mintOnBehalfOf()` is the second,
         * independent derivation of the same rule, applied to the capability
         * list rather than to the scope, and it is the one that catches the
         * case this middleware cannot see: an ORGANISATION-scoped credential
         * deliberately issued with two capabilities out of forty.
         *
         * 🛑 Revocation takes `token.revoke` and everything else takes
         * `token.mint`, including reading the list. There is no `token.view`,
         * and inventing one would be a schema change in a phase that does not
         * need it: §8.13.6's two capabilities are mint and revoke, a holder
         * reading their own credentials is doing it in order to manage them,
         * and the rows are the holder's own either way — the controller scopes
         * every lookup to `user_id`.
         */
        Route::get('tokens', [ApiTokenController::class, 'index'])
            ->middleware('token.can:'.Capability::TokenMint->value)
            ->name('api.v3.tokens.index');

        Route::post('tokens', [ApiTokenController::class, 'store'])
            ->middleware('token.can:'.Capability::TokenMint->value)
            ->name('api.v3.tokens.store');

        Route::get('tokens/{token}', [ApiTokenController::class, 'show'])
            ->middleware('token.can:'.Capability::TokenMint->value)
            ->name('api.v3.tokens.show');

        /*
         * POST, not PATCH: rotation mints a new row and returns a secret, so it
         * is neither idempotent nor an edit of the thing addressed. A CI system
         * retrying a PATCH on a timeout would be asking for a second secret
         * without knowing it. Its own single-action controller for the reason
         * `WebhookEndpointRotationController` is: the Pest `laravel` preset
         * holds a controller to the resource verbs, and rotation is not one.
         */
        Route::post('tokens/{token}/rotate', ApiTokenRotationController::class)
            ->middleware('token.can:'.Capability::TokenMint->value)
            ->name('api.v3.tokens.rotate');

        Route::delete('tokens/{token}', [ApiTokenController::class, 'destroy'])
            ->middleware('token.can:'.Capability::TokenRevoke->value)
            ->name('api.v3.tokens.destroy');

        Route::get('projects/{project}/schedules', [BuildScheduleController::class, 'index'])
            ->middleware('token.can:'.Capability::ProjectView->value)
            ->name('api.v3.schedules.index');

        Route::post('projects/{project}/schedules', [BuildScheduleController::class, 'store'])
            ->middleware('token.can:'.Capability::ProjectUpdate->value)
            ->name('api.v3.schedules.store');

        Route::get('projects/{project}/schedules/{schedule}', [BuildScheduleController::class, 'show'])
            ->middleware('token.can:'.Capability::ProjectView->value)
            ->name('api.v3.schedules.show');

        Route::patch('projects/{project}/schedules/{schedule}', [BuildScheduleController::class, 'update'])
            ->middleware('token.can:'.Capability::ProjectUpdate->value)
            ->name('api.v3.schedules.update');

        Route::delete('projects/{project}/schedules/{schedule}', [BuildScheduleController::class, 'destroy'])
            ->middleware('token.can:'.Capability::ProjectUpdate->value)
            ->name('api.v3.schedules.destroy');

        /*
         * §8.18.4's preference centre, which §8.19.1's floor lists as
         * "notification subscriptions".
         *
         * 🛑 `OrganisationView` on all three verbs, including the writes, and
         * that is not a mistake. A subscription is the token holder's own
         * statement about their own mailbox — there is no capability in §12 for
         * it because it is not access to a resource — so the honest
         * precondition is being able to see the organisation whose events they
         * are. {@see NotificationSubscriptionController} has no parameter that
         * could name another person, which is what keeps `view` from being a
         * write capability in disguise.
         */
        Route::get('notification-subscriptions', [NotificationSubscriptionController::class, 'index'])
            ->middleware('token.can:'.Capability::OrganisationView->value)
            ->name('api.v3.notification-subscriptions.index');

        Route::post('notification-subscriptions', [NotificationSubscriptionController::class, 'store'])
            ->middleware('token.can:'.Capability::OrganisationView->value)
            ->name('api.v3.notification-subscriptions.store');

        Route::delete('notification-subscriptions/{subscription}', [NotificationSubscriptionController::class, 'destroy'])
            ->middleware('token.can:'.Capability::OrganisationView->value)
            ->name('api.v3.notification-subscriptions.destroy');

    });

/*
|------------------------------------------------------------------------------
| §8.5.22's build-log contract
|------------------------------------------------------------------------------
| 🛑 OUTSIDE the credentialed group, and deliberately so. §8.5.22 makes
| build-log visibility for anonymous readers of public projects a per-project
| setting — so the endpoint has to be reachable without a credential in order
| to then refuse almost everybody. `api.token:optional` accepts no credential
| and still rejects a WRONG one, and `BuildAccess` applies the two policies.
|
| The build state endpoint shares the same rule: a reader allowed to see a
| log should be able to tell whether the build that produced it finished, and
| splitting them would mean polling a 404 to find out.
*/
Route::prefix('api/v3')
    // The same front as every other api/v3 route, then the optional credential.
    ->middleware([...$apiFront, 'api.token:optional', 'throttle:api'])
    ->group(function (): void {
        Route::get('builds/{build}', BuildController::class)->name('api.v3.builds.show');
        Route::get('builds/{build}/log', BuildLogController::class)->name('api.v3.builds.log');
    });

/*
|------------------------------------------------------------------------------
| §8.19.3's incoming provider webhooks
|------------------------------------------------------------------------------
| 🛑 **One route, and it names an integration.** The id is the only thing the
| URL carries, and it proves nothing on its own: `WebhookIngestor` unseals
| that integration's secret and verifies the HMAC over the raw body before
| anything else happens. An unknown integration and a bad signature answer
| the same 401, so the URL cannot be used to enumerate which integrations
| exist.
|
| 🛑 **There is no unsigned endpoint, generic or otherwise.** §8.19.3: "An
| **unsigned** generic webhook endpoint MUST NOT exist — Read the Docs ships
| one and it is a build-trigger oracle." A *signed* generic integration DOES
| exist — §8.5.3 lists "generic webhook" among the eight trigger kinds — and
| it arrives on this same route carrying `X-DocUp-Signature`.
| `tests/Feature/Webhooks/WebhookRouteTest.php` asserts the absence by
| walking the route table, because an absence is the one thing a test of the
| routes that DO exist cannot prove.
|
| Here rather than in routes/web.php because that file is wrapped in the
| `web` group, whose CSRF validation would answer 419 to every genuine
| delivery — a provider has no session and cannot obtain a token.
|
| No `api.token`: the signature IS the credential, and a bearer token the
| provider does not have would make the endpoint unreachable. The throttle
| is §9.3.5's "webhook ingestion per integration" limiter.
*/
Route::post('_/webhook/{integration}', WebhookController::class)
    // The sender's address, not the edge's, for the per-IP limit (RM-69).
    ->middleware(['docup.trust_proxies', 'throttle:webhooks'])
    ->whereUuid('integration')
    ->name('webhook.deliver');
