<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace Tests\Feature\Api;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * 🛑 §8.19.1's floor, transcribed from the sentence that states it.
 *
 * The specification lists the API's required resources as prose in a single
 * sentence, and every round of this phase picked families out of that sentence
 * by hand. That is this phase's recurring failure shape applied to the phase's
 * own scope: a control correct everywhere it is called, and not called
 * everywhere. A family nobody remembered is **invisible** — no test fails, no
 * gate goes red, and the floor is short by one resource until a user asks for
 * it years later.
 *
 * So the sentence is declared here instead, in {@see self::SERVED}: every
 * family with the path that serves it. It must be §8.19.1's sentence exactly,
 * which is what makes a forgotten family a named failing assertion rather than
 * a silence.
 *
 * 🛑 **Nothing is owed.** There is no list of families still to serve
 * (O-05): a list that must stay empty is better said as "SERVED alone is the
 * sentence", which is the same gate with no constant left to raise.
 */
final class FloorCoverageTest extends TestCase
{
    /**
     * Families §8.19.1 names that an endpoint serves, each with the path that
     * serves it. A family reached through a nested resource is named by its
     * nested path, because that is where a client finds it.
     *
     * @var array<string, string>
     */
    private const SERVED = [
        'organisations' => 'organisations',
        'teams' => 'teams',
        'projects' => 'projects',
        'collections' => 'collections',
        'repositories' => 'repositories',
        'components' => 'components',
        'component sources' => 'components/*/sources',
        'component grants' => 'components/*/grants',
        'project versions' => 'projects/*/versions',
        'component mounts' => 'projects/*/versions/*/mounts',
        'version manifests' => 'projects/*/versions/*/manifests',
        'builds' => 'builds/*',
        'build logs' => 'builds/*/log',
        'build environment variables' => 'components/*/variables',
        'automation rules' => 'projects/*/automation-rules',
        'build schedules' => 'projects/*/schedules',
        'domains' => 'domains',
        'domain claims' => 'domain-claims',
        'domain mounts' => 'domains/*/mounts',
        'header policies' => 'domains/*/header-policies',
        'redirects' => 'projects/*/redirects',
        'search' => 'projects/*/search',
        'notification subscriptions' => 'notification-subscriptions',
        'outgoing webhook endpoints' => 'webhook-endpoints',
        'webhook delivery log' => 'webhook-endpoints/*/deliveries',
        'webhook delivery replay' => 'webhook-endpoints/*/deliveries/*/replay',
        'tokens' => 'tokens',
        // RM-26: project-scoped; organisation- and installation-wide
        // bindings stay on the dashboard and the CLI for now.
        'authentication bindings' => 'projects/*/bindings',
        'reader policies' => 'projects/*/reader-policy',
        'share credentials' => 'projects/*/share-credentials',
        // RM-26: reads only. The analytics switches stay on the dashboard.
        'analytics' => 'projects/*/analytics',
        'branding tokens' => 'branding-tokens',
        'audit export' => 'audit-events',
        'theme revisions' => 'projects/*/theme-revisions',
    ];

