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
 * So the sentence is declared here instead, split in two: {@see self::SERVED}
 * for the families that have an endpoint, and {@see self::OWED} for those that
 * do not yet. Together they must be §8.19.1's sentence exactly, which is what
 * makes a forgotten family a named failing assertion rather than a silence.
 *
 * 🛑 **`OWED` may only shrink.** It is a committed debt, like §9.4's gate
 * thresholds: `OWED_CEILING` fails when the count goes up, so a phase cannot
 * quietly add a family to the list of things it is not doing.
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
    ];

    /**
     * Families §8.19.1 names that nothing serves yet, each with the section
     * that owns the behaviour the endpoint will expose. This list is the
     * phase's own remaining scope, written down where CI can see it.
     *
     * @var array<string, string>
     */
    private const OWED = [
        'analytics' => '§8.16',
        'branding tokens' => '§8.15.3',
        'theme revisions' => '§8.15.9',
        'authentication bindings' => '§8.13',
        'reader policies' => '§8.12.9',
        'share credentials' => '§8.12.14',
        'audit export' => '§8.22.9',
    ];

    /**
     * 🛑 A committed threshold, not a convenience. It may decrease and CI
     * fails when it increases, for §9.4's reason: a gate that can be relaxed
     * to make a phase pass is not a gate.
     */
    private const OWED_CEILING = 7;

    /**
     * Paths above §8.19.1's floor, each with the reason it exists. §8.19.1
     * says the list "is a floor, not a ceiling", so this is permitted to grow
     * — but it is a list, so growing it is a decision somebody wrote down.
     *
     * @var array<string, string>
     */
    private const BEYOND_THE_FLOOR = [
        'api/v3' => 'the discovery document',
        'projects/*/policy-simulations' => "§8.12.25's simulator, which §8.19.1's parity clause required",
        'openapi.json' => "§8.19.1's OpenAPI document, which describes the floor rather than serving it",
        'organisation' => "the token's own organisation, which a client needs before it has an id",
        'organisations/*/projects' => 'the projects family scoped to an organisation',
        'organisations/*/projects/*/versions' => 'the project versions family reached through that scoping',
        'projects/*/versions/*/uploads' => '§8.4.3 direct artifact upload',
        'projects/*/versions/*/pin' => '§8.6.14 version pinning',
        'projects/*/versions/*/rollback' => '§8.6.16 rollback',
        'components/*/min-access' => '§8.7.7 the mount access ceiling',
        'projects/*/visibility' => '§8.12.4 project visibility',
        'projects/*/versions/*/visibility' => '§8.12.4 per-version visibility',
        'domains/*/verify' => '§8.10.4 proof of control',
        'domain-claims/*/verify' => '§8.10.5 claim verification',
        'webhook-endpoints/*/rotate' => '§8.19.4 signing secret rotation',
        'tokens/*/rotate' => '§8.13.6 overlap rotation',
        'builds/*/cancel' => '§8.5.6 cancellation',
        'teams/*/members' => 'the membership sub-resource of the teams family',
        'collections/*/projects' => 'the membership sub-resource of collections',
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
     * a family from both lists would otherwise make it disappear from the
     * phase's scope without anybody deciding that.
     */
    public function test_the_two_lists_together_are_the_whole_of_the_sentence(): void
    {
        $declared = array_merge(array_keys(self::SERVED), array_keys(self::OWED));
        sort($declared);

        $sentence = $this->theSentence();
        sort($sentence);

        $this->assertSame(
            $sentence,
            $declared,
            'SERVED and OWED together must be §8.19.1 exactly: a family in '
            .'neither has silently left the phase, and one in both is counted twice.',
        );
    }

    public function test_the_owed_list_has_not_grown(): void
    {
        $this->assertLessThanOrEqual(
            self::OWED_CEILING,
            count(self::OWED),
            'OWED may only shrink. If a family genuinely belongs here that did '
            .'not before, that is an amendment to §8.19.1 under §1.1, not a '
            .'raised ceiling.',
        );
    }

    /**
     * An owed family with a live endpoint is a list nobody updated, and the
     * endpoint is the thing that proves it: a client can call it while the
     * phase still reports the family as outstanding.
     */
    public function test_nothing_owed_is_already_being_served(): void
    {
        $served = $this->servedPaths();
        $surprises = [];

        foreach (self::OWED as $family => $section) {
            $slug = str_replace(' ', '-', $family);

            foreach ($served as $path) {
                if (str_contains($path, $slug)) {
                    $surprises[] = $family.' is served at '.$path;
                }
            }
        }

        $this->assertSame(
            [],
            $surprises,
            "These families are served but still listed as owed:\n- "
            .implode("\n- ", $surprises),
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
