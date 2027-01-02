<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Api\OpenApi;
use App\Auth\Capability;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * 🛑 §8.19.1's parity clause, which is a separate and stronger requirement
 * than its resource floor.
 *
 * > "The list is a floor, not a ceiling: every capability reachable in the
 * > dashboard MUST be reachable through the API, asserted by a test that fails
 * > when a dashboard mutation has no API equivalent."
 *
 * Both sides are derived, neither declared. The API side is the `token.can:`
 * middleware on the `api/v3` routes — the same source {@see OpenApi}
 * publishes, so there is one answer to "what can a token do". The dashboard
 * side is every `Capability::` the session-authenticated surface names: its
 * controllers, and the capability strings its Vue pages gate on.
 *
 * 🛑 **Reachable, not defined.** The comparison is dashboard-reachable against
 * API-reachable, because that is what the requirement says and because the
 * alternative is wrong in a way that matters: `Capability` defines cases for
 * surfaces later phases build, and failing on those would turn this test into
 * a list of unbuilt features rather than a parity check. A capability reachable
 * **nowhere** is not a parity violation; one an operator can exercise by
 * clicking and a script cannot is exactly the asymmetry §8.19.1 forbids —
 * automation that has to drive a browser is automation nobody writes.
 *
 * The inverse direction is deliberately not asserted. An API-only capability is
 * the floor exceeding the dashboard, which §8.19.1 explicitly permits.
 */
final class DashboardParityTest extends TestCase
{
    /**
     * Capabilities the dashboard reaches and no token may hold, each with the
     * reason it can never have an API equivalent.
     *
     * 🛑 §8.13.6 forbids **any** bearer token from holding an
     * installation-scope administrative capability, "validated at mint",
     * because such a credential only has to leak once to hand over the whole
     * installation. So these are not a gap to close — closing them would mean
     * reclassifying the capability, which is lowering a gate to make a phase
     * pass. §8.19.7's CLI is the automation path for them, on the host, where
     * the credential is the operator's shell rather than a token in a CI
     * secret store.
     *
     * Asked of {@see Capability::isInstallationAdministrative()} rather than
     * listed, so a capability reclassified in a later phase moves itself.
     */
    private const string CLI_ONLY_REASON = '§8.13.6: installation-scope administrative, so §8.19.7 '
        .'is its automation path and no token may hold it';

    /**
     * 🛑 RM-634 (§8.19.1): each of a project's dashboard mutations, by route
     * name, and the API route that does the same. Compared by capability, the
     * test above passed while the analytics switches had no API route at all,
     * because PATCH analytics shares `project.update` with many API routes.
     *
     * @var array<string, string>
     */
    private const array PROJECT_MUTATIONS = [
        'access.bindings.destroy' => 'api.v3.projects.bindings.destroy',
        'access.bindings.password' => 'api.v3.projects.bindings.secrets',
        'access.bindings.probe' => 'api.v3.projects.bindings.probe',
        'access.bindings.store' => 'api.v3.projects.bindings.store',
        'access.bindings.test-login' => 'api.v3.projects.bindings.test-login',
        'access.bindings.update' => 'api.v3.projects.bindings.transition',
        'access.policy.store' => 'api.v3.projects.reader-policy.store',
        'access.reader-sessions.revoke' => 'api.v3.projects.reader-sessions.revoke',
        'access.rules.destroy' => 'api.v3.projects.reader-policy.rules.destroy',
        'access.rules.store' => 'api.v3.projects.reader-policy.rules.store',
        'access.share-links.destroy' => 'api.v3.projects.share-credentials.destroy',
        'access.share-links.store' => 'api.v3.projects.share-credentials.store',
        'agents.update' => 'api.v3.projects.agent-exposure.update',
        'analytics.update' => 'api.v3.projects.analytics.update',
        'anonymous-build-logs.update' => 'api.v3.projects.update',
        'api-references.reference' => 'api.v3.projects.api-references.reference',
        'api-references.try-it-out' => 'api.v3.projects.api-references.try-it-out',
        'api-references.update' => 'api.v3.projects.api-references.renderer',
        'components.min-access' => 'api.v3.components.min-access',
        'composition-mode.update' => 'api.v3.projects.update',
        'domains.mounts.destroy' => 'api.v3.domains.mounts.destroy',
        'domains.store' => 'api.v3.domains.store',
        'domains.verify' => 'api.v3.domains.verify',
        'fork-builds.update' => 'api.v3.projects.update',
        'reader-chrome.update' => 'api.v3.projects.update',
        'schedules.destroy' => 'api.v3.schedules.destroy',
        'schedules.store' => 'api.v3.schedules.store',
        'theme.assets' => 'api.v3.projects.theme-assets.store',
        'theme.draft' => 'api.v3.projects.theme-revisions.store',
        'theme.publish' => 'api.v3.projects.theme-revisions.publish',
        'versions.build' => 'api.v3.versions.builds.store',
        'versions.default' => 'api.v3.versions.default',
        'versions.destroy' => 'api.v3.versions.destroy',
        'versions.held-change' => 'api.v3.versions.held-change',
        'versions.rollback' => 'api.v3.versions.rollback',
        'versions.store' => 'api.v3.versions.store',
        'versions.unpin' => 'api.v3.versions.unpin',
        'versions.update' => 'api.v3.versions.update',
        'versions.uploads.store' => 'api.v3.versions.uploads.store',
        'versions.visibility' => 'api.v3.versions.visibility',
        'visibility.update' => 'api.v3.projects.visibility',
    ];