    /**
     * Paths above §8.19.1's floor, each with the reason it exists. §8.19.1
     * says the list "is a floor, not a ceiling", so this is permitted to grow
     * — but it is a list, so growing it is a decision somebody wrote down.
     *
     * @var array<string, string>
     */
    private const BEYOND_THE_FLOOR = [
        'api/v3' => 'the discovery document',
        'repositories/*/webhook' => '§8.3.6 provisioning the webhook a push arrives through',
        'repository-credentials' => '§8.3.3 the accounts private repositories are read with',
        'repository-credentials/*/owners' => '§8.3.7 the organisations or workspaces an account reaches',
        'repository-credentials/*/repositories' => '§8.3.7 the repositories an account reaches',
        'projects/*/policy-simulations' => "§8.12.25's simulator, which §8.19.1's parity clause required",
        // RM-372: §8.12.3's organisation-wide bindings, the project family at organisation scope.
        'organisation/bindings' => "§8.12.3's organisation-wide bindings",
        'organisation/bindings/*' => "§8.12.3's organisation-wide binding",
        'organisation/bindings/*/probe' => "§8.12.19's probe, of an organisation-wide binding",
        'organisation/bindings/*/secrets' => "an organisation-wide binding's secrets",
        'organisation/bindings/*/test-login' => "§8.12.19's test login, of an organisation-wide binding",
        'organisation/bindings/*/transition' => "§8.12.6's state machine, for an organisation-wide binding",
        'projects/*/reader-sessions/revoke' => "§8.12.15's revocation of every reader session on a project (RM-373)",
        'reader-identities/*/sessions/revoke' => "§8.12.15's revocation of every session one reader holds (RM-373)",
        'projects/*/versions/*/held-change/*' => "§8.8.7's held change, approved or rejected (RM-366)",
        'projects/*/versions/*/builds' => '"Build now", a build a person asks for (RM-408)',
        // §8.23.4: "in the dashboard and the API (§8.19.1)".
        'organisation/agent-access' => "§8.24.1's organisation level of agent access, and the MCP endpoint's address",
        'organisation/agent-client-policy' => "§8.24.11's client policy, and §8.24.10's grant lifetime",
        'organisation/agent-identity-provider' => "§8.24.12's identity provider that may connect applications",
        'organisation/agent-clients' => "§8.24.11's pre-registered clients",
        'organisation/agent-clients/*' => "§8.24.11's pre-registered clients",
        'organisation/agent-approvals' => "§8.24.11's requests, and the administrators' decisions",
        'organisation/agent-approvals/*' => "§8.24.11's requests, and the administrators' decisions",
        'organisation/agent-connections' => "§8.24.13's connected agents",
        'organisation/agent-connections/*' => "§8.24.13's connected agents",
        'organisation/agent-usage' => "§8.24.14's usage rollups",
        'projects/*/agent-exposure' => "§8.24.1's project level of agent exposure",
        'projects/*/ai-crawlers' => "§8.24.17's AI crawler policy: robots.txt groups and the TDMRep reservation",
        'projects/*/api-references' => "§8.23.4's renderer setting, and the references it applies to",
        'projects/*/api-references/renderer' => "§8.23.4's project default renderer",
        'projects/*/api-references/*/*/renderer' => "§8.23.4's per-reference override, keyed by component and name",
        'projects/*/api-references/*/*/try-it-out' => "§8.23.7's per-reference \"Try it out\" allowlist",
        // RM-19 (D1-01): what an operator needs to brand without code.
        'projects/*/theme-revisions/*/preview' => "§8.14.6's preview before publish, on one version",
        'projects/*/theme-assets' => "§8.14.11's sanitised upload, which §8.14.7's logo, favicon and social card need",
        // RM-660: §8.14.1's organisation rung, the theme and locks every project inherits.
        'organisation/theme-revisions' => "§8.14.1's organisation rung, which §8.14.6's draft and publish apply to",
        'organisation/theme-revisions/*' => "§8.14.1's organisation rung, one revision",
        'organisation/theme-revisions/*/publish' => '§8.14.6 publication at organisation scope, behind §8.14.5\'s contrast gate',
        'organisation/theme-revisions/*/preview' => "§8.14.6's preview before publish, at organisation scope",
        'organisation/theme-assets' => "§8.14.11's sanitised upload, at organisation scope",
        'openapi.json' => "§8.19.1's OpenAPI document, which describes the floor rather than serving it",
        'organisation' => "the token's own organisation, which a client needs before it has an id",
        'organisations/*/projects' => 'the projects family scoped to an organisation',
        'organisations/*/projects/*/versions' => 'the project versions family reached through that scoping',
        'projects/*/versions/*/uploads' => '§8.4.3 direct artifact upload',
        'projects/*/versions/*/pin' => '§8.6.14 version pinning',
        'projects/*/versions/*/rollback' => '§8.8.5 rollback',
        'components/*/min-access' => '§8.7.7 the mount access ceiling',
        'projects/*/visibility' => '§8.12.4 project visibility',
        'projects/*/versions/*/visibility' => '§8.12.4 per-version visibility',
        'projects/*/versions/*/default' => "§8.6.14's default-version pointer, which an operator MUST be able to set (RM-317)",
        'domains/*/verify' => '§8.10.4 proof of control',
        'domain-claims/*/verify' => '§8.10.5 claim verification',
        'webhook-endpoints/*/rotate' => '§8.19.4 signing secret rotation',
        'tokens/*/rotate' => '§8.13.6 overlap rotation',
        'builds/*/cancel' => '§8.5.6 cancellation',
        'teams/*/members' => 'the membership sub-resource of the teams family',
        // RM-320: the dashboard's Members page grants roles and invites, so
        // §8.19.1's parity clause needs both here.
        'role-assignments' => "§12.1's role grants, which the Members page makes and §8.19.1's parity clause requires",
        'invitations' => "§8.2.4's invitations, which the Members page sends and withdraws",
        'collections/*/projects' => 'the membership sub-resource of collections',
        'projects/*/bindings/*/secrets' => '§8.12.2 write-only binding secrets',
        'projects/*/bindings/*/probe' => '§8.12.19 the binding probe',
        'projects/*/bindings/*/transition' => '§8.12.6 the binding state machine',
        'projects/*/bindings/*/test-login' => '§8.12.19 the human test login',
        // RM-817: §8.13.7's group mappings, which `docup:auth:map-group` also makes.
        'projects/*/bindings/*/group-mappings' => "§8.13.7 a project's sign-in method's group mappings",
        'projects/*/bindings/*/group-mappings/*' => "§8.13.7 one of a project's sign-in method's group mappings",
        'organisation/bindings/*/group-mappings' => "§8.13.7 an organisation-wide sign-in method's group mappings",
        'organisation/bindings/*/group-mappings/*' => "§8.13.7 one of an organisation-wide sign-in method's group mappings",
        'projects/*/reader-policy/rules' => 'the rules sub-resource of reader policies (§8.12.9)',
        'projects/*/theme-revisions/*/publish' => '§8.14.6 publication, behind §8.14.5\'s contrast gate',
    ];

