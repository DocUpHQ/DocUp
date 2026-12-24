<?php

// SPDX-FileCopyrightText: 2026 The DocUp contributors
// SPDX-License-Identifier: Apache-2.0

declare(strict_types=1);

namespace App\Builds;

use App\Access\ReaderPolicies;
use App\Auth\AccessLevel;
use App\Auth\ApiTokens;
use App\Auth\Capability;
use App\Auth\OrganisationContext;
use App\Auth\RoleResolver;
use App\Auth\Scope;
use App\Models\ApiToken;
use App\Models\Build;
use App\Models\Project;
use App\Models\User;
use App\Support\Uuid;
use Illuminate\Http\Request;

/**
 * Who may read a build, and under which of §8.5.22's two policies.
 *
 * > "Log access MUST be authorised by the same policy as the project, and
 * > build-log visibility for anonymous readers of public projects MUST be
 * > a per-project setting defaulting to **off** (build logs leak paths,
 * > dependency versions and sometimes content)."
 *
 * 🛑 **Two callers, two policies, one answer: the build or null.** A
 * controller that had to ask "was there a token?" and then branch would
 * eventually branch differently in two places. Returning null for every
 * refusal also keeps §8.2.2's rule — "404, never 403" — a property of
 * the call site rather than something each controller remembers.
 *
 * 🛑 **Route-model binding is deliberately NOT used here.** Binding
 * resolves through §8.2.1's global scope, which throws when no tenant has
 * been declared — and the anonymous path has no tenant by definition. So
 * the identifier arrives as a string and the lookup is explicit, inside
 * the narrowest span that can see the row.
 */
final class BuildAccess
{
    /**
     * §8.5.22's "same policy as the project", for a token: either of these.
     *
     * `project.version.publish` is here so a pipeline can poll the build it
     * started with the token that started it (RM-252). It shows a publisher
     * nothing new: what the log says about the project, its source says too.
     */
    private const array READING_CAPABILITIES = [
        Capability::ProjectView,
        Capability::ProjectVersionPublish,
    ];

    /**
     * Resolve a build this request may read, or null.
     *
     * @param  string  $buildId  36-character canonical UUID or 32 hex characters
     */
    public static function resolve(Request $request, string $buildId): ?Build
    {
        $bytes = self::bytes($buildId);

        if ($bytes === null) {
            return null;
        }

        $token = $request->attributes->get(ApiTokens::REQUEST_ATTRIBUTE);

        if ($token instanceof ApiToken) {
            /*
             * The token declared its organisation in the middleware, so
             * the global scope is already doing the filtering: a build in
             * another tenant simply is not found. Nothing here compares
             * the two, which is §8.9.4's point — the comparison that does
             * not exist cannot be got wrong.
             */
            $build = Build::query()->whereKey($bytes)->with('projectVersion.project')->first();

            if (! $build instanceof Build) {
                return null;
            }

            /*
             * 🛑 A build whose version or project was deleted is not found,
             * and that is decided before scope is asked about. reaches()
             * reads a null project as a route that names none, which an
             * organisation's token reaches, so the missing project passed
             * through would serve a deleted project's builds by id. Every
             * other project-addressed route answers 404 here too: see
             * {@see \App\Http\Middleware\RequireTokenCapability}.
             */
            $project = $build->projectVersion?->project;

            if (! $project instanceof Project) {
                return null;
            }

            /*
             * 🛑 §8.13.6's token scope, and the reason it is repeated here
             * rather than left to {@see \App\Http\Middleware\RequireTokenCapability}:
             * these two routes carry `api.token:optional` and **no** capability
             * middleware at all, because §8.5.22 makes anonymous build-log
             * access a per-project setting and the route therefore has to be
             * reachable without a credential. So the middleware that enforces
             * scope never runs, and a token narrowed to one project could read
             * every project's build log in the organisation — the same defect
             * as the publish path, through the one door that has no gate on it.
             *
             * Returns null rather than a distinct refusal, because the caller
             * cannot tell this apart from "no such build" and must not: a
             * narrowed token probing build ids would otherwise learn which ones
             * exist in projects it cannot read.
             */
            if (! $token->reaches(Scope::Project, $project)) {
                return null;
            }

            return self::mayRead($token, $project) ? $build : null;
        }

        return self::anonymously($bytes);
    }

    /**
     * 🛑 Whether the token may read this project's builds: it carries one of
     * the two capabilities, **and** its holder's live roles still grant that
     * same one on this project (§8.13.6, RM-252).
     *
     * Both halves, on one capability. A token is a copy of what its holder
     * could do on the day it was minted, so a holder since removed from a
     * private project would otherwise keep reading its logs. And a token with
     * only `publish` whose holder may now only view must not borrow the one
     * from the other.
     *
     * A refusal never falls through to the anonymous rule: the caller
     * presented a credential and is judged as that credential.
     */
    private static function mayRead(ApiToken $token, Project $project): bool
    {
        $holder = $token->user;

        if (! $holder instanceof User) {
            return false;
        }

        $held = app(RoleResolver::class)->capabilitiesFor($holder, $project, $token->organisation_id);

        foreach (self::READING_CAPABILITIES as $capability) {
            if ($token->grants($capability) && in_array($capability, $held, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * 🛑 The anonymous path: public project, setting on, and nothing else.
     *
     * Both conditions, and in that order. A project whose visibility is
     * anything but `public` is refused whatever the setting says — the
     * setting widens access to a project people can already read, it does
     * not grant access to one they cannot.
     */
    private static function anonymously(string $bytes): ?Build
    {
        /** @var Build|null $build */
        $build = app(OrganisationContext::class)->acrossAllOrganisations(
            static fn (): ?Build => Build::query()->whereKey($bytes)->with('projectVersion.project')->first(),
        );

        if (! $build instanceof Build) {
            return null;
        }

        $project = $build->projectVersion?->project;

        if (! $project instanceof Project) {
            return null;
        }

        if ($project->visibility->value !== 'public' || $project->anonymous_build_logs !== true) {
            return null;
        }

        /*
         * 🛑 And the version must be public too, with no reader policy on the
         * project that could refuse an anonymous reader. Only the project was
         * asked, so a restricted version's log was readable by anybody with
         * the build's id, and §8.5.22 says a log can carry paths, dependency
         * versions and content (RM-805, B19-6).
         */
        if ($build->projectVersion->visibility !== AccessLevel::Public
            || app(ReaderPolicies::class)->policyRow($project) !== null) {
            return null;
        }

        return $build;
    }

    private static function bytes(string $buildId): ?string
    {
        if (preg_match('/^[0-9a-f]{32}$/i', $buildId) === 1) {
            // pack() where hex2bin() would do, because hex2bin() is typed to
            // fail and this cannot: the pattern has admitted 32 hex digits,
            // in either case, and nothing else.
            return pack('H*', $buildId);
        }

        return Uuid::tryToBytes($buildId);
    }
}