    /** A project mutation with no API route, each with its reason. */
    private const array DASHBOARD_ONLY = [
        // §8.12.20: an installation owner's session with a fresh second factor; no token may hold it.
        'break-glass.store' => '§8.12.20 break-glass needs a signed-in session that has just used its second factor',
    ];

    /** 🛑 Every project mutation the dashboard offers has an API route, or a written reason. */
    public function test_every_project_mutation_the_dashboard_offers_has_an_api_route(): void
    {
        $prefix = 'o/{organisation}/projects/{project}/';
        $unmapped = [];
        $missing = [];

        foreach (Route::getRoutes()->getRoutes() as $route) {
            $name = (string) $route->getName();

            if (! str_starts_with($route->uri(), $prefix) || $route->methods() === ['GET', 'HEAD'] || in_array('GET', $route->methods(), true)) {
                continue;
            }

            $key = substr($name, strlen('organisations.projects.'));

            if (array_key_exists($key, self::DASHBOARD_ONLY)) {
                continue;
            }

            if (! array_key_exists($key, self::PROJECT_MUTATIONS)) {
                $unmapped[] = $name;
            } elseif (! Route::has(self::PROJECT_MUTATIONS[$key])) {
                $missing[] = $name.' -> '.self::PROJECT_MUTATIONS[$key];
            }
        }

        $this->assertSame([], $unmapped, 'SPEC 8.19.1: dashboard mutations with no API route named here: '.implode(', ', $unmapped));
        $this->assertSame([], $missing, 'SPEC 8.19.1: named API routes that do not exist: '.implode(', ', $missing));
    }

    public function test_every_capability_the_dashboard_reaches_is_reachable_through_the_api(): void
    {
        $api = $this->capabilitiesTheApiReaches();
        $dashboard = $this->capabilitiesTheDashboardReaches();

        $this->assertNotSame([], $api, 'No api/v3 route is capability-gated, so this proved nothing.');
        $this->assertNotSame([], $dashboard, 'No dashboard capability was found, so this proved nothing.');

        $gap = [];

        foreach ($dashboard as $capability) {
            if (in_array($capability->value, $api, true)) {
                continue;
            }

            if ($capability->isInstallationAdministrative()) {
                continue;   // see CLI_ONLY_REASON
            }

            $gap[] = $capability->value;
        }

        sort($gap);

        $this->assertSame(
            [],
            $gap,
            'SPEC 8.19.1: these capabilities are reachable by clicking and not by script, so the '
            .'API is a ceiling below the dashboard rather than a floor above it: ['
            .implode(', ', $gap).']. Either add the endpoint, or — if it is installation-scope '
            .'administrative — '.self::CLI_ONLY_REASON.'.',
        );
    }