    public function test_every_family_declared_as_served_really_is(): void
    {
        $served = $this->servedPaths();
        $missing = [];

        foreach (self::SERVED as $family => $path) {
            if (! in_array($path, $served, true)) {
                $missing[] = $family.' ('.$path.')';
            }
        }

        $this->assertSame(
            [],
            $missing,
            "These families are declared as served but no route serves them:\n- "
            .implode("\n- ", $missing),
        );
    }

    /**
     * 🛑 The completeness assertion, and the reason this file exists. Dropping
     * a family from the list would otherwise make it disappear from the
     * floor without anybody deciding that.
     */
    public function test_the_served_list_is_the_whole_of_the_sentence(): void
    {
        $declared = array_keys(self::SERVED);
        sort($declared);

        $sentence = $this->theSentence();
        sort($sentence);

        $this->assertSame(
            $sentence,
            $declared,
            'SERVED must be §8.19.1 exactly: a family missing from it has '
            .'silently left the floor, and one §8.19.1 does not name is not a family.',
        );
    }

    public function test_no_endpoint_serves_a_family_nobody_declared(): void
    {
        $declared = array_values(self::SERVED);
        $undeclared = [];

        foreach ($this->servedPaths() as $path) {
            if (in_array($path, $declared, true)) {
                continue;
            }

            if (array_key_exists($path, self::BEYOND_THE_FLOOR)) {
                continue;
            }

            // `.../{id}` of a declared path is the same family, not a new one:
            // a show, update or destroy of a resource its index already
            // declared.
            $parent = (string) preg_replace('#/\*$#', '', $path);

            if ($parent !== $path && (in_array($parent, $declared, true)
                || array_key_exists($parent, self::BEYOND_THE_FLOOR))) {
                continue;
            }

            $undeclared[] = $path;
        }

        $this->assertSame(
            [],
            $undeclared,
            "These api/v3 paths belong to no declared family. §8.19.1's floor is "
            ."not a ceiling, so add each to BEYOND_THE_FLOOR with its reason:\n- "
            .implode("\n- ", $undeclared),
        );
    }

    /**
     * §8.19.1's sentence, as a list of family names. Transcribed rather than
     * parsed: the specification is prose and a parser over prose would be a
     * second thing to get wrong.
     *
     * @return list<string>
     */
    private function theSentence(): array
    {
        return [
            'organisations', 'teams', 'projects', 'collections', 'repositories',
            'components', 'component sources', 'component grants',
            'project versions', 'component mounts', 'version manifests',
            'builds', 'build logs', 'build environment variables',
            'automation rules', 'build schedules', 'domains', 'domain claims',
            'domain mounts', 'header policies', 'redirects', 'search',
            'analytics', 'branding tokens', 'theme revisions',
            'authentication bindings', 'reader policies', 'share credentials',
            'notification subscriptions', 'outgoing webhook endpoints',
            'webhook delivery log', 'webhook delivery replay', 'tokens',
            'audit export',
        ];
    }

    /**
     * Every `api/v3` path with its parameters reduced to `*`, which is the
     * shape a family is named by.
     *
     * @return list<string>
     */
    private function servedPaths(): array
    {
        $paths = [];

        // `getRoutes()` is typed as the interface, which declares no
        // iterator even though every implementation is one.
        foreach (Route::getRoutes()->getRoutes() as $route) {
            $uri = $route->uri();

            if (! str_starts_with($uri, 'api/v3')) {
                continue;
            }

            $uri = $uri === 'api/v3' ? 'api/v3' : substr($uri, strlen('api/v3/'));
            $paths[] = (string) preg_replace('#\{[^}]+\}#', '*', $uri);
        }

        $paths = array_values(array_unique($paths));
        sort($paths);

        return $paths;
    }
}