    /**
     * 🛑 The installation-administrative exemption is not vacuous.
     *
     * A test whose only passing path is an empty exemption set is a test that
     * will keep passing when somebody reclassifies a capability to make a gap
     * disappear. So the exemption is asserted to be doing work, and to be
     * doing it for the reason §8.13.6 gives rather than for convenience.
     */
    public function test_the_installation_administrative_exemption_is_the_only_one_and_is_used(): void
    {
        $exempt = [];

        foreach ($this->capabilitiesTheDashboardReaches() as $capability) {
            if ($capability->isInstallationAdministrative()) {
                $exempt[] = $capability->value;
            }
        }

        $this->assertNotSame(
            [],
            $exempt,
            'No dashboard capability is exempt, which means the exemption is untested and the '
            .'first reclassification will pass unnoticed.',
        );

        foreach ($exempt as $value) {
            $this->assertStringStartsWith(
                'installation.',
                $value,
                'An exempt capability that is not installation-scope. The exemption is §8.13.6 '
                .'and nothing else.',
            );
        }
    }

    // ------------------------------------------------------------------ sources

    /**
     * What a bearer token can do, read from the route table.
     *
     * @return list<string>
     */
    private function capabilitiesTheApiReaches(): array
    {
        $reached = [];

        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/v3')) {
                continue;
            }

            foreach ($route->gatherMiddleware() as $entry) {
                if (is_string($entry) && str_starts_with($entry, 'token.can:')) {
                    $reached[] = substr($entry, strlen('token.can:'));
                }
            }
        }

        return array_values(array_unique($reached));
    }

    /**
     * What the session-authenticated surface can do.
     *
     * Read from two places because the dashboard gates in two: PHP names the
     * enum case, and a Vue page that shows or hides a control gates on the
     * capability's string value. A control the page hides is still an
     * operator-reachable capability — the server is what decides — so both are
     * counted.
     *
     * @return list<Capability>
     */
    private function capabilitiesTheDashboardReaches(): array
    {
        $php = '';
        $bearer = base_path('app'.DIRECTORY_SEPARATOR.'Http'.DIRECTORY_SEPARATOR.'Controllers'
            .DIRECTORY_SEPARATOR.'Api'.DIRECTORY_SEPARATOR);

        /** @var \SplFileInfo $file */
        foreach (new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(base_path('app/Http/Controllers')),
        ) as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            /*
             * The bearer controllers are the API side, measured from the route
             * table above; counting their `Capability::` references here would
             * make every capability reach itself. `Api/Dashboard/` is the
             * exception and stays in: it sits under `api/v3` but authenticates
             * with the session, so it is the dashboard.
             */
            $path = $file->getPathname();

            if (str_starts_with($path, $bearer)
                && ! str_contains($path, DIRECTORY_SEPARATOR.'Dashboard'.DIRECTORY_SEPARATOR)) {
                continue;
            }

            $php .= (string) file_get_contents($path);
        }

        $vue = '';

        foreach ((array) glob(base_path('resources/js/Pages/*/*.vue')) as $page) {
            if (is_string($page)) {
                $vue .= (string) file_get_contents($page);
            }
        }

        foreach ((array) glob(base_path('resources/js/Pages/*.vue')) as $page) {
            if (is_string($page)) {
                $vue .= (string) file_get_contents($page);
            }
        }

        $reached = [];

        foreach (Capability::cases() as $capability) {
            if (str_contains($php, 'Capability::'.$capability->name)
                || str_contains($vue, "'".$capability->value."'")
                || str_contains($vue, '"'.$capability->value.'"')) {
                $reached[] = $capability;
            }
        }

        return $reached;
    }
}
